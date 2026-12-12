# Production Readiness Audit Report — Website Social Links Verification

**Date:** 2026-12-12  
**Scope:** End-to-end production audit of `extract_social_links.py` (`--browser --max-pages 2`), `validate_results.py`, PHP 8 backend (`start_scan.php`, `worker.php`, `scanner.php`, `scan_status.php`, `export_csv.php`), and SQLite (`backend/database/database.sqlite`).

---

## 1. Websites Tested (12 Companies Across Multiple Industries)

| # | Company | Industry | URL | Job ID | Scan Status | Time (s) | `validate_results.py` |
|---|---|---|---|---|---|---|---|
| 1 | **Stripe** | Fintech / Payments | `https://stripe.com/` | `#12` | `completed` | 36.4s | `PASS` (exit 0) |
| 2 | **Shopify** | E-commerce | `https://www.shopify.com/` | `#13` | `completed` | 53.2s | `PASS` (exit 0) |
| 3 | **GitHub** | Developer Tools | `https://github.com/about` | `#14` | `completed` | 27.3s | `PASS` (exit 0) |
| 4 | **Cloudflare** | Cloud / Security | `https://www.cloudflare.com/` | `#15` | `completed` | 33.3s | `PASS` (exit 0) |
| 5 | **Atlassian** | Enterprise SaaS | `https://www.atlassian.com/` | `#16` | `completed` | 46.9s | `PASS` (exit 0) |
| 6 | **MongoDB** | Database / Cloud | `https://www.mongodb.com/` | `#17` | `completed` | 37.9s | `PASS` (exit 0) |
| 7 | **Figma** | Design SaaS | `https://www.figma.com/` | `#18` | `completed` | 36.4s | `PASS` (exit 0) |
| 8 | **Khan Academy** | EdTech / Non-Profit | `https://www.khanacademy.org/` | `#19` | `completed` | 24.3s | `PASS` (exit 0) |
| 9 | **BBC** | Media / News | `https://www.bbc.com/` | `#20` | `completed` | 41.0s | `PASS` (exit 0) |
| 10 | **WordPress** | CMS / Open Source | `https://wordpress.org/` | `#21` | `completed` | 31.9s | `PASS` (exit 0) |
| 11 | **Mozilla** | Browser / Open Source | `https://www.mozilla.org/en-US/` | `#22` | `completed` | 29.1s | `PASS` (exit 0) |
| 12 | **Blinkit** | Quick-Commerce | `https://blinkit.com/` | `#23` | `failed` | 13.7s | `PASS` (exit 0) |

---

## 2. Platforms Detected per Company

- **Stripe**: YouTube (`youtube.com/@stripe`), Instagram (`instagram.com/stripehq/`), Facebook (`facebook.com/StripeHQ`), LinkedIn (`linkedin.com/company/stripe/`), X (`twitter.com/stripe`) — 5 `Found`, Threads `Not Found`.
- **Shopify**: YouTube (`youtube.com/user/shopify`), Instagram (`instagram.com/shopify/`), Facebook (`facebook.com/shopify`), LinkedIn (`linkedin.com/company/shopify`), X (`twitter.com/shopify`) — 5 `Found`, Threads `Not Found`.
- **GitHub**: YouTube (`youtube.com/github`), Instagram (`instagram.com/github`), LinkedIn (`linkedin.com/company/github`), X (`x.com/github`) — 4 `Found`, Facebook & Threads `Not Found`.
- **Cloudflare**: LinkedIn (`linkedin.com/company/cloudflare`), X (`x.com/cloudflare`) — 2 `Found`, YouTube, Instagram, Facebook & Threads `Not Found`.
- **Atlassian**: YouTube (`youtube.com/user/GoAtlassian`), Instagram (`instagram.com/atlassian/`), Facebook (`facebook.com/Atlassian`), LinkedIn (`linkedin.com/company/atlassian/`), X (`x.com/Atlassian`) — 5 `Found`, Threads `Not Found`.
- **MongoDB**: YouTube (`youtube.com/user/mongodb`), Instagram (`instagram.com/mongodb/?hl=en`), Facebook (`facebook.com/MongoDB/`), LinkedIn (`linkedin.com/company/mongodbinc/`), X (`x.com/mongodb?lang=en`) — 5 `Found`, Threads `Not Found`.
- **Figma**: YouTube (`youtube.com/figmadesign`), Instagram (`instagram.com/figma`), Facebook (`facebook.com/figmadesign`), LinkedIn (`linkedin.com/company/figma`), X (`x.com/figma`) — 5 `Found`, Threads `Not Found`.
- **Khan Academy**: Instagram (`instagram.com/khanacademy`), Facebook (`facebook.com/khanacademy`), X (`twitter.com/khanacademy`) — 3 `Found`, YouTube, LinkedIn & Threads `Not Found`.
- **BBC**: YouTube (`youtube.com/@BBC_Global`), Instagram (`instagram.com/bbcglobal/`), Facebook (`facebook.com/BBCGlobalFB/`), X (`twitter.com/bbc`) — 4 `Found`, LinkedIn & Threads `Not Found`.
- **WordPress**: YouTube (`youtube.com/wordpress`), Instagram (`instagram.com/wordpress/`), Facebook (`facebook.com/WordPress/`), LinkedIn (`linkedin.com/company/wordpress`), X (`x.com/WordPress`), Threads (`threads.net/@wordpress`) — 6 `Found`.
- **Mozilla**: YouTube (`youtube.com/user/firefoxchannel`), Instagram (`instagram.com/mozilla/`), LinkedIn (`linkedin.com/company/mozilla-corporation/`) — 3 `Found`, Facebook, X & Threads `Not Found`.
- **Blinkit**: All 6 platforms marked `Website Unavailable` (`HTTP 403 access blocked`).

