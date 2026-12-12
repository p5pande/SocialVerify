#!/usr/bin/env python3
"""Extract and verify social media profile links from company websites.

Multi-layer extraction strategy:
  Layer 1: Standard HTML anchors, meta tags, and JSON-LD sameAs
  Layer 2: JavaScript-rendered DOM via Playwright Chromium (networkidle + scroll)
  Layer 3: Non-standard clickable/icon elements (data-href, data-url, onclick, SVG/img parents, aria-label/title/alt)
  Layer 4: Supplementary robots.txt and sitemap.xml internal-page discovery

Install:
  pip install requests beautifulsoup4
Optional browser rendering:
  pip install playwright
  playwright install chromium

Example:
  python extract_social_links.py --name "Example Ltd" --url https://example.com --browser --max-pages 12
  python extract_social_links.py --input 01_Input/website_list.csv --browser
"""
import argparse
import csv
import json
import os
import re
import sqlite3
import time
import xml.etree.ElementTree as ET
from collections import deque
from datetime import date
from urllib.parse import parse_qsl, urlencode, urldefrag, urljoin, urlparse, urlunparse

import requests
from bs4 import BeautifulSoup

PLATFORMS = {
    "YouTube": ("youtube.com", "youtu.be"),
    "Instagram": ("instagram.com",),
    "Facebook": ("facebook.com", "fb.com"),
    "LinkedIn": ("linkedin.com",),
    "X": ("x.com", "twitter.com"),
    "Threads": ("threads.net", "threads.com"),
}
COLS = [
    "Company Name", "Website", "Date Checked", "Platform",
    "Status", "Profile URL", "Found At", "Notes",
]
UA_REQUESTS = {
    "User-Agent": (
        "Mozilla/5.0 (Windows NT 10.0; Win64; x64) "
        "AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36"
    ),
    "Accept": "text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8",
    "Accept-Language": "en-US,en;q=0.9",
}
UA_BROWSER = UA_REQUESTS["User-Agent"]
MAX_PAGES = 12
TIMEOUT = 20
LOGFILE = None


class ScanControl:
    def __init__(self, database_path, scan_id):
        self.database_path = database_path
        self.scan_id = scan_id
        self.stopped = False

    def _read_state(self):
        connection = sqlite3.connect(self.database_path, timeout=5)
        try:
            return connection.execute(
                "SELECT status, stop_requested FROM scans WHERE id = ?",
                (self.scan_id,),
            ).fetchone()
        finally:
            connection.close()

    def checkpoint(self, state):
        payload = json.dumps(state, ensure_ascii=False)
        connection = sqlite3.connect(self.database_path, timeout=5)
        try:
            connection.execute(
                "UPDATE scans SET checkpoint_json = ? WHERE id = ? "
                "AND status IN ('running', 'pausing', 'paused')",
                (payload, self.scan_id),
            )
            connection.commit()
        finally:
            connection.close()

    def wait_for_resume(self, state):
        self.checkpoint(state)
        current = self._read_state()
        if current is None:
            self.stopped = True
            return False

        status, stop_requested = current
        if stop_requested or status in ("stopping", "stopped", "failed"):
            self.stopped = True
            return False
        if status not in ("running", "pausing", "paused"):
            self.stopped = True
            return False
        if status == "pausing":
            connection = sqlite3.connect(self.database_path, timeout=5)
            try:
                connection.execute(
                    "UPDATE scans SET status = 'paused' "
                    "WHERE id = ? AND status = 'pausing' AND stop_requested = 0",
                    (self.scan_id,),
                )
                connection.commit()
            finally:
                connection.close()

        while True:
            time.sleep(0.25)
            current = self._read_state()
            if current is None:
                self.stopped = True
                return False
            status, stop_requested = current
            if stop_requested or status in ("stopping", "stopped", "failed"):
                self.stopped = True
                return False
            if status == "running":
                return True
            if status not in ("pausing", "paused"):
                self.stopped = True
                return False


def acquire_scan_process_lock(path):
    os.makedirs(os.path.dirname(path) or ".", exist_ok=True)
    handle = open(path, "a+b")
    try:
        if os.name == "nt":
            import msvcrt

            handle.seek(0, os.SEEK_END)
            if handle.tell() == 0:
                handle.write(b"\0")
                handle.flush()
            handle.seek(0)
            msvcrt.locking(handle.fileno(), msvcrt.LK_NBLCK, 1)
        else:
            import fcntl

            fcntl.flock(handle.fileno(), fcntl.LOCK_EX | fcntl.LOCK_NB)
    except OSError as exc:
        handle.close()
        raise RuntimeError("Could not acquire the scan process lock") from exc
    return handle


