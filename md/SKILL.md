# Skill: Website Social Links Check

## 1. Purpose
For each company website, record whether it links to these six platforms
and show the result:

YouTube, Instagram, Facebook, LinkedIn, X (formerly Twitter), Threads.

This is a "bare minimum" check: does the official website link to the
platform, and what is the URL? Never guess a URL or mark a platform as
present because a similarly named account exists.

## 2. Input
A list with two columns: `Company Name`, `Website URL`.
(Format: CSV or XLSX in `01_Input/`, or pasted into chat.)
Use the URL exactly as supplied. Only ask the owner if a URL is missing
or clearly does not belong to the named company.

> **Automated:** `extract_social_links.py` performs this whole procedure
> (steps 1-5) and writes the CSV and log. The steps below are the logic it
> follows and the manual fallback if the script cannot be used.

## 3. Procedure (per company)
1. **Open the homepage.** Record the final URL after redirects. If it
   cannot be opened, set all six platforms to `Website Unavailable`
   (note the error) and move on.
2. **Collect links.** Extract every link (`href`) from the homepage, with
   priority on header and footer. Then check the Contact page, and the
   About page if still missing platforms.
3. **Match each platform** using the domains below.
4. **Assign a status** (section 4) and record the exact URL and where it
   was found (Header / Footer / Contact / About / Other).
5. **Write results** to the results file (section 5) and show the summary
   table to the owner.

### Platform domains
| Platform  | Accept                                  |
|-----------|-----------------------------------------|
| YouTube   | youtube.com, youtu.be                   |
| Instagram | instagram.com                           |
| Facebook  | facebook.com, fb.com                    |
| LinkedIn  | linkedin.com                            |
| X         | x.com, twitter.com                      |
| Threads   | threads.net, threads.com                |

### What does NOT count as a profile link
- Share/intent buttons (e.g. `facebook.com/sharer`, `twitter.com/intent`,
  `linkedin.com/shareArticle`).
- A bare platform homepage (e.g. `https://www.instagram.com/`).
- Links to a single post/video that are not the company's profile or
  channel, unless nothing else exists (then `Unverified`, say so in Notes).
- Embedded feed widgets with no profile link.

## 4. Statuses (use only these)
- **Found**: the official website links to a profile-shaped URL on that
  platform. A link published by the official site is itself the evidence
  of ownership. A login wall on the destination does NOT downgrade it.
- **Not Found**: homepage (header + footer) was read with link URLs, and the
  Contact and About pages were checked wherever the site gives a usable link
  to them, and no link to that platform exists. If no Contact/About link exists,
  say so in Notes (PAGE_NOT_FOUND). If the fetch returned no link URLs at all,
  use Unverified (JS_SUSPECTED), never Not Found.
- **Unverified**: a possible link exists but is broken, generic, points
  to a clearly different name, or the page could not be read reliably
  (e.g. footer loaded by JavaScript and no browser available). Explain in Notes.
- **Website Unavailable**: the website could not be opened.
- **Not Checked**: work in progress only. Never leave in a finished result.

Never use Not Found if the site was inaccessible or areas were skipped.

## 5. Output
**Master file** `04_Results/social_links_master.csv` (or .xlsx), one row
per company per platform:

`Company Name | Website | Date Checked | Platform | Status | Profile URL | Found At | Notes`

**Summary table** shown to the owner, one row per company:

`Company | YouTube | Instagram | Facebook | LinkedIn | X | Threads`

Each cell shows `Found`, `Not Found`, `Unverified` or `Website Unavailable`.
Add counts of each status and list any `Unverified` rows needing review.

## 6. Evidence
- Always record the exact URL and where it was found. That is the minimum evidence.
- Screenshots are **optional** and only taken when a browser tool is
  available: `website_footer.png` and, if practical, `<platform>_profile.png`
  in `03_Screenshots/Company_001_Name/`.
- If screenshots could not be taken, write "no screenshot (fetch only)"
  in Notes. Do not claim a screenshot exists when it does not.

## 7. Quality rules
- Never invent URLs, evidence, or check dates.
- Keep URLs exactly as published. Do not shorten or rewrite them.
- Keep `Not Found` separate from `Unverified`.
- Do not sign in, follow, like, message, or change anything.
- Do not bypass access controls or access private content.
- Keep request volume reasonable (no aggressive crawling).

## 8. Done when
- [ ] Every company has six rows with a status (none `Not Checked`).
- [ ] Every `Found` row has an exact URL and a Found At location.
- [ ] `Unverified` / `Website Unavailable` rows have an explanatory note.
- [ ] Master file saved and summary table shown.
- [ ] `run_log.txt` saved; all WARN/ERROR lines shown to the owner.

## 9. Console output and run log
Print a live log line for every action and save the same lines to
`04_Results/run_log.txt`. Log only what was actually done.

**Line format:**
`[HH:MM:SS] [LEVEL] [Company_001] [STEP] message`

**Levels:** `INFO` (action started), `OK` (action succeeded),
`WARN` (problem, can continue), `ERROR` (action failed).

**Steps:** `OPEN_HOME`, `COLLECT_LINKS`, `CHECK_CONTACT`, `CHECK_ABOUT`,
`MATCH`, `SAVE`, `SUMMARY`.

**Error codes** (put in the message, with the exact URL and the raw
error text or HTTP status):
| Code | Meaning |
|------|---------|
| BAD_URL | URL missing or malformed |
| FETCH_FAILED | DNS error, timeout, connection refused, 5xx |
| BLOCKED | 403/429 or bot protection page |
| REDIRECT | Final URL differs from the supplied URL (log both) |
| JS_SUSPECTED | Page has almost no links, so the footer may load via JavaScript |
| PAGE_NOT_FOUND | Contact/About link was missing or returned 404 |
| NO_LINK | Page read fine, platform link not present |
| SHARE_LINK_IGNORED | Share button or bare homepage skipped |
| SAVE_FAILED | Could not write results or log file |

**Example:**
```text
[10:02:11] [INFO]  [Company_001] [OPEN_HOME]     Fetching https://example.com
[10:02:13] [OK]    [Company_001] [OPEN_HOME]     200 OK, final URL https://www.example.com/
[10:02:13] [OK]    [Company_001] [COLLECT_LINKS] 47 links found (header 8, footer 21)
[10:02:13] [OK]    [Company_001] [MATCH]         Instagram -> https://instagram.com/example (Footer) = Found
[10:02:13] [WARN]  [Company_001] [MATCH]         Facebook sharer link ignored (SHARE_LINK_IGNORED)
[10:02:14] [WARN]  [Company_001] [CHECK_CONTACT] /contact returned 404 (PAGE_NOT_FOUND)
[10:02:14] [OK]    [Company_001] [MATCH]         Threads = Not Found (NO_LINK; checked home, About)
[10:02:20] [ERROR] [Company_002] [OPEN_HOME]     https://bad.example FETCH_FAILED: DNS lookup failed
[10:02:20] [WARN]  [Company_002] [SUMMARY]       All 6 platforms = Website Unavailable
```

**Rules**
- Never hide or skip an ERROR or WARN. Do not retry silently; log each retry.
- Every non-Found result must have a matching log line explaining why.
- End the run with a `SUMMARY` block: companies processed, status counts,
  number of ERROR and WARN lines, and which companies need review.
- Show the ERROR/WARN lines to the owner in chat, not only in the file.
