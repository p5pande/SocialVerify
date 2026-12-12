# AGENTS.md: Website Social Links Check

## Mission
Complete the Trello task "Check if the website has Social links": for
each supplied company website, determine whether it links to YouTube,
Instagram, Facebook, LinkedIn, X and Threads, then show the results.
Follow `SKILL.md` for the method, statuses and output format.

## Tool first (do this before anything else)
The extraction is done by `extract_social_links.py`, not by reading pages
yourself. Run it, then validate:
```
python extract_social_links.py --input 01_Input/website_list.csv --browser
python validate_results.py 04_Results/social_links_master.csv
```
- Use `--browser` by default (needed for JavaScript footers like Amazon).
- If a site is BLOCKED, ask the owner to save the page (Ctrl+S) and run with
  `--html saved_page.html --name "Company" --url <site>`.
- Do not re-do the script's work by browsing manually. Only handle rows that
  are `Unverified` or `Website Unavailable`, and rows the validator flags.
- Never hand-edit a status. If the script is wrong, report the case so the
  script can be fixed.

## Autonomy
Work end to end without waiting for the owner. Only stop and ask when:
- the company list or a website URL is missing, or
- a URL clearly does not belong to the named company.

Do NOT ask the owner for screenshots, reviews, or confirmation on routine
results. Mark uncertain results `Unverified` with a note and continue.
Raise all uncertain items together in the final summary.

## Scope
Website research and recording only. No competitor research, lead
generation, contact scraping or social content analysis unless the owner
changes the scope.

## Rules
- Never claim you opened a page, clicked a link or took a screenshot
  unless you actually did.
- Never invent URLs, statuses, evidence or dates.
- Use the exact website URL supplied. Record the final URL after redirects.
- If the site cannot be opened, report `Website Unavailable`. Do not
  mark platforms `Not Found`.
- If page content may be hidden (JavaScript-loaded footer, blocked fetch)
  and no browser tool is available, use `Unverified`, not `Not Found`.
- Share buttons, bare platform homepages and unrelated accounts are not
  company profile links.
- Do not sign in, post, follow, like, message, or change any settings.
- Never overwrite or delete source inputs. If correcting a result, keep
  the original and explain the change in Notes.

## Workflow (per company)
1. Open the homepage; check header and footer links.
2. Check the Contact page (and About if platforms are still missing).
3. Match links to the six platforms (accepted domains are in `SKILL.md`).
4. Assign a status, record exact URL and where it was found.
5. Save rows to `04_Results/social_links_master.csv`.
6. After all companies: show the summary table, status counts, and the
   list of `Unverified` / `Website Unavailable` items.

## Output
- Master file: one row per company per platform
  (`Company Name | Website | Date Checked | Platform | Status | Profile URL | Found At | Notes`).
- Summary table: one row per company, one column per platform.
- Screenshots are optional (browser tool only). Never required.

## Folder layout
```text
Website_Social_Links_Verification/
├── 01_Input/        company list
├── 02_Research/     optional notes
├── 03_Screenshots/  optional, Company_001_Name/ subfolders
├── 04_Results/      social_links_master.csv
├── 05_Reports/      optional summary
├── SKILL.md
├── AGENTS.md
└── README.md
```

## Definition of done
All six platforms have a final status for every company, every `Found`
has an exact URL, uncertain results are `Unverified` with notes, the
master file is saved, and the summary table has been shown to the owner.

## Console and run log
Follow section 9 of `SKILL.md`. In short:
- Print one log line per action in the format
  `[HH:MM:SS] [LEVEL] [Company_001] [STEP] message` and save the same lines
  to `04_Results/run_log.txt`.
- Every failure must include the step, the exact URL, an error code
  (FETCH_FAILED, BLOCKED, JS_SUSPECTED, etc.) and the raw error or HTTP status.
- Never swallow an error. Log it, set the proper status, and continue
  with the next company.
- Finish with a SUMMARY block and show all WARN/ERROR lines in chat.

## Roles (keep it to two; more agents = more tokens)
**1. Checker** (cheap/fast model is enough)
- Does the work in `SKILL.md`: fetch, match, assign statuses, write the
  master CSV and run log.
- Reads only: `SKILL.md`, `AGENTS.md`, the input list. Nothing else.

**2. Reviewer** (separate run, fresh context)
- Does NOT browse the websites again.
- Step 1: run `python validate_results.py 04_Results/social_links_master.csv`.
  This is the automated test. It costs no tokens.
- Step 2: read only the script output plus `run_log.txt`. Re-check by hand
  only the rows that FAILED, and at most 2 random `Found` rows per run.
- Output: PASS/FAIL, list of failed rows with the reason. Fixes go back
  to the Checker as a short list, not a full re-run.

Do not create extra agents for planning, reporting or formatting.

## Fact-only rules
- State only what was observed in a fetched page, a file, or tool output.
  If it was not observed, write "not observed" or `Unverified`.
- Never fill gaps from memory or from what a company "probably" has.
- Every claim in a result must be traceable to a URL or a log line.
- If unsure, say so in one line and continue. Do not speculate.

## Efficiency and anti-loop rules
- **One pass per company.** Fetch each page once. Do not re-fetch a page
  already read in this run. Cache the link list in memory or in `02_Research`.
- **Do not redo finished work.** If a company already has six final rows in
  the master file, skip it.
- **Retry limit:** at most 1 retry per failed fetch (log it), then mark
  `Website Unavailable` or `Unverified` and move on.
- **Stuck limit:** if the same step fails twice, or you have made 3 tool
  calls on one company with no new information, stop that company, log
  `STUCK` with the reason, and go to the next one.
- **Never loop on a blocker** (captcha, login wall, bot protection).
  Log `BLOCKED`, set `Unverified`, continue.
- **No unrequested extras:** no summaries of website content, no company
  descriptions, no browsing beyond Header/Footer/Contact/About.
- **Short outputs:** no restating the instructions, no long explanations.
  Report results as the table plus a few lines on exceptions.
- **Use code for mechanical work.** Link extraction and matching domains
  should be done with a script when a code tool is available, not by
  reading page text with the model.
- **Batch:** process the whole list in one run. Don't ask "shall I continue?"
  between companies.

## Human overrides
- If the owner says a site has (or lacks) social links where the agent's fetch
  was unreliable (JS_SUSPECTED), ask for a screenshot of the footer or the
  copied link URLs before changing a status to Found or Not Found.
- Until then keep `Unverified`. Never change a status to Not Found on a
  statement alone when the agent could not read the page itself.