def release_scan_process_lock(handle):
    if os.name == "nt":
        import msvcrt

        handle.seek(0)
        msvcrt.locking(handle.fileno(), msvcrt.LK_UNLCK, 1)
    else:
        import fcntl

        fcntl.flock(handle.fileno(), fcntl.LOCK_UN)
    handle.close()


SHARE_PATTERNS = (
    r"/sharer(?:/|$)", r"/intent/", r"/share(?:/|$|\?)",
    r"sharearticle", r"/dialog/", r"/login", r"/signin",
    r"accounts\.google\.com", r"linkedin\.com/sharing",
)
PROFILE_EXCLUSIONS = {
    "youtube.com": {"feed", "results", "playlist", "shorts", "watch"},
    "instagram.com": {"explore", "accounts", "direct", "p", "reel", "tv"},
    "facebook.com": {"sharer", "dialog", "watch", "login", "plugins"},
    "fb.com": {"sharer", "dialog", "watch", "login", "plugins"},
    "linkedin.com": {"sharing", "feed", "jobs", "learning", "login"},
    "x.com": {"intent", "share", "search", "login", "home", "i"},
    "twitter.com": {"intent", "share", "search", "login", "home", "i"},
    "threads.net": {"search", "login", "activity"},
    "threads.com": {"search", "login", "activity"},
}
TRACKING_PARAMS = {
    "utm_source", "utm_medium", "utm_campaign", "utm_term", "utm_content",
    "fbclid", "igshid", "igsh", "ref", "ref_src", "s", "si", "feature", "trk",
}
BLOCK_MARKERS = (
    "just a moment...",
    "sorry, you have been blocked",
    "attention required! | cloudflare",
    "cf-browser-verification",
    "verify you are human",
    "enable javascript and cookies to continue",
    "access denied",
)
INTERNAL_PAGE_RE = re.compile(r"\b(contact|about|social|connect|company|press|community)\b", re.I)
ONCLICK_URL_RE = re.compile(r"""(?:window\.open|location\.href\s*=|location\.assign)\s*\(?\s*['"](https?://[^'"]+)['"]""", re.I)
CSS_URL_RE = re.compile(r"""url\(\s*['"]?(https?://[^'")]+)['"]?\s*\)""", re.I)


class AccessBlockedError(Exception):
    """Raised when a target website blocks automated inspection (HTTP 403/429/WAF)."""

    def __init__(self, status_code, reason):
        self.status_code = status_code
        self.reason = reason
        super().__init__(reason)


def log(level, company, step, message):
    line = f"[{time.strftime('%H:%M:%S')}] [{level:<5}] [{company}] [{step}] {message}"
    print(line)
    if LOGFILE:
        os.makedirs(os.path.dirname(LOGFILE) or ".", exist_ok=True)
        with open(LOGFILE, "a", encoding="utf-8") as f:
            f.write(line + "\n")


def normalize_url(url):
    url = (url or "").strip()
    if not url:
        return None
    if not urlparse(url).scheme:
        url = "https://" + url
    p = urlparse(url)
    if p.scheme not in ("http", "https") or not p.netloc:
        return None
    return url


def clean_social_url(url):
    """Remove fragment and safe tracking parameters while preserving essential profile IDs."""
    url = urldefrag((url or "").strip())[0]
    p = urlparse(url)
    if not p.query:
        return url
    kept_params = [(k, v) for k, v in parse_qsl(p.query, keep_blank_values=False) if k.lower() not in TRACKING_PARAMS]
    new_query = urlencode(kept_params)
    return urlunparse((p.scheme, p.netloc, p.path, p.params, new_query, ""))


def same_site(a, b):
    return (urlparse(a).hostname or "").lower() == (urlparse(b).hostname or "").lower()


def is_blocked_response(status_code, html, title=""):
    low_html = (html or "")[:15000].lower()
    low_title = (title or "").lower()
    if status_code in (401, 403, 429):
        return True, f"HTTP {status_code} access blocked"
    if any(marker in low_title or marker in low_html for marker in BLOCK_MARKERS):
        return True, f"Bot protection / challenge page detected (HTTP {status_code})"
    return False, ""


