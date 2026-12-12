#!/usr/bin/env python3
"""Validate the structure and consistency of the social-link results CSV."""
import csv, sys
from collections import defaultdict
from urllib.parse import urlparse

COLS = ["Company Name", "Website", "Date Checked", "Platform", "Status",
        "Profile URL", "Found At", "Notes"]
PLATFORMS = {
    "YouTube": ("youtube.com", "youtu.be"),
    "Instagram": ("instagram.com",),
    "Facebook": ("facebook.com", "fb.com"),
    "LinkedIn": ("linkedin.com",),
    "X": ("x.com", "twitter.com"),
    "Threads": ("threads.net", "threads.com"),
}
STATUSES = {"Found", "Not Found", "Unverified", "Website Unavailable"}

def host_matches(url, domains):
    parsed = urlparse(url)
    host = (parsed.hostname or "").lower()
    return parsed.scheme in ("http", "https") and any(host == d or host.endswith("." + d) for d in domains)

def main(path):
    errors, warnings = 0, 0
    try:
        with open(path, newline="", encoding="utf-8-sig") as f:
            reader = csv.DictReader(f)
            if not reader.fieldnames:
                raise ValueError("CSV has no header")
            missing = [c for c in COLS if c not in reader.fieldnames]
            if missing:
                print(f"FAIL: missing columns: {missing}")
                return 1
            rows = list(reader)
    except Exception as exc:
        print(f"FAIL: cannot read {path}: {exc}")
        return 1
    if not rows:
        print("FAIL: CSV contains no result rows")
        return 1

    by_company = defaultdict(list)
    for index, row in enumerate(rows, start=2):
        company = (row.get("Company Name") or "").strip()
        platform = (row.get("Platform") or "").strip()
        status = (row.get("Status") or "").strip()
        profile = (row.get("Profile URL") or "").strip()
        notes = (row.get("Notes") or "").strip()
        if not company:
            print(f"ERROR line {index}: missing company name"); errors += 1
        if platform not in PLATFORMS:
            print(f"ERROR line {index}: unknown platform {platform!r}"); errors += 1
            continue
        by_company[company].append(row)
        if status not in STATUSES:
            print(f"ERROR line {index}: invalid status {status!r}"); errors += 1
            continue
        if not (row.get("Website") or "").strip():
            print(f"ERROR line {index}: missing website"); errors += 1
        if not (row.get("Date Checked") or "").strip():
            print(f"ERROR line {index}: missing date"); errors += 1
        if status == "Found":
            if not profile:
                print(f"ERROR line {index}: Found but Profile URL is empty"); errors += 1
            elif not host_matches(profile, PLATFORMS[platform]):
                print(f"ERROR line {index}: URL host does not match {platform}: {profile}"); errors += 1
            if not (row.get("Found At") or "").strip():
                print(f"WARN line {index}: Found At is empty"); warnings += 1
            if not notes:
                print(f"WARN line {index}: destination check details missing"); warnings += 1
        elif status == "Unverified" and not notes:
            print(f"ERROR line {index}: Unverified needs an explanation"); errors += 1
        elif status in ("Not Found", "Website Unavailable") and profile:
            print(f"WARN line {index}: {status} row unexpectedly contains a profile URL"); warnings += 1

    for company, company_rows in by_company.items():
        platforms = [r["Platform"] for r in company_rows]
        for platform in PLATFORMS:
            count = platforms.count(platform)
            if count != 1:
                print(f"ERROR {company}: expected exactly one {platform} row, found {count}")
                errors += 1
        unavailable = [r["Status"] == "Website Unavailable" for r in company_rows]
        if any(unavailable) and not all(unavailable):
            print(f"ERROR {company}: Website Unavailable must apply consistently to all six platforms")
            errors += 1

    counts = defaultdict(int)
    for row in rows:
        counts[row["Status"]] += 1
    print(f"Companies: {len(by_company)} | Rows: {len(rows)} | Statuses: {dict(counts)}")
    print(f"Errors: {errors} | Warnings: {warnings} | {'PASS' if errors == 0 else 'FAIL'}")
    return 0 if errors == 0 else 1

if __name__ == "__main__":
    sys.exit(main(sys.argv[1] if len(sys.argv) > 1 else "04_Results/social_links_master.csv"))
