(() => {
  'use strict';

  const API_BASE = '/backend/api';

  const state = {
    csrfToken: '',
    currentView: 'dashboard',
    dashboardRange: 'all',
    lastDashboardData: null,
    activePollTimer: null,
    activeJobId: null,
    selectedScanIdForResults: null,
    pendingDeleteId: null,
    pendingStopId: null,
    pendingStopName: '',
    charts: {
      platform: null,
      status: null,
    },
    history: {
      page: 1,
      perPage: 10,
      sortBy: 'id',
      sortDir: 'desc',
    },
    results: {
      page: 1,
      perPage: 25,
      sortBy: 'id',
      sortDir: 'desc',
    },
  };

  const VIEW_TITLES = {
    dashboard: 'Dashboard',
    'new-scan': 'New Website Scan',
    history: 'Scan History',
    results: 'Results',
    reports: 'Reports',
  };

  // --- Security & Formatting Helpers ---

  function escapeHtml(value) {
    if (value === null || value === undefined) return '';
    return String(value)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  function isSafeHttpUrl(url) {
    if (!url || typeof url !== 'string') return false;
    try {
      const parsed = new URL(url.trim());
      return parsed.protocol === 'http:' || parsed.protocol === 'https:';
    } catch {
      return false;
    }
  }

  function renderExternalLink(url, label = null) {
    if (!isSafeHttpUrl(url)) {
      return '<span class="text-muted">—</span>';
    }
    const safeUrl = escapeHtml(url.trim());
    const safeLabel = escapeHtml(label || url.trim());
    return `<a href="${safeUrl}" target="_blank" rel="noopener noreferrer" title="${safeUrl}">${safeLabel}</a>`;
  }

  function formatPlatformLabel(platform) {
    return platform === 'X' ? 'X (Twitter)' : escapeHtml(platform);
  }

  function statusBadge(status) {
    const slug = String(status || 'unknown')
      .toLowerCase()
      .replace(/[^a-z0-9]+/g, '-');
    return `<span class="badge badge-${slug}">${escapeHtml(status)}</span>`;
  }

  function scanActionButtons(status, id, companyName) {
    const scanId = Number(id);
    const safeName = escapeHtml(companyName);
    const button = (action, label, style = 'btn-secondary') =>
      `<button class="btn ${style} btn-sm" data-action="scan-${action}" data-id="${scanId}" data-name="${safeName}" type="button">${label}</button>`;

    if (status === 'running') {
      return button('pause', 'Pause') + button('stop', 'Stop');
    }
    if (status === 'queued' || status === 'pausing') {
      return button('stop', 'Stop');
    }
    if (status === 'paused') {
      return button('resume', 'Resume') + button('stop', 'Stop');
    }
    if (['completed', 'failed', 'stopped'].includes(status)) {
      return button('delete', 'Delete', 'btn-danger');
    }
    return '';
  }

  function showToast(message, type = 'info') {
    const container = document.getElementById('toastContainer');
    const toast = document.createElement('div');
    toast.className = `toast toast-${type}`;
    toast.textContent = message;
    container.appendChild(toast);
    setTimeout(() => toast.remove(), 4000);
  }

  async function refreshWithFeedback(button, loadData) {
    const originalText = button.textContent;
    button.disabled = true;
    button.setAttribute('aria-busy', 'true');
    button.textContent = 'Refreshing...';
    try {
      await loadData();
    } finally {
      button.disabled = false;
      button.removeAttribute('aria-busy');
      button.textContent = originalText;
    }
  }

  // --- Theme Management ---

  function getCurrentTheme() {
    return document.documentElement.getAttribute('data-theme') === 'dark' ? 'dark' : 'light';
  }

  function applyTheme(theme) {
    const valid = theme === 'dark' ? 'dark' : 'light';
    document.documentElement.setAttribute('data-theme', valid);
    localStorage.setItem('sv_theme', valid);

    const icon = document.getElementById('themeToggleIcon');
    const label = document.getElementById('themeToggleLabel');
    if (icon) icon.textContent = valid === 'dark' ? '☀️' : '🌙';
    if (label) label.textContent = valid === 'dark' ? 'Light' : 'Dark';

    if (state.lastDashboardData && state.currentView === 'dashboard') {
      renderAllCharts(state.lastDashboardData);
    }
  }

  function getChartColors() {
    const dark = getCurrentTheme() === 'dark';
    return {
      text: dark ? '#cbd5e1' : '#334155',
      grid: dark ? 'rgba(148, 163, 184, 0.14)' : 'rgba(15, 23, 42, 0.08)',
      found: '#10b981',
      notFound: '#64748b',
      unverified: '#f59e0b',
      unavailable: '#ef4444',
      running: '#0ea5e9',
    };
  }

  // --- API Helpers ---

  async function ensureCsrfToken() {
    if (state.csrfToken) return state.csrfToken;
    const res = await fetch(`${API_BASE}/csrf_token.php`, { credentials: 'same-origin' });
    const data = await res.json();
    if (data && data.csrf_token) {
      state.csrfToken = data.csrf_token;
    }
    return state.csrfToken;
  }

  async function apiGet(endpoint) {
    const res = await fetch(`${API_BASE}/${endpoint}`, { credentials: 'same-origin' });
    const data = await res.json();
    if (!res.ok || !data.success) {
      throw new Error(data.error || `Request failed (${res.status})`);
    }
    return data;
  }

  async function apiMutate(endpoint, method, payload = {}) {
    const token = await ensureCsrfToken();
    const res = await fetch(`${API_BASE}/${endpoint}`, {
      method,
      credentials: 'same-origin',
      headers: {
        'Content-Type': 'application/json',
        'X-CSRF-Token': token,
      },
      body: JSON.stringify(payload),
    });
    const data = await res.json();
    if (!res.ok || !data.success) {
      throw new Error(data.error || `Request failed (${res.status})`);
    }
    return data;
  }

  // --- Navigation ---

  function switchView(viewName) {
    if (!VIEW_TITLES[viewName]) return;
    state.currentView = viewName;

    document.querySelectorAll('.nav-item').forEach((btn) => {
      btn.classList.toggle('active', btn.dataset.view === viewName);
    });
    document.querySelectorAll('.view').forEach((sec) => {
      sec.classList.toggle('active', sec.id === `view-${viewName}`);
    });
    document.getElementById('pageTitle').textContent = VIEW_TITLES[viewName];
    document.getElementById('breadcrumbPage').textContent = VIEW_TITLES[viewName];

    closeMobileSidebar();

    if (viewName === 'dashboard') loadDashboard();
    if (viewName === 'history') loadHistory();
    if (viewName === 'results') loadResults();
    if (viewName === 'reports') loadReports();
  }

  function openMobileSidebar() {
    document.getElementById('sidebar').classList.add('open');
    document.getElementById('sidebarBackdrop').classList.add('open');
  }

  function closeMobileSidebar() {
    document.getElementById('sidebar').classList.remove('open');
    document.getElementById('sidebarBackdrop').classList.remove('open');
  }

  // --- Dashboard View ---

  async function loadDashboard() {
    try {
      const data = await apiGet(`dashboard_stats.php?range=${encodeURIComponent(state.dashboardRange)}`);
      state.lastDashboardData = data;
      const dk = data.detailed_kpis;

      const welcomeEl = document.getElementById('welcomeEmptyState');
      const contentEl = document.getElementById('dashboardContent');

      if (dk.total_websites_scanned === 0 && state.dashboardRange === 'all') {
        welcomeEl.classList.remove('hidden');
        contentEl.classList.add('hidden');
        destroyChart('platform');
        destroyChart('status');
        return;
      }

      welcomeEl.classList.add('hidden');
      contentEl.classList.remove('hidden');

      document.getElementById('dashboardPeriodLabel').textContent = `Showing ${data.period_label}`;
      document.getElementById('kpi-websites-scanned').textContent = dk.total_websites_scanned;
      document.getElementById('kpi-found').textContent = dk.found;
      document.getElementById('kpi-not-found').textContent = dk.not_found;
      document.getElementById('kpi-unavailable').textContent = dk.website_unavailable;

      renderAllCharts(data);
      renderRecentScans(data.recent_scans);
    } catch (err) {
      showToast(err.message, 'error');
    }
  }

  function destroyChart(key) {
    if (state.charts[key]) {
      state.charts[key].destroy();
      state.charts[key] = null;
    }
  }

  function renderAllCharts(data) {
    renderPlatformChart(data.platform_distribution);
    renderStatusChart(data.detailed_kpis);
  }

  function renderPlatformChart(distribution) {
    const canvas = document.getElementById('platformChart');
    const emptyEl = document.getElementById('platformChartEmpty');
    const hasData = distribution && distribution.some((d) => d.total > 0);

    if (!hasData || typeof Chart === 'undefined') {
      destroyChart('platform');
      canvas.classList.add('hidden');
      emptyEl.classList.remove('hidden');
      return;
    }

    canvas.classList.remove('hidden');
    emptyEl.classList.add('hidden');
    const colors = getChartColors();

    destroyChart('platform');
    state.charts.platform = new Chart(canvas, {
      type: 'bar',
      data: {
        labels: distribution.map((d) => (d.platform === 'X' ? 'X (Twitter)' : d.platform)),
        datasets: [
          { label: 'Found', data: distribution.map((d) => d.found), backgroundColor: colors.found },
          { label: 'Not Found', data: distribution.map((d) => d.not_found), backgroundColor: colors.notFound },
          { label: 'Unverified', data: distribution.map((d) => d.unverified), backgroundColor: colors.unverified },
          { label: 'Website Unavailable', data: distribution.map((d) => d.unavailable), backgroundColor: colors.unavailable },
        ],
      },
      options: {
        indexAxis: 'y',
        responsive: true,
        maintainAspectRatio: false,
        scales: {
          x: { stacked: true, beginAtZero: true, ticks: { precision: 0, color: colors.text }, grid: { color: colors.grid } },
          y: { stacked: true, ticks: { color: colors.text }, grid: { display: false } },
        },
        plugins: {
          legend: { position: 'bottom', labels: { color: colors.text, boxWidth: 12 } },
        },
      },
    });
  }

  function renderStatusChart(dk) {
    const canvas = document.getElementById('statusChart');
    const emptyEl = document.getElementById('statusChartEmpty');
    const total = dk.total_websites_scanned || 0;

    if (total === 0 || typeof Chart === 'undefined') {
      destroyChart('status');
      canvas.classList.add('hidden');
      emptyEl.classList.remove('hidden');
      return;
    }

    canvas.classList.remove('hidden');
    emptyEl.classList.add('hidden');
    const colors = getChartColors();

    destroyChart('status');
    state.charts.status = new Chart(canvas, {
      type: 'doughnut',
      data: {
        labels: ['Completed', 'Failed', 'Running', 'Queued'],
        datasets: [{
          data: [dk.successful_scans, dk.failed_scans, dk.running_scans, dk.queued_scans],
          backgroundColor: [colors.found, colors.unavailable, colors.running, colors.unverified],
          borderWidth: 0,
        }],
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        cutout: '62%',
        plugins: {
          legend: { position: 'bottom', labels: { color: colors.text, boxWidth: 12 } },
          tooltip: {
            callbacks: {
              label: (ctx) => {
                const val = ctx.parsed || 0;
                const pct = total > 0 ? ((val / total) * 100).toFixed(1) : '0.0';
                return ` ${ctx.label}: ${val} (${pct}%)`;
              },
            },
          },
        },
      },
    });
  }

  function renderRecentScans(scans) {
    const tbody = document.getElementById('recentScansBody');
    const emptyEl = document.getElementById('recentScansEmpty');
    if (!scans || scans.length === 0) {
      tbody.innerHTML = '';
      emptyEl.classList.remove('hidden');
      return;
    }
    emptyEl.classList.add('hidden');
    tbody.innerHTML = scans.slice(0, 5).map((s) => `
      <tr>
        <td><strong>${escapeHtml(s.company_name)}</strong></td>
        <td>${statusBadge(s.status)}</td>
        <td>${Number(s.links_found)} / 6</td>
        <td>${escapeHtml(s.created_at)}</td>
      </tr>
    `).join('');
  }

  // --- New Website Scan & Live Polling ---

  async function loadSettingsIntoScanForm() {
    try {
      const data = await apiGet('settings.php');
      const s = data.settings;
      document.getElementById('maxPages').value = s.default_max_pages;
      document.getElementById('useBrowser').checked = Boolean(s.default_browser_mode);
    } catch {
      // Silent prefill fallback
    }
  }

  async function handleStartScan(e) {
    e.preventDefault();
    const errorBox = document.getElementById('scanFormError');
    errorBox.classList.add('hidden');
    errorBox.textContent = '';

    const companyName = document.getElementById('companyName').value.trim();
    const websiteUrl = document.getElementById('websiteUrl').value.trim();
    const maxPages = parseInt(document.getElementById('maxPages').value, 10);
    const useBrowser = document.getElementById('useBrowser').checked;

    if (!companyName) {
      errorBox.textContent = 'Company Name is required.';
      errorBox.classList.remove('hidden');
      return;
    }
    if (!isSafeHttpUrl(websiteUrl)) {
      errorBox.textContent = 'Please enter a valid HTTP or HTTPS URL (e.g., https://example.com).';
      errorBox.classList.remove('hidden');
      return;
    }
    if (Number.isNaN(maxPages) || maxPages < 1 || maxPages > 50) {
      errorBox.textContent = 'Maximum pages must be between 1 and 50.';
      errorBox.classList.remove('hidden');
      return;
    }

    const startBtn = document.getElementById('startScanBtn');
    const startBtnText = document.getElementById('startScanBtnText');
    startBtn.disabled = true;
    startBtnText.textContent = 'Starting...';

    try {
      const data = await apiMutate('start_scan.php', 'POST', {
        company_name: companyName,
        website_url: websiteUrl,
        max_pages: maxPages,
        use_browser: useBrowser,
      });

      showToast(`Scan #${data.job_id} started for ${data.company_name}`, 'success');
      startPollingScan(data.job_id);
    } catch (err) {
      errorBox.textContent = err.message;
      errorBox.classList.remove('hidden');
    } finally {
      startBtn.disabled = false;
      startBtnText.textContent = 'Start Scan';
    }
  }

  function stopPolling() {
    if (state.activePollTimer) {
      clearInterval(state.activePollTimer);
      state.activePollTimer = null;
    }
  }

  function updateLiveScanControls(scan) {
    const active = ['queued', 'running', 'pausing', 'paused', 'stopping'].includes(scan.status);
    const buttons = {
      pause: document.getElementById('livePauseBtn'),
      resume: document.getElementById('liveResumeBtn'),
      stop: document.getElementById('liveStopBtn'),
      delete: document.getElementById('liveDeleteBtn'),
    };
    Object.values(buttons).forEach((button) => {
      button.dataset.id = String(scan.id);
      button.dataset.name = scan.company_name;
    });
    buttons.pause.classList.toggle('hidden', scan.status !== 'running');
    buttons.resume.classList.toggle('hidden', scan.status !== 'paused');
    buttons.stop.classList.toggle('hidden', !['queued', 'running', 'pausing', 'paused'].includes(scan.status));
    buttons.delete.classList.toggle('hidden', !['completed', 'failed', 'stopped'].includes(scan.status));
    return active;
  }

  function startPollingScan(jobId) {
    stopPolling();
    state.activeJobId = jobId;

    const panel = document.getElementById('liveScanPanel');
    panel.classList.remove('hidden');
    document.getElementById('liveResultsPreview').classList.add('hidden');
    document.getElementById('liveErrorBox').classList.add('hidden');
    document.getElementById('liveLogOutput').textContent = 'Starting website scan...';

    const poll = async () => {
      try {
        const data = await apiGet(`scan_status.php?id=${encodeURIComponent(jobId)}`);
        const s = data.scan;

        document.getElementById('liveJobId').textContent = `#${s.id}`;
        document.getElementById('liveCompany').textContent = s.company_name;
        document.getElementById('liveUrl').innerHTML = renderExternalLink(s.website_url);
        document.getElementById('liveStartedAt').textContent = s.started_at || s.created_at;

        const badge = document.getElementById('liveStatusBadge');
        badge.className = `badge badge-${s.status}`;
        badge.textContent = s.status;

        const spinner = document.getElementById('liveSpinner');
        const isActive = updateLiveScanControls(s);
        spinner.classList.toggle('hidden', !['queued', 'running', 'pausing', 'stopping'].includes(s.status));

        const logText = s.live_log || s.stdout_log || (isActive ? 'Scanning website...' : 'No log output.');
        const logEl = document.getElementById('liveLogOutput');
        logEl.textContent = logText;
        logEl.scrollTop = logEl.scrollHeight;

        if (s.error_message) {
          const errEl = document.getElementById('liveErrorBox');
          errEl.textContent = s.error_message;
          errEl.classList.remove('hidden');
        }

        if (!isActive) {
          stopPolling();
          if (data.results && data.results.length > 0) {
            renderLiveResultsPreview(data.results, s.id);
          }
          if (s.status === 'completed') {
            showToast(`Scan #${s.id} completed (${s.links_found} profiles found).`, 'success');
          } else if (s.status === 'failed') {
            showToast(`Scan #${s.id} failed: ${s.error_message || 'Check error details.'}`, 'error');
          } else if (s.status === 'stopped') {
            showToast(`Scan #${s.id} stopped. Collected results were preserved.`, 'info');
          }
        }
      } catch (err) {
        stopPolling();
        showToast(`Status polling error: ${err.message}`, 'error');
      }
    };

    poll();
    state.activePollTimer = setInterval(poll, 1500);
  }

  function renderLiveResultsPreview(results, scanId) {
    const wrap = document.getElementById('liveResultsPreview');
    const tbody = document.getElementById('liveResultsBody');
    wrap.classList.remove('hidden');

    tbody.innerHTML = results.map((r) => `
      <tr>
        <td><strong>${formatPlatformLabel(r.platform)}</strong></td>
        <td>${statusBadge(r.status)}</td>
        <td class="url-cell">${renderExternalLink(r.profile_url)}</td>
        <td>${escapeHtml(r.found_at || '—')}</td>
      </tr>
    `).join('');

    document.getElementById('viewFullResultsBtn').onclick = () => {
      state.selectedScanIdForResults = scanId;
      state.results.page = 1;
      switchView('results');
    };
  }

  function resetScanForm() {
    document.getElementById('newScanForm').reset();
    document.getElementById('scanFormError').classList.add('hidden');
    loadSettingsIntoScanForm();
  }

  // --- Scan History View ---

  async function loadHistory() {
    const search = document.getElementById('historySearch').value.trim();
    const status = document.getElementById('historyStatus').value;
    const dateFrom = document.getElementById('historyDateFrom').value;
    const dateTo = document.getElementById('historyDateTo').value;

    const params = new URLSearchParams({
      page: String(state.history.page),
      per_page: String(state.history.perPage),
      sort_by: state.history.sortBy,
      sort_dir: state.history.sortDir,
    });
    if (search) params.set('search', search);
    if (status) params.set('status', status);
    if (dateFrom) params.set('date_from', dateFrom);
    if (dateTo) params.set('date_to', dateTo);

    try {
      const data = await apiGet(`scan_history.php?${params.toString()}`);
      const tbody = document.getElementById('historyTableBody');
      const emptyEl = document.getElementById('historyEmpty');
      const pg = data.pagination;

      state.history.page = pg.page;
      document.getElementById('historyTotalLabel').textContent = `${pg.total} total scan${pg.total === 1 ? '' : 's'}`;
      document.getElementById('historyPageInfo').textContent = `Page ${pg.page} of ${pg.total_pages} (${pg.total} records)`;
      document.getElementById('historyPrevBtn').disabled = pg.page <= 1;
      document.getElementById('historyNextBtn').disabled = pg.page >= pg.total_pages;

      if (!data.scans || data.scans.length === 0) {
        tbody.innerHTML = '';
        emptyEl.classList.remove('hidden');
        return;
      }

      emptyEl.classList.add('hidden');
      tbody.innerHTML = data.scans.map((s) => `
        <tr>
          <td><strong>${escapeHtml(s.company_name)}</strong></td>
          <td class="url-cell">${renderExternalLink(s.website_url)}</td>
          <td>${escapeHtml(s.created_at)}</td>
          <td>${statusBadge(s.status)}</td>
          <td>${Number(s.links_found)} / 6</td>
          <td>
            <div class="header-actions">
              <button class="btn btn-ghost btn-sm" data-action="view-results" data-id="${Number(s.id)}" type="button">View Results</button>
              ${scanActionButtons(s.status, s.id, s.company_name)}
            </div>
          </td>
        </tr>
      `).join('');
    } catch (err) {
      showToast(err.message, 'error');
    }
  }

  function openDeleteModal(scanId, companyName) {
    state.pendingStopId = null;
    state.pendingStopName = '';
    state.pendingDeleteId = scanId;
    document.getElementById('confirmModalTitle').textContent = 'Delete Scan Record';
    document.getElementById('confirmModalText').textContent =
      `Are you sure you want to delete scan #${scanId} for "${companyName}" and all its verification results?`;
    document.getElementById('confirmDeleteBtn').textContent = 'Delete';
    document.getElementById('confirmModal').classList.remove('hidden');
  }

  function openStopModal(scanId, companyName) {
    state.pendingDeleteId = null;
    state.pendingStopId = scanId;
    state.pendingStopName = companyName;
    document.getElementById('confirmModalTitle').textContent = 'Stop Scan';
    document.getElementById('confirmModalText').textContent =
      `Stop scan #${scanId} for "${companyName}"? Results collected so far will be preserved.`;
    document.getElementById('confirmDeleteBtn').textContent = 'Stop Scan';
    document.getElementById('confirmModal').classList.remove('hidden');
  }

  async function runScanAction(scanId, action, companyName, button = null, confirmed = false) {
    if (action === 'delete') {
      openDeleteModal(scanId, companyName);
      return;
    }
    if (action === 'stop' && !confirmed) {
      openStopModal(scanId, companyName);
      return;
    }

    if (button) button.disabled = true;
    try {
      const data = await apiMutate('scan_control.php', 'POST', { id: scanId, action });
      const status = data.scan.status;
      if (action === 'pause') {
        showToast(`Pause requested for scan #${scanId}.`, 'info');
      } else if (action === 'resume') {
        showToast(`Scan #${scanId} resumed.`, 'success');
      } else if (status === 'stopping') {
        showToast(`Stop requested for scan #${scanId}; waiting for the current operation to finish.`, 'info');
      } else {
        showToast(`Scan #${scanId} stopped.`, 'success');
      }

      if (state.currentView === 'history') await loadHistory();
      if (state.currentView === 'results') await loadResults();
    } catch (err) {
      showToast(err.message, 'error');
      if (state.currentView === 'history') await loadHistory();
      if (state.currentView === 'results') await loadResults();
    } finally {
      if (button) button.disabled = false;
    }
  }

  function closeDeleteModal() {
    state.pendingDeleteId = null;
    state.pendingStopId = null;
    state.pendingStopName = '';
    document.getElementById('confirmModalTitle').textContent = 'Delete Scan Record';
    document.getElementById('confirmDeleteBtn').textContent = 'Delete';
    document.getElementById('confirmModal').classList.add('hidden');
  }

  async function confirmStopScan() {
    if (!state.pendingStopId) return;
    const id = state.pendingStopId;
    const companyName = state.pendingStopName;
    closeDeleteModal();
    await runScanAction(id, 'stop', companyName, null, true);
  }

  async function confirmDeleteScan() {
    if (!state.pendingDeleteId) return;
    const id = state.pendingDeleteId;
    try {
      await apiMutate(`scan_history.php?id=${encodeURIComponent(id)}`, 'DELETE', { id });
      closeDeleteModal();
      showToast(`Deleted scan #${id}.`, 'success');
      if (state.activeJobId === id) {
        stopPolling();
        state.activeJobId = null;
        document.getElementById('liveScanPanel').classList.add('hidden');
      }
      await Promise.all([loadHistory(), loadResults()]);
    } catch (err) {
      closeDeleteModal();
      showToast(err.message, 'error');
    }
  }

  // --- Results View ---

  function buildResultsFilterParams(includePagination = true) {
    const search = document.getElementById('resultsSearch').value.trim();
    const company = document.getElementById('resultsCompany').value;
    const platform = document.getElementById('resultsPlatform').value;
    const status = document.getElementById('resultsStatus').value;

    const params = new URLSearchParams();
    if (includePagination) {
      params.set('page', String(state.results.page));
      params.set('per_page', String(state.results.perPage));
      params.set('sort_by', state.results.sortBy);
      params.set('sort_dir', state.results.sortDir);
    }
    if (state.selectedScanIdForResults) params.set('scan_id', String(state.selectedScanIdForResults));
    if (search) params.set('search', search);
    if (company) params.set('company', company);
    if (platform) params.set('platform', platform);
    if (status) params.set('status', status);
    return params;
  }

  async function loadResults() {
    const params = buildResultsFilterParams(true);

    const filterBadge = document.getElementById('resultsFilterBadge');
    if (state.selectedScanIdForResults) {
      filterBadge.textContent = `Filtered to Scan #${state.selectedScanIdForResults}`;
      filterBadge.classList.remove('hidden');
    } else {
      filterBadge.classList.add('hidden');
    }

    try {
      const data = await apiGet(`results.php?${params.toString()}`);
      const tbody = document.getElementById('resultsTableBody');
      const emptyEl = document.getElementById('resultsEmpty');
      const pg = data.pagination;

      const companySelect = document.getElementById('resultsCompany');
      const currentCompany = companySelect.value;
      companySelect.innerHTML = '<option value="">All Companies</option>' +
        (data.companies || []).map((c) => `<option value="${escapeHtml(c)}">${escapeHtml(c)}</option>`).join('');
      companySelect.value = currentCompany;

      state.results.page = pg.page;
      document.getElementById('resultsTotalLabel').textContent = `${pg.total} total result${pg.total === 1 ? '' : 's'}`;
      document.getElementById('resultsPageInfo').textContent = `Page ${pg.page} of ${pg.total_pages} (${pg.total} records)`;
      document.getElementById('resultsPrevBtn').disabled = pg.page <= 1;
      document.getElementById('resultsNextBtn').disabled = pg.page >= pg.total_pages;

      if (!data.results || data.results.length === 0) {
        tbody.innerHTML = '';
        emptyEl.classList.remove('hidden');
        return;
      }

      emptyEl.classList.add('hidden');
      const scanIdsRendered = new Set();
      tbody.innerHTML = data.results.map((r) => {
        const noteStr = r.notes || '—';
        const showMore = noteStr.length > 55;
        const openBtn = isSafeHttpUrl(r.profile_url)
          ? `<a class="btn btn-ghost btn-xs" href="${escapeHtml(r.profile_url)}" target="_blank" rel="noopener noreferrer">Open Profile</a>`
          : '<span class="text-muted">—</span>';
        const scanId = Number(r.scan_id);
        const scanActions = scanIdsRendered.has(scanId)
          ? ''
          : `<div class="scan-row-actions">
              <span>Scan #${scanId} ${statusBadge(r.scan_status)}</span>
              <div class="scan-action-buttons">${scanActionButtons(r.scan_status, scanId, r.company_name)}</div>
            </div>`;
        scanIdsRendered.add(scanId);

        return `
          <tr>
            <td><strong>${escapeHtml(r.company_name)}</strong></td>
            <td>${formatPlatformLabel(r.platform)}</td>
            <td>${statusBadge(r.status)}</td>
            <td class="url-cell">${renderExternalLink(r.profile_url)}</td>
            <td>${escapeHtml(r.found_at || '—')}</td>
            <td class="notes-cell">
              <span class="note-preview" title="${escapeHtml(noteStr)}">${escapeHtml(noteStr)}</span>
              ${showMore ? `<button class="btn btn-ghost btn-xs" data-note="${escapeHtml(noteStr)}" type="button">View</button>` : ''}
            </td>
            <td>
              <div class="scan-row-actions">
                ${openBtn}
                ${scanActions}
              </div>
            </td>
          </tr>
        `;
      }).join('');
    } catch (err) {
      showToast(err.message, 'error');
    }
  }

  // --- Reports View ---

  async function loadReports() {
    try {
      const data = await apiGet('export_csv.php?action=summary');

      // Company Summary
      const compBody = document.getElementById('companySummaryBody');
      const compEmpty = document.getElementById('companySummaryEmpty');
      if (!data.company_summary || data.company_summary.length === 0) {
        compBody.innerHTML = '';
        compEmpty.classList.remove('hidden');
      } else {
        compEmpty.classList.add('hidden');
        compBody.innerHTML = data.company_summary.map((c) => `
          <tr>
            <td><strong>${escapeHtml(c.company_name)}</strong></td>
            <td class="num-col">${Number(c.found_count)}</td>
            <td class="num-col">${Number(c.not_found_count)}</td>
            <td class="num-col">${Number(c.unverified_count)}</td>
            <td class="num-col">${Number(c.unavailable_count)}</td>
            <td>${statusBadge(c.scan_status)}</td>
          </tr>
        `).join('');
      }

      // Platform Summary
      const platBody = document.getElementById('platformSummaryBody');
      const platEmpty = document.getElementById('platformSummaryEmpty');
      const hasAny = data.platform_summary && data.platform_summary.some((p) => p.total_checked > 0);
      if (!hasAny) {
        platBody.innerHTML = '';
        platEmpty.classList.remove('hidden');
      } else {
        platEmpty.classList.add('hidden');
        platBody.innerHTML = data.platform_summary.map((p) => `
          <tr>
            <td><strong>${formatPlatformLabel(p.platform)}</strong></td>
            <td class="num-col">${Number(p.found_count)}</td>
            <td class="num-col">${Number(p.not_found_count)}</td>
            <td class="num-col"><strong>${Number(p.discovery_rate)}%</strong></td>
          </tr>
        `).join('');
      }
    } catch (err) {
      showToast(err.message, 'error');
    }
  }

  // --- Event Listeners & Init ---

  document.addEventListener('DOMContentLoaded', () => {
    applyTheme(getCurrentTheme());
    ensureCsrfToken();
    loadSettingsIntoScanForm();
    loadDashboard();

    // Sidebar & Header Navigation
    document.querySelectorAll('.nav-item').forEach((btn) => {
      btn.addEventListener('click', () => switchView(btn.dataset.view));
    });
    document.querySelectorAll('[data-nav]').forEach((btn) => {
      btn.addEventListener('click', () => switchView(btn.dataset.nav));
    });
    document.getElementById('quickNewScanBtn').addEventListener('click', () => switchView('new-scan'));
    document.getElementById('startFirstScanBtn').addEventListener('click', () => switchView('new-scan'));
    document.getElementById('mobileMenuBtn').addEventListener('click', openMobileSidebar);
    document.getElementById('sidebarBackdrop').addEventListener('click', closeMobileSidebar);
    document.getElementById('collapseSidebarBtn').addEventListener('click', () => {
      document.getElementById('sidebar').classList.toggle('collapsed');
    });

    // Header Theme Toggle
    document.getElementById('themeToggleBtn').addEventListener('click', () => {
      applyTheme(getCurrentTheme() === 'dark' ? 'light' : 'dark');
    });

    // Dashboard Date Range Filter
    document.querySelectorAll('.seg-btn[data-range]').forEach((btn) => {
      btn.addEventListener('click', () => {
        document.querySelectorAll('.seg-btn[data-range]').forEach((b) => b.classList.remove('active'));
        btn.classList.add('active');
        state.dashboardRange = btn.dataset.range;
        loadDashboard();
      });
    });
    document.getElementById('refreshDashboardBtn').addEventListener('click', (event) => {
      refreshWithFeedback(event.currentTarget, loadDashboard);
    });

    // New Scan Form
    document.getElementById('newScanForm').addEventListener('submit', handleStartScan);
    document.getElementById('resetScanBtn').addEventListener('click', resetScanForm);
    document.getElementById('liveScanPanel').addEventListener('click', (event) => {
      const button = event.target.closest('button[data-scan-action]');
      if (!button || !state.activeJobId) return;
      runScanAction(
        Number(button.dataset.id || state.activeJobId),
        button.dataset.scanAction,
        button.dataset.name || document.getElementById('liveCompany').textContent,
        button,
      );
    });

    // Scan History Filters, Sorting & Pagination
    document.getElementById('refreshHistoryBtn').addEventListener('click', (event) => {
      refreshWithFeedback(event.currentTarget, loadHistory);
    });
    ['historySearch', 'historyStatus', 'historyDateFrom', 'historyDateTo'].forEach((id) => {
      document.getElementById(id).addEventListener('input', () => {
        state.history.page = 1;
        loadHistory();
      });
      document.getElementById(id).addEventListener('change', () => {
        state.history.page = 1;
        loadHistory();
      });
    });
    document.getElementById('historyPerPage').addEventListener('change', (e) => {
      state.history.perPage = parseInt(e.target.value, 10) || 10;
      state.history.page = 1;
      loadHistory();
    });
    document.getElementById('historyClearBtn').addEventListener('click', () => {
      document.getElementById('historySearch').value = '';
      document.getElementById('historyStatus').value = '';
      document.getElementById('historyDateFrom').value = '';
      document.getElementById('historyDateTo').value = '';
      state.history.page = 1;
      loadHistory();
    });
    document.getElementById('historyPrevBtn').addEventListener('click', () => {
      if (state.history.page > 1) {
        state.history.page--;
        loadHistory();
      }
    });
    document.getElementById('historyNextBtn').addEventListener('click', () => {
      state.history.page++;
      loadHistory();
    });
    document.querySelectorAll('th[data-history-sort]').forEach((th) => {
      th.addEventListener('click', () => {
        const col = th.dataset.historySort;
        if (state.history.sortBy === col) {
          state.history.sortDir = state.history.sortDir === 'asc' ? 'desc' : 'asc';
        } else {
          state.history.sortBy = col;
          state.history.sortDir = 'asc';
        }
        state.history.page = 1;
        loadHistory();
      });
    });

    document.getElementById('historyTableBody').addEventListener('click', (e) => {
      const btn = e.target.closest('button[data-action]');
      if (!btn) return;
      const action = btn.dataset.action;
      const id = Number(btn.dataset.id);
      if (action === 'view-results') {
        state.selectedScanIdForResults = id;
        state.results.page = 1;
        switchView('results');
      } else if (action.startsWith('scan-')) {
        runScanAction(id, action.slice(5), btn.dataset.name || '', btn);
      }
    });

    document.getElementById('confirmCancelBtn').addEventListener('click', closeDeleteModal);
    document.getElementById('confirmDeleteBtn').addEventListener('click', () => {
      if (state.pendingStopId) {
        confirmStopScan();
      } else {
        confirmDeleteScan();
      }
    });

    // Results Filters, Sorting, Pagination & Note Modal
    document.getElementById('refreshResultsBtn').addEventListener('click', (event) => {
      refreshWithFeedback(event.currentTarget, loadResults);
    });
    ['resultsSearch', 'resultsCompany', 'resultsPlatform', 'resultsStatus'].forEach((id) => {
      document.getElementById(id).addEventListener('input', () => {
        state.results.page = 1;
        loadResults();
      });
      document.getElementById(id).addEventListener('change', () => {
        state.results.page = 1;
        loadResults();
      });
    });
    document.getElementById('resultsPerPage').addEventListener('change', (e) => {
      state.results.perPage = parseInt(e.target.value, 10) || 25;
      state.results.page = 1;
      loadResults();
    });
    document.getElementById('resultsClearBtn').addEventListener('click', () => {
      state.selectedScanIdForResults = null;
      document.getElementById('resultsSearch').value = '';
      document.getElementById('resultsCompany').value = '';
      document.getElementById('resultsPlatform').value = '';
      document.getElementById('resultsStatus').value = '';
      state.results.page = 1;
      loadResults();
    });
    document.getElementById('resultsPrevBtn').addEventListener('click', () => {
      if (state.results.page > 1) {
        state.results.page--;
        loadResults();
      }
    });
    document.getElementById('resultsNextBtn').addEventListener('click', () => {
      state.results.page++;
      loadResults();
    });
    document.querySelectorAll('th[data-results-sort]').forEach((th) => {
      th.addEventListener('click', () => {
        const col = th.dataset.resultsSort;
        if (state.results.sortBy === col) {
          state.results.sortDir = state.results.sortDir === 'asc' ? 'desc' : 'asc';
        } else {
          state.results.sortBy = col;
          state.results.sortDir = 'asc';
        }
        state.results.page = 1;
        loadResults();
      });
    });
    document.getElementById('resultsTableBody').addEventListener('click', (e) => {
      const actionBtn = e.target.closest('button[data-action^="scan-"]');
      if (actionBtn) {
        runScanAction(
          Number(actionBtn.dataset.id),
          actionBtn.dataset.action.slice(5),
          actionBtn.dataset.name || '',
          actionBtn,
        );
        return;
      }
      const btn = e.target.closest('button[data-note]');
      if (!btn) return;
      document.getElementById('noteModalText').textContent = btn.dataset.note || '';
      document.getElementById('noteModal').classList.remove('hidden');
    });
    document.getElementById('noteCloseBtn').addEventListener('click', () => {
      document.getElementById('noteModal').classList.add('hidden');
    });
    document.getElementById('exportFilteredCsvBtn').addEventListener('click', () => {
      const params = buildResultsFilterParams(false);
      params.set('type', 'csv');
      window.location.href = `${API_BASE}/export_csv.php?${params.toString()}`;
    });

    // Reports CSV Export
    document.getElementById('downloadCsvBtn').addEventListener('click', () => {
      window.location.href = `${API_BASE}/export_csv.php?type=csv`;
    });
  });
})();