def fetch(url, browser=False, screenshot_path=None):
    """Fetch page HTML using either Playwright Chromium or requests."""
    if browser:
        from playwright.sync_api import sync_playwright, TimeoutError as PwTimeout
        with sync_playwright() as p:
            browser_obj = p.chromium.launch(headless=True)
            context = browser_obj.new_context(
                user_agent=UA_BROWSER,
                viewport={"width": 1366, "height": 900},
                locale="en-US",
            )
            page = context.new_page()
            response = page.goto(url, wait_until="domcontentloaded", timeout=45000)
            try:
                page.wait_for_load_state("networkidle", timeout=8000)
            except PwTimeout:
                pass
            # Scroll to bottom to trigger lazy-rendered footers
            try:
                page.evaluate("window.scrollTo(0, document.body.scrollHeight)")
                page.wait_for_timeout(1500)
            except Exception:
                page.wait_for_timeout(1200)

            status = response.status if response else None
            title = page.title()
            html = page.content()
            final = page.url

            blocked, reason = is_blocked_response(status, html, title)
            if blocked:
                browser_obj.close()
                raise AccessBlockedError(status, reason)
            if status is not None and status >= 400:
                browser_obj.close()
                raise ValueError(f"HTTP {status} returned by {final}")

            # Layer 2/3 live DOM extraction via Playwright before closing browser
            dom_extra = extract_dom_via_playwright(page, final)

            if screenshot_path:
                try:
                    os.makedirs(os.path.dirname(screenshot_path), exist_ok=True)
                    page.screenshot(path=screenshot_path, full_page=False)
                except Exception:
                    pass

            browser_obj.close()
            return html, final, status, dom_extra

    response = requests.get(url, headers=UA_REQUESTS, timeout=TIMEOUT, allow_redirects=True)
    status = response.status_code
    blocked, reason = is_blocked_response(status, response.text)
    if blocked:
        raise AccessBlockedError(status, reason)
    response.raise_for_status()
    if "text/html" not in response.headers.get("Content-Type", "").lower():
        raise ValueError("Response is not HTML")
    return response.text, response.url, status, []


def extract_dom_via_playwright(page, base_url):
    """Inspect live rendered DOM for data-*, onclick, aria-label, SVG/img parent links."""
    try:
        raw_items = page.evaluate("""() => {
            const results = [];
            const getLocation = (el) => {
                let cur = el;
                while (cur && cur.tagName) {
                    const tag = cur.tagName.toLowerCase();
                    const ident = ((cur.id || '') + ' ' + (cur.className && typeof cur.className === 'string' ? cur.className : '')).toLowerCase();
                    if (tag === 'footer' || ident.includes('footer')) return 'Footer';
                    if (tag === 'header' || tag === 'nav' || ident.includes('header') || ident.includes('navbar') || ident.includes('navigation')) return 'Header';
                    cur = cur.parentElement;
                }
                return 'Other';
            };
            document.querySelectorAll('a[href], [data-href], [data-url], [data-link], [data-target], [onclick]').forEach(el => {
                const loc = getLocation(el);
                if (el.tagName.toLowerCase() === 'a' && el.href) {
                    results.push({ url: el.href, loc, method: 'dom-anchor', label: (el.getAttribute('aria-label') || el.innerText || '').trim() });
                }
                for (const attr of ['data-href', 'data-url', 'data-link', 'data-target']) {
                    const v = el.getAttribute(attr);
                    if (v) results.push({ url: v, loc, method: 'dom-' + attr, label: (el.getAttribute('aria-label') || el.innerText || '').trim() });
                }
                const oc = el.getAttribute('onclick');
                if (oc) results.push({ onclick: oc, loc, method: 'dom-onclick', label: (el.getAttribute('aria-label') || '').trim() });
            });
            return results;
        }""")
    except Exception:
        return []

    extracted = []
    for item in raw_items:
        loc = item.get("loc", "Other")
        method = item.get("method", "dom")
        label = item.get("label", "")
        if "url" in item and item["url"]:
            abs_url = urljoin(base_url, item["url"])
            if urlparse(abs_url).scheme in ("http", "https"):
                extracted.append((abs_url, loc, method, label))
        elif "onclick" in item and item["onclick"]:
            for m in ONCLICK_URL_RE.findall(item["onclick"]):
                abs_url = urljoin(base_url, m)
                extracted.append((abs_url, loc, method, label))
    return extracted


