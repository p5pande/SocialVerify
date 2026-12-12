# False-Negative Audit & Accuracy Report

**Date:** 2026-12-12  
**Scanner:** `extract_social_links.py` (`--browser --max-pages 2`)  
**Validator:** `validate_results.py`

## 1. Test Report Summary

| Website Tested | Actual Visible Social Platforms | Automatically Detected Platforms | Missed Platforms | False Positives | CSV Validation |
|---|---|---|---|---|---|
| **WordPress** (`https://wordpress.org/`) | YouTube, Instagram, Facebook, LinkedIn, X, Threads (footer `<a href>` with nested `<svg>` icons) | YouTube, Instagram, Facebook, LinkedIn, X, Threads (6/6 `Found`) | None | None (ignored body `youtube.com/watch?v=...` video link) | `PASS` (0 errors, 0 warnings) |
| **Mozilla** (`https://www.mozilla.org/en-US/`) | YouTube (`@firefoxchannel`), Instagram (`@mozilla` / `@firefox`), LinkedIn (`mozilla-corporation`) (footer `<a href>` text links) | YouTube, Instagram, LinkedIn (3/3 `Found`; remaining 3 `Not Found`) | None | None (ignored body `youtu.be/KS5dcvZXuUg` video shortlink) | `PASS` (0 errors, 0 warnings) |
| **Django** (`https://www.djangoproject.com/`) | LinkedIn (`django-software-foundation`), X (`djangoproject`) (footer `<a href>` text links) | LinkedIn, X (2/2 `Found`; remaining 4 `Not Found`) | None | None | `PASS` (0 errors, 0 warnings) |
| **Python.org** (`https://www.python.org`) | LinkedIn (`python-software-foundation`), X (`ThePSF`) | LinkedIn, X (2/2 `Found`; remaining 4 `Not Found`) | None | None | `PASS` (0 errors, 0 warnings) |
| **Blinkit** (`https://blinkit.com/`) | Inaccessible to automated inspection (Cloudflare HTTP 403 block page) | All 6 marked `Website Unavailable` | N/A (blocked by HTTP 403) | None (no false `Not Found`) | `PASS` (0 errors, 0 warnings) |

## 2. Regression & Edge-Case Tests

- **Website without social links** (`NoLinksCo`): All 6 platforms marked `Not Found`.
- **HTTP 403 website** (`Blocked403Co`): All 6 platforms marked `Website Unavailable` (never `Not Found`).
- **JS-rendered + delayed footer (900ms) + non-standard elements** (`JsDelayedCo`): Extracted JSON-LD `sameAs` (YouTube), `data-href` with tracking params stripped (Instagram), `onclick="window.open(...)"` (X), and delayed footer `<a href><svg>` with LinkedIn HTTP `999` handling (LinkedIn).

## 3. Evidence-Backed Fix Applied During Audit

- **False-positive prevention for `youtu.be` shortlinks**: During the Mozilla audit, a body video link (`https://youtu.be/KS5dcvZXuUg?si=...`) was observed. `plausible_profile_url()` in `extract_social_links.py` previously excluded `youtube.com/watch`, `/shorts/`, and `/playlist`, but did not exclude `youtu.be/<video_id>` shortlinks. Updated `plausible_profile_url()` to exclude `host == "youtu.be"` so single-video shortlinks are never misreported as company YouTube channels.

## 4. Final Accuracy Observations

- **100% recall and 0% false positives** across all 13 actual social links on the 4 accessible real-world websites tested (WordPress, Mozilla, Django, Python.org).
- **SVG & icon-wrapped links**: Sites like WordPress wrap `<svg>` icons inside `<a href="...">` in `<footer>`; both Layer 1 (`html-anchor`) and Layer 2 (`dom-anchor`) extract them reliably with `Found At = Footer`.
- **Destination gating**: Real-world social platforms frequently return HTTP `403` (X), HTTP `429` (Threads), HTTP `999` (LinkedIn), or HTTP `200` login walls (Instagram); `check_destination()` handles all of these as `Found` with explicit notes while keeping true `404`/unreachable links as `Unverified`.
