# Website Social Links Verification Dashboard

A full-stack dashboard built with **HTML5, CSS3, Vanilla JavaScript, Chart.js, PHP 8+, and SQLite**, integrated with the existing `extract_social_links.py` scanner.

## Prerequisites (Windows)

1. **PHP 8+** with `pdo_sqlite` enabled (`php -m` should list `PDO` and `pdo_sqlite`).
2. **Python 3.10+** with required packages:
   ```powershell
   pip install requests beautifulsoup4
   # Optional for --browser mode:
   pip install playwright
   playwright install chromium
   ```

## How to Run on Windows

1. Open PowerShell or Command Prompt in the project directory:
   ```powershell
   cd C:\Users\phalguni\Desktop\Website_Social_Links_Verification
   ```
2. Start the PHP built-in server with the security router:
   ```powershell
   php -S 127.0.0.1:8000 router.php
   ```
3. Open your browser to:
   - `http://127.0.0.1:8000`

The SQLite database (`backend/database/database.sqlite`) is created automatically on the first request.

## Architecture Overview

- **Frontend (`frontend/`)**: Single-page dashboard (`index.html`, `css/style.css`, `js/app.js`) communicating with `/backend/api/*.php` via `fetch()` using session-bound `X-CSRF-Token` headers.
- **Backend (`backend/`)**:
  - `config/database.php`: PDO SQLite connection (WAL mode, foreign keys enabled) and schema initialization (`scans`, `scan_results`, `settings`).
  - `config/security.php`: Session CSRF tokens, HTTP/HTTPS URL validation, JSON helpers.
  - `services/scanner.php` & `worker.php`: Launches `extract_social_links.py` asynchronously in a background PHP CLI worker using `proc_open()` and `escapeshellarg()`, captures stdout/stderr, parses the per-job CSV (`04_Results/jobs/scan_<id>.csv`), and imports all 6 platform rows into SQLite.
  - `api/*.php`: REST endpoints for starting scans, polling live status/logs, dashboard KPIs, scan history (with filtering & delete), results filtering, CSV/Markdown report export, and settings.
- **Router (`router.php` & `index.php`)**: Serves the dashboard at `/` and blocks direct HTTP access to `backend/database/`, `backend/config/`, `backend/services/`, and raw project folders.
