# Website Social Links Check

Checks whether a company's official website links to six platforms:
YouTube, Instagram, Facebook, LinkedIn, X and Threads, and shows the result.

Source task (Trello): "Check if the website has Social links. Check the
bare minimum links if they have and show it."

## Files
- **SKILL.md**: the method, statuses and output format.
- **AGENTS.md**: rules for the AI agent doing the work.
- **01_Input**: company list (`Company Name`, `Website URL`).
- **02_Research**: optional notes.
- **03_Screenshots**: optional evidence.
- **04_Results**: `social_links_master.csv` and `run_log.txt` (what happened, step by step, and where errors occurred).
- **05_Reports**: optional summary.
- **extract_social_links.py**: does the extraction (reads real page links, writes CSV + log).
- **validate_results.py**: automated checker for the results file (no AI tokens used).

## How to run
1. Create `Website_Social_Links_Verification` with the five folders above
   and save these three `.md` files in it.
2. Put the company list in `01_Input` (or paste it into the chat).
3. Run `python extract_social_links.py --input 01_Input/website_list.csv --browser`
   (or tell the agent: "Follow AGENTS.md for this list"; it will run the script).
4. Run `python validate_results.py 04_Results/social_links_master.csv` (the automated test).
5. Review the summary table, `run_log.txt` and any `Unverified` items.

## Statuses
- **Found**: the official website links to a profile URL on that platform.
- **Not Found**: relevant pages were checked and there is no link.
- **Unverified**: a possible link exists but cannot be confirmed (note explains why).
- **Website Unavailable**: the site could not be opened.

Never guess. If unsure, use `Unverified`.