def location_of(element):
    for parent in [element] + list(element.parents):
        if not getattr(parent, "name", None):
            continue
        ident = " ".join([parent.get("id", "")] + (parent.get("class") or [])).lower()
        if parent.name == "footer" or "footer" in ident:
            return "Footer"
        if parent.name in ("header", "nav") or any(x in ident for x in ("header", "navbar", "navigation")):
            return "Header"
    return "Other"


def classify(url):
    host = (urlparse(url).hostname or "").lower()
    for platform, domains in PLATFORMS.items():
        if any(host == d or host.endswith("." + d) for d in domains):
            return platform
    return None


def looks_like_share(url):
    low = url.lower()
    return any(re.search(pattern, low) for pattern in SHARE_PATTERNS)


def plausible_profile_url(url, platform):
    p = urlparse(url)
    path_parts = [x.lower() for x in p.path.strip("/").split("/") if x]
    if not path_parts or looks_like_share(url):
        return False
    host = (p.hostname or "").lower()
    root = next((d for d in PLATFORMS[platform] if host == d or host.endswith("." + d)), "")
    if path_parts and path_parts[0] in PROFILE_EXCLUSIONS.get(root, set()):
        return False
    if platform == "YouTube" and (host == "youtu.be" or p.path.startswith(("/watch", "/shorts/", "/playlist"))):
        return False
    if platform == "Instagram" and path_parts[0] in {"p", "reel", "tv"}:
        return False
    if platform == "X" and path_parts[0] in {"i", "search", "intent"}:
        return False
    return True


def extract_jsonld_same_as(soup, base_url):
    urls = []
    for script in soup.find_all("script", attrs={"type": "application/ld+json"}):
        raw = script.string or script.get_text() or ""
        if not raw.strip():
            continue
        try:
            data = json.loads(raw)
        except Exception:
            continue

        def walk(obj):
            if isinstance(obj, dict):
                same_as = obj.get("sameAs")
                if isinstance(same_as, str):
                    urls.append(urljoin(base_url, same_as))
                elif isinstance(same_as, list):
                    for item in same_as:
                        if isinstance(item, str):
                            urls.append(urljoin(base_url, item))
                for v in obj.values():
                    walk(v)
            elif isinstance(obj, list):
                for item in obj:
                    walk(item)

        walk(data)
    return urls


def parse_page(html, base_url, dom_extra=None):
    """Multi-layer HTML + DOM parser returning (candidates_found, internal_links)."""
    soup = BeautifulSoup(html, "html.parser")
    found, internal = [], []

    # Layer 1: Standard anchors
    for a in soup.find_all("a", href=True):
        raw = a.get("href", "").strip()
        if not raw or raw.startswith(("javascript:", "mailto:", "tel:", "#", "data:")):
            continue
        absolute = urldefrag(urljoin(base_url, raw))[0]
        if urlparse(absolute).scheme not in ("http", "https"):
            continue
        loc = location_of(a)
        label = a.get_text(" ", strip=True) or a.get("aria-label", "") or a.get("title", "")
        found.append((absolute, loc, "html-anchor", label))
        if same_site(base_url, absolute):
            text_and_url = (label + " " + absolute).lower()
            if INTERNAL_PAGE_RE.search(text_and_url):
                internal.append(absolute)

    # Layer 1b: JSON-LD sameAs and meta og:see_also
    for u in extract_jsonld_same_as(soup, base_url):
        if urlparse(u).scheme in ("http", "https"):
            found.append((u, "Other", "jsonld-sameAs", "sameAs"))
    for meta in soup.find_all("meta", attrs={"property": "og:see_also"}):
        content = (meta.get("content") or "").strip()
        if content:
            u = urljoin(base_url, content)
            if urlparse(u).scheme in ("http", "https"):
                found.append((u, "Other", "meta-og:see_also", "og:see_also"))

    # Layer 3: Non-standard attributes (data-href, data-url, data-link, onclick, CSS background-image)
    for attr in ("data-href", "data-url", "data-link", "data-target"):
        for el in soup.find_all(attrs={attr: True}):
            val = (el.get(attr) or "").strip()
            if val:
                u = urljoin(base_url, val)
                if urlparse(u).scheme in ("http", "https"):
                    found.append((u, location_of(el), f"attr-{attr}", el.get("aria-label", "")))

    for el in soup.find_all(attrs={"onclick": True}):
        for m in ONCLICK_URL_RE.findall(el.get("onclick") or ""):
            u = urljoin(base_url, m)
            found.append((u, location_of(el), "attr-onclick", el.get("aria-label", "")))

    for el in soup.find_all(style=True):
        for m in CSS_URL_RE.findall(el.get("style") or ""):
            if classify(m):
                found.append((m, location_of(el), "css-bg", ""))

    # Layer 2/3 live DOM results from Playwright
    if dom_extra:
        found.extend(dom_extra)

    return found, internal