---

## 3. False Positives & False Negatives

- **False Positives**: **0** across all 12 companies (47 `Found` links total). Every extracted URL belongs to the target company's official brand/organization, with no share links, generic homepages, or single-video (`youtube.com/watch` / `youtu.be`) links misclassified.
- **False Negatives**: With `max_pages=2`, companies that only publish certain platform links on deeper pages (or outside `jsonld-sameAs` / homepage `Header` / `Footer`) are conservatively marked `Not Found` with the note `"No qualifying link found on 2 inspected page(s); this is not proof no link exists elsewhere"`. Increasing `--max-pages` (default `12`) broadens coverage to `/contact`, `/about`, and `/social` pages.

---

## 4. Failed or Blocked Websites

- **Blinkit (`https://blinkit.com/`)**: Returned `HTTP 403` (Cloudflare bot-protection challenge). The scanner recorded `scans.status = 'failed'`, `error_message = 'Website unavailable: HTTP 403 access blocked'`, and marked all 6 `scan_results` rows as `Website Unavailable` without fabricating `Not Found`.
- **Crashes / Timeouts / Incomplete Scans**: **0** crashes, **0** timeouts, and **0** incomplete scans across all 12 runs.

---

## 5. Data Quality, SQLite & CSV Consistency

- **Duplicate URLs / Platform Mismatches**: **0** duplicate `(scan_id, platform)` rows; all 72 new `scan_results` rows matched their respective platform domains (`validate_results.py` passed `12/12` with `0` errors and `0` warnings).
- **Evidence & Notes**: Every `Found` row includes `Found At` (`Footer`, `Header`, or `Other`), extraction method (`html-anchor` or `jsonld-sameAs`), source page URL, destination HTTP status, and final URL.
- **SQLite vs CSV Export**: Verified `126` total rows in `scan_results` matched `126` rows returned by `GET /backend/api/export_csv.php?type=csv`.

---

## 6. Bugs Found and Fixes Made

- No new bugs were encountered during this 12-company audit; no code changes were required.

---

## 7. Final Limitations

1. **Bot-Protected Websites**: Sites behind Cloudflare/WAF HTTP 403/429 challenges (such as Blinkit) cannot be inspected by automated headless browsers without bypassing access controls, and are reported as `Website Unavailable`.
2. **Crawl Budget (`--max-pages`)**: Fast 2-page scans inspect the homepage and one discovered internal page; deeper social links require `--max-pages 12` (the UI default).
3. **Client-Only JS Click Handlers**: Elements that navigate purely via opaque JavaScript state without `href`, `data-href`, `data-url`, `onclick` URLs, or JSON-LD `sameAs` cannot be statically resolved.

---

## 8. Overall Readiness Assessment

**READY FOR PRODUCTION USE** (within documented bot-protection boundaries).  
The multi-layer Python extractor (`extract_social_links.py`), automated validator (`validate_results.py`), PHP 8 background worker, SQLite persistence, and CSV/report exports all operated reliably across 12 diverse real-world websites with zero crashes, zero false positives, and 100% database-to-CSV consistency.