def discover_sitemap_pages(base_url, max_urls=5):
    """Layer 4: Supplementary robots.txt & sitemap.xml inspection for Contact/About/Social pages."""
    discovered = []
    parsed_base = urlparse(base_url)
    origin = f"{parsed_base.scheme}://{parsed_base.netloc}"
    sitemap_urls = []

    try:
        r = requests.get(origin + "/robots.txt", headers=UA_REQUESTS, timeout=8)
        if r.status_code == 200:
            for line in r.text.splitlines():
                if line.lower().startswith("sitemap:"):
                    sm = line.split(":", 1)[1].strip()
                    if sm:
                        sitemap_urls.append(sm)
    except Exception:
        pass

    if not sitemap_urls:
        sitemap_urls.append(origin + "/sitemap.xml")

    seen_sitemaps = set()
    for sm_url in sitemap_urls[:3]:
        if sm_url in seen_sitemaps or len(discovered) >= max_urls:
            continue
        seen_sitemaps.add(sm_url)
        try:
            r = requests.get(sm_url, headers=UA_REQUESTS, timeout=10)
            if r.status_code != 200 or "<" not in r.text:
                continue
            root = ET.fromstring(r.text.encode("utf-8", errors="ignore"))
            for elem in root.iter():
                if elem.tag.endswith("loc") and elem.text:
                    loc_url = elem.text.strip()
                    if loc_url.endswith(".xml") and loc_url not in seen_sitemaps and len(sitemap_urls) < 6:
                        sitemap_urls.append(loc_url)
                    elif same_site(base_url, loc_url) and INTERNAL_PAGE_RE.search(loc_url):
                        discovered.append(loc_url)
                        if len(discovered) >= max_urls:
                            break
        except Exception:
            continue

    return discovered


def check_destination(url, browser=False):
    """Check reachability and redirects; handle login walls without claiming ownership."""
    try:
        if browser:
            from playwright.sync_api import sync_playwright
            with sync_playwright() as p:
                b = p.chromium.launch(headless=True)
                page = b.new_page(user_agent=UA_BROWSER)
                resp = page.goto(url, wait_until="domcontentloaded", timeout=30000)
                status = resp.status if resp else None
                final = page.url
                b.close()
        else:
            r = requests.get(url, headers=UA_REQUESTS, timeout=TIMEOUT, allow_redirects=True, stream=True)
            status, final = r.status_code, r.url
            r.close()

        final_platform = classify(final)
        if status in (401, 403, 429, 999) or (final_platform and any(k in final.lower() for k in ("/login", "/accounts/login", "/checkpoint", "authwall"))):
            return status, final, True, f"destination gated by login/bot check (HTTP {status}); published on official site"
        if status is not None and status >= 400:
            return status, final, False, f"destination returned HTTP {status}"
        if final_platform is None:
            return status, final, False, "redirected outside recognized social domains; review"
        return status, final, True, "destination reachable; account ownership not independently confirmed"
    except Exception as exc:
        return None, url, False, f"destination check failed: {type(exc).__name__}: {exc}"


def scan_company(company, website, browser=False, max_pages=MAX_PAGES, control=None, output_path=None):
    today = str(date.today())
    rows = []
    website = normalize_url(website)
    if not website:
        log("ERROR", company, "OPEN_HOME", "BAD_URL: Invalid website URL")
        return [[company, "", today, p, "Website Unavailable", "", "", "Invalid website URL"] for p in PLATFORMS]

    queue = deque([website])
    attempted = set()
    pages_succeeded = 0
    sitemap_checked = False
    candidates = {}
    home_final = website
    last_block_reason = None
    last_error_reason = None

    safe_company = re.sub(r"[^A-Za-z0-9_-]+", "_", company).strip("_") or "Company"
    screenshot_file = os.path.join("03_Screenshots", safe_company, "website_home.png") if browser else None

    def checkpoint(stage, platform_index=None):
        if control is None:
            return
        control.checkpoint({
            "stage": stage,
            "queue": list(queue),
            "attempted": sorted(attempted),
            "pages_succeeded": pages_succeeded,
            "sitemap_checked": sitemap_checked,
            "candidates": candidates,
            "home_final": home_final,
            "last_block_reason": last_block_reason,
            "last_error_reason": last_error_reason,
            "platform_index": platform_index,
            "rows": rows,
        })

    while queue and len(attempted) < max_pages:
        if control and not control.wait_for_resume({
            "stage": "page",
            "queue": list(queue),
            "attempted": sorted(attempted),
            "pages_succeeded": pages_succeeded,
            "sitemap_checked": sitemap_checked,
            "candidates": candidates,
            "home_final": home_final,
            "last_block_reason": last_block_reason,
            "last_error_reason": last_error_reason,
            "platform_index": None,
            "rows": rows,
        }):
            break
        current = queue.popleft()
        if current in attempted:
            continue
        attempted.add(current)
        try:
            shot = screenshot_file if current == website else None
            html, final, http_status, dom_extra = fetch(current, browser=browser, screenshot_path=shot)
            pages_succeeded += 1
            if current == website:
                home_final = final
            log("OK", company, "SCAN", f"{current} -> HTTP {http_status} (mode={'browser' if browser else 'http'})")

            links, internal = parse_page(html, final, dom_extra=dom_extra)
            for raw_url, location, method, _label in links:
                platform = classify(raw_url)
                if platform:
                    cleaned = clean_social_url(raw_url)
                    if plausible_profile_url(cleaned, platform):
                        rank = {"Footer": 0, "Header": 1, "Other": 2}[location]
                        if method == "jsonld-sameAs":
                            rank = min(rank, 1)
                        if platform not in candidates or rank < candidates[platform][0]:
                            candidates[platform] = (rank, cleaned, location, method, final)
                            log("OK", company, "MATCH", f"{platform} -> {cleaned} ({location}, {method})")

            for link in internal:
                if link not in attempted and link not in queue and len(attempted) + len(queue) < max_pages:
                    queue.append(link)

            if not sitemap_checked and len(attempted) + len(queue) < max_pages:
                sitemap_checked = True
                for sm_page in discover_sitemap_pages(home_final, max_urls=max_pages - len(attempted)):
                    if sm_page not in attempted and sm_page not in queue and len(attempted) + len(queue) < max_pages:
                        queue.append(sm_page)

        except AccessBlockedError as exc:
            last_block_reason = exc.reason
            log("ERROR", company, "BLOCKED", f"{current} -> {exc.reason}")
        except Exception as exc:
            last_error_reason = f"{type(exc).__name__}: {exc}"
            log("WARN", company, "SCAN", f"Could not scan {current}: {last_error_reason}")
        checkpoint("page")

    if pages_succeeded == 0:
        if control and control.stopped:
            return rows
        reason = last_block_reason or last_error_reason or "No website page could be retrieved"
        log("WARN", company, "SUMMARY", f"All 6 platforms = Website Unavailable ({reason})")
        return [[company, website, today, p, "Website Unavailable", "", "", reason] for p in PLATFORMS]

    for platform_index, platform in enumerate(PLATFORMS):
        if control and not control.wait_for_resume({
            "stage": "verification",
            "queue": list(queue),
            "attempted": sorted(attempted),
            "pages_succeeded": pages_succeeded,
            "sitemap_checked": sitemap_checked,
            "candidates": candidates,
            "home_final": home_final,
            "last_block_reason": last_block_reason,
            "last_error_reason": last_error_reason,
            "platform_index": platform_index,
            "rows": rows,
        }):
            if output_path:
                save(rows, output_path)
            return rows

        if platform not in candidates:
            rows.append([
                company, home_final, today, platform, "Not Found", "", "",
                f"No qualifying link found on {pages_succeeded} inspected page(s); this is not proof no link exists elsewhere",
            ])
        else:
            _, url, location, method, source_page = candidates[platform]
            status_code, final_url, ok, note = check_destination(url, browser)
            status = "Found" if ok else "Unverified"
            details = f"{note}; method={method}; source={source_page}; HTTP={status_code}; final={final_url}"
            rows.append([company, home_final, today, platform, status, url, location, details])
        checkpoint("verification", platform_index + 1)
        if output_path:
            save(rows, output_path)

    log("INFO", company, "SUMMARY", f"pages_succeeded={pages_succeeded} attempted={len(attempted)} found={sum(1 for r in rows if r[4] == 'Found')}")
    return rows


def save(rows, path):
    os.makedirs(os.path.dirname(path) or ".", exist_ok=True)
    existing = []
    if os.path.exists(path):
        with open(path, newline="", encoding="utf-8-sig") as f:
            existing = list(csv.reader(f))[1:]
    keys = {(r[0], r[3]) for r in rows}
    kept = [r for r in existing if len(r) >= 4 and (r[0], r[3]) not in keys]
    with open(path, "w", newline="", encoding="utf-8-sig") as f:
        writer = csv.writer(f)
        writer.writerow(COLS)
        writer.writerows(kept + rows)


def read_jobs(path):
    with open(path, newline="", encoding="utf-8-sig") as f:
        reader = csv.DictReader(f)
        required = {"Company Name", "Website URL"}
        if not reader.fieldnames or not required.issubset(set(reader.fieldnames)):
            raise ValueError(f"Input CSV must contain columns: {sorted(required)}")
        jobs, seen = [], set()
        for row in reader:
            name, url = (row.get("Company Name") or "").strip(), (row.get("Website URL") or "").strip()
            if not name or not url:
                log("WARN", "-", "INPUT", f"Skipping row with missing company name or URL: {row}")
                continue
            key = (name.casefold(), url.casefold())
            if key not in seen:
                jobs.append((name, url))
                seen.add(key)
        return jobs


def main():
    global LOGFILE
    ap = argparse.ArgumentParser(description="Find and check company social links")
    ap.add_argument("--name")
    ap.add_argument("--url")
    ap.add_argument("--input")
    ap.add_argument("--browser", action="store_true")
    ap.add_argument("--max-pages", type=int, default=MAX_PAGES)
    ap.add_argument("--out", default="02_Results/social_links_master.csv")
    ap.add_argument("--log", default="02_Results/run_log.txt")
    ap.add_argument("--scan-id", type=int)
    ap.add_argument("--database")
    ap.add_argument("--python-lock")
    args = ap.parse_args()
    if args.max_pages < 1 or args.max_pages > 50:
        ap.error("--max-pages must be between 1 and 50")
    control_options = (args.scan_id, args.database, args.python_lock)
    if any(option is not None for option in control_options) and not all(option is not None for option in control_options):
        ap.error("--scan-id, --database, and --python-lock must be provided together")
    os.makedirs(os.path.dirname(args.log) or ".", exist_ok=True)
    LOGFILE = args.log
    if args.browser:
        try:
            import playwright.sync_api  # noqa: F401
        except ImportError:
            ap.error("Install browser support: pip install playwright && playwright install chromium")
    if args.input:
        jobs = read_jobs(args.input)
    elif args.name and args.url:
        jobs = [(args.name.strip(), args.url.strip())]
    else:
        ap.error("Provide --input CSV or both --name and --url")
    if args.scan_id is not None and args.scan_id <= 0:
        ap.error("--scan-id must be a positive integer")

    lock_handle = None
    try:
        control = None
        if args.scan_id is not None:
            if not os.path.isfile(args.database):
                ap.error("The scan database does not exist")
            lock_handle = acquire_scan_process_lock(args.python_lock)
            control = ScanControl(args.database, args.scan_id)

        totals = {}
        for company, url in jobs:
            rows = scan_company(
                company,
                url,
                args.browser,
                args.max_pages,
                control=control,
                output_path=args.out if control else None,
            )
            save(rows, args.out)
            for row in rows:
                totals[row[4]] = totals.get(row[4], 0) + 1
            if control and control.stopped:
                log("INFO", company, "STOP", "Scan stopped at the last completed operation")
                break
        log("INFO", "ALL", "SUMMARY", f"companies={len(jobs)} status_counts={totals}; output={args.out}")
        print(f"Run validation: python validate_results.py {args.out}")
    finally:
        if lock_handle:
            release_scan_process_lock(lock_handle)


if __name__ == "__main__":
    main()
