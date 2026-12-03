/* East Delta University Recommendation Letter Portal — PHP/MySQL frontend. */
(function () {
  'use strict';

  const $ = (selector, root = document) => root.querySelector(selector);
  const $$ = (selector, root = document) => Array.from(root.querySelectorAll(selector));
  let csrfToken = '';
  let currentSession = null;
  let allAdminUsers = [];
  let activeUserFilter = 'all';
  let userModal = null;
  let developerModal = null;
  let allDevelopers = [];

  // Theme preference: keep a separate choice per signed-in account on this browser.
  const THEME_GUEST_KEY = 'edul_theme_guest';
  const THEME_LAST_KEY = 'edul_theme_last';
  let activeThemeStorageKey = THEME_GUEST_KEY;

  function normalizeTheme(theme) {
    return theme === 'dark' ? 'dark' : 'light';
  }

  function renderThemeButtons(theme) {
    $$('[data-theme-toggle]').forEach(button => {
      const dark = theme === 'dark';
      button.innerHTML = dark
        ? '<i class="bi bi-sun-fill" aria-hidden="true"></i><span>Light theme</span>'
        : '<i class="bi bi-moon-stars-fill" aria-hidden="true"></i><span>Dark theme</span>';
      button.setAttribute('aria-label', dark ? 'Switch to light theme' : 'Switch to dark theme');
      button.setAttribute('title', dark ? 'Switch to light theme' : 'Switch to dark theme');
      button.setAttribute('aria-pressed', dark ? 'true' : 'false');
    });
  }

  function applyTheme(theme, persist = true) {
    const normalized = normalizeTheme(theme);
    document.documentElement.setAttribute('data-theme', normalized);
    document.documentElement.setAttribute('data-bs-theme', normalized);
    document.documentElement.style.colorScheme = normalized;
    renderThemeButtons(normalized);

    if (persist) {
      try {
        localStorage.setItem(activeThemeStorageKey, normalized);
        localStorage.setItem(THEME_LAST_KEY, normalized);
      } catch (error) {
        console.warn('Theme preference could not be saved in this browser.', error);
      }
    }
  }

  function setThemeForUser(user) {
    if (!user || !user.email) return;
    const email = String(user.email).trim().toLowerCase();
    activeThemeStorageKey = `edul_theme_user_${encodeURIComponent(email)}`;
    let savedTheme = null;
    try {
      savedTheme = localStorage.getItem(activeThemeStorageKey);
      if (!savedTheme) {
        savedTheme = localStorage.getItem(THEME_GUEST_KEY) || 'light';
        localStorage.setItem(activeThemeStorageKey, normalizeTheme(savedTheme));
      }
      localStorage.setItem(THEME_LAST_KEY, normalizeTheme(savedTheme));
    } catch (error) {
      savedTheme = 'light';
    }
    applyTheme(savedTheme, false);
  }

  function injectThemeToggle() {
    const nav = $('.site-navbar');
    if (!nav || $('[data-theme-toggle]', nav)) return;

    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'btn btn-sm theme-toggle';
    button.setAttribute('data-theme-toggle', '');
    button.innerHTML = '<i class="bi bi-moon-stars-fill" aria-hidden="true"></i><span>Dark theme</span>';

    const navList = $('#mainNav .navbar-nav', nav);
    if (navList) {
      const item = document.createElement('li');
      item.className = 'nav-item ms-lg-2';
      item.appendChild(button);
      navList.appendChild(item);
    } else {
      const actionGroup = $('.container-fluid > .d-flex, .container > .d-flex', nav);
      if (actionGroup) {
        actionGroup.prepend(button);
      } else {
        const container = $('.container, .container-fluid', nav) || nav;
        container.appendChild(button);
      }
    }

    button.addEventListener('click', () => {
      const current = document.documentElement.getAttribute('data-theme') || 'light';
      applyTheme(current === 'dark' ? 'light' : 'dark', true);
    });

    let initialTheme = 'light';
    try {
      initialTheme = localStorage.getItem(THEME_LAST_KEY) || localStorage.getItem(THEME_GUEST_KEY) || 'light';
    } catch (error) {}
    renderThemeButtons(normalizeTheme(initialTheme));
  }

  async function ensureCsrf() {
    if (csrfToken) return csrfToken;
    const response = await fetch('api/index.php?action=csrf', { credentials: 'same-origin', cache: 'no-store' });
    const payload = await response.json();
    if (!response.ok || !payload.ok) throw new Error(payload.message || 'Could not start a secure session.');
    csrfToken = payload.token;
    return csrfToken;
  }

  async function api(action, options = {}) {
    const method = options.method || 'GET';
    const headers = { 'Accept': 'application/json' };
    const fetchOptions = { method, headers, credentials: 'same-origin', cache: 'no-store' };
    if (method !== 'GET') {
      headers['X-CSRF-Token'] = await ensureCsrf();
      if (options.formData) {
        fetchOptions.body = options.formData;
      } else {
        headers['Content-Type'] = 'application/json';
        fetchOptions.body = JSON.stringify(options.data || {});
      }
    }
    const url = `api/index.php?action=${encodeURIComponent(action)}${options.query ? `&${options.query}` : ''}`;
    const response = await fetch(url, fetchOptions);
    const payload = await response.json().catch(() => ({}));
    if (!response.ok || payload.ok === false) {
      if (response.status === 419) csrfToken = '';
      throw new Error(payload.message || `Request failed (${response.status}).`);
    }
    if (payload.token) csrfToken = payload.token;
    return payload;
  }

  function escapeHtml(value) {
    return String(value ?? '').replace(/[&<>"']/g, char => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[char]));
  }

  function initials(name) {
    return String(name || 'User').trim().split(/\s+/).slice(0, 2).map(part => part[0] || '').join('').toUpperCase();
  }

  function formatDate(value) {
    if (!value) return 'Not set';
    const date = new Date(/^\d{4}-\d{2}-\d{2}$/.test(value) ? `${value}T00:00:00` : value);
    if (Number.isNaN(date.getTime())) return value;
    return date.toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' });
  }

  function statusBadge(status) {
    const className = status === 'Approved' ? 'status-approved' : status === 'Rejected' ? 'status-rejected' : status === 'Letter drafted' ? 'status-drafted' : 'status-pending';
    return `<span class="status-badge ${className}">${escapeHtml(status)}</span>`;
  }

  function showAlert(element, message, type = 'danger') {
    if (!element) return;
    const keepNoPrint = element.classList.contains('no-print');
    element.className = `alert alert-${type}${keepNoPrint ? ' no-print' : ''}`;
    element.textContent = message;
    element.classList.remove('d-none');
  }

  function hideAlert(element) { if (element) element.classList.add('d-none'); }

  function routeForRole(role) {
    return role === 'faculty' ? 'faculty-dashboard.html' : role === 'admin' ? 'admin-dashboard.html' : 'student-dashboard.html';
  }

  function renderUserHeader(user) {
    if (!user) return;
    $$('[data-user-name]').forEach(el => el.textContent = user.name);
    $$('[data-user-first-name]').forEach(el => el.textContent = (user.name || 'Student').split(' ')[0]);
    $$('[data-user-initials]').forEach(el => el.textContent = initials(user.name));
  }

  function setupCommon() {
    injectThemeToggle();
    applyTheme(document.documentElement.getAttribute('data-theme') || 'light', false);
    $$('[data-logout]').forEach(button => button.addEventListener('click', async () => {
      button.disabled = true;
      try { await api('logout', { method: 'POST' }); } catch (error) { console.error(error); }
      window.location.href = 'login.html';
    }));
    $$('[data-current-year]').forEach(el => el.textContent = new Date().getFullYear());
    $$('[data-toggle-password]').forEach(button => button.addEventListener('click', () => {
      const input = document.getElementById(button.dataset.togglePassword);
      if (!input) return;
      input.type = input.type === 'password' ? 'text' : 'password';
      const icon = $('i', button);
      if (icon) icon.className = input.type === 'password' ? 'bi bi-eye' : 'bi bi-eye-slash';
    }));
  }

  function setupLogin() {
    const form = $('#loginForm');
    if (!form) return;
    form.addEventListener('submit', async event => {
      event.preventDefault();
      const alert = $('#loginAlert');
      hideAlert(alert);
      if (!form.checkValidity()) { form.classList.add('was-validated'); showAlert(alert, 'Enter your email, password and account role.'); return; }
      const submit = $('button[type="submit"]', form);
      submit.disabled = true;
      try {
        const result = await api('login', { method: 'POST', data: {
          role: $('#loginRole').value,
          email: $('#loginEmail').value.trim().toLowerCase(),
          password: $('#loginPassword').value
        }});
        currentSession = result.user;
        setThemeForUser(currentSession);
        window.location.href = routeForRole(result.user.role);
      } catch (error) {
        showAlert(alert, error.message);
        submit.disabled = false;
      }
    });
  }

  function setupRegister() {
    const form = $('#registerForm');
    if (!form) return;
    form.addEventListener('submit', async event => {
      event.preventDefault();
      const alert = $('#registerAlert');
      hideAlert(alert);
      if (!form.checkValidity()) { form.classList.add('was-validated'); showAlert(alert, 'Please complete all required fields correctly.'); return; }
      const password = $('#regPassword').value;
      if (password !== $('#regConfirmPassword').value) { showAlert(alert, 'The passwords do not match.'); return; }
      if (password.length < 8) { showAlert(alert, 'Password must contain at least 8 characters.'); return; }
      const submit = $('button[type="submit"]', form); submit.disabled = true;
      try {
        const result = await api('register', { method: 'POST', data: {
          name: $('#regName').value.trim(), studentId: $('#regStudentId').value.trim(),
          department: $('#regDepartment').value, email: $('#regEmail').value.trim().toLowerCase(), password
        }});
        window.location.href = routeForRole(result.user.role);
      } catch (error) { showAlert(alert, error.message); submit.disabled = false; }
    });
  }

  function setupFacultyRegister() {
    const form = $('#facultyRegisterForm');
    if (!form) return;
    form.addEventListener('submit', async event => {
      event.preventDefault();
      const alert = $('#facultyRegisterAlert');
      hideAlert(alert);
      if (!form.checkValidity()) { form.classList.add('was-validated'); showAlert(alert, 'Please complete all required fields correctly.'); return; }
      const password = $('#facultyRegPassword').value;
      if (password !== $('#facultyRegConfirmPassword').value) { showAlert(alert, 'The passwords do not match.'); return; }
      if (password.length < 8) { showAlert(alert, 'Password must contain at least 8 characters.'); return; }
      const submit = $('#facultyRegisterBtn'); submit.disabled = true;
      try {
        const result = await api('faculty-register', { method: 'POST', data: {
          name: $('#facultyRegName').value.trim(),
          department: $('#facultyRegDepartment').value.trim(),
          designation: $('#facultyRegDesignation').value.trim(),
          email: $('#facultyRegEmail').value.trim().toLowerCase(),
          password
        }});
        showAlert(alert, result.message || 'Your application has been submitted for administrator review.', 'success');
        form.reset();
        submit.textContent = 'Application submitted';
      } catch (error) { showAlert(alert, error.message); submit.disabled = false; }
    });
  }

  function safePhotoPosition(value) {
    const position = String(value || '50% 35%').trim();
    return /^(?:(?:left|center|right|\d{1,3}%)\s+)?(?:top|center|bottom|\d{1,3}%)$|^(?:left|center|right|\d{1,3}%)$/i.test(position) ? position : '50% 35%';
  }

  async function setupHome() {
    const container = $('#developerCards');
    if (!container) return;
    try {
      const result = await api('developers');
      if (!result.developers.length) {
        container.innerHTML = '<div class="col-12"><p class="text-center text-muted mb-0">Developer profiles will appear here.</p></div>';
        return;
      }
      container.innerHTML = result.developers.map(developer => {
        const roles = String(developer.projectRole || '').split('•').map(role => role.trim()).filter(Boolean);
        return `<div class="col-md-6 col-xl-4"><article class="developer-card h-100">
          <div class="developer-photo-frame"><img class="developer-photo" src="${escapeHtml(developer.photoUrl)}" alt="${escapeHtml(developer.name)}" loading="lazy" data-photo-position="${escapeHtml(developer.photoPosition)}"></div>
          <div class="developer-card-body"><h3>${escapeHtml(developer.name)}</h3>
            ${developer.studentId ? `<p class="developer-student-id">Student ID: ${escapeHtml(developer.studentId)}</p>` : ''}
            <div class="developer-role-list">${roles.map(role => `<span>${escapeHtml(role)}</span>`).join('')}</div>
          </div>
        </article></div>`;
      }).join('');
      $$('.developer-photo').forEach(image => { image.style.objectPosition = safePhotoPosition(image.dataset.photoPosition); });
    } catch (error) {
      container.innerHTML = `<div class="col-12"><p class="text-center text-muted mb-0">Developer profiles could not be loaded: ${escapeHtml(error.message)}</p></div>`;
    }
  }

  async function loadStudentCv() {
    const result = await api('student-cv');
    const summary = $('#studentCvSummary');
    const badge = $('#cvVersionBadge');
    const button = $('#cvUploadBtn');
    if (!summary) return result.cv;
    if (result.cv) {
      summary.innerHTML = `<i class="bi bi-file-earmark-check"></i><span><strong>${escapeHtml(result.cv.name)}</strong><small>Version ${result.cv.version} · Uploaded ${escapeHtml(formatDate(result.cv.uploadedAt))}</small><a href="${escapeHtml(result.cv.downloadUrl)}" class="cv-download-link">Download current CV <i class="bi bi-download ms-1"></i></a></span>`;
      badge.textContent = `Current CV · v${result.cv.version}`;
      badge.className = 'status-badge status-approved';
      if (button) button.innerHTML = '<i class="bi bi-arrow-repeat me-1"></i>Replace CV';
    } else {
      summary.innerHTML = '<i class="bi bi-file-earmark-pdf"></i><span><strong>No CV uploaded yet</strong><small>Upload a PDF, DOC or DOCX file to use it for future requests.</small></span>';
      badge.textContent = 'No CV uploaded';
      badge.className = 'status-badge status-pending';
      if (button) button.innerHTML = '<i class="bi bi-cloud-arrow-up me-1"></i>Upload CV';
    }
    return result.cv;
  }

  function setupStudentCvManager() {
    const form = $('#cvUploadForm');
    if (!form) return;
    const fileInput = $('#cvFile');
    loadStudentCv().catch(error => showAlert($('#cvAlert'), error.message));
    fileInput.addEventListener('change', () => {
      if (fileInput.files[0]) {
        const help = fileInput.parentElement.querySelector('.form-text');
        if (help) help.textContent = `Selected: ${fileInput.files[0].name}`;
      }
    });
    form.addEventListener('submit', async event => {
      event.preventDefault();
      const alert = $('#cvAlert'); hideAlert(alert);
      const file = fileInput.files[0];
      if (!file) { showAlert(alert, 'Choose a CV file first.'); return; }
      if (file.size > 5 * 1024 * 1024) { showAlert(alert, 'The CV must be 5 MB or smaller.'); return; }
      const submit = $('#cvUploadBtn'); submit.disabled = true;
      const data = new FormData(); data.append('cv', file);
      try {
        const result = await api('student-cv-upload', { method: 'POST', formData: data });
        showAlert(alert, result.message, 'success');
        form.reset();
        const help = fileInput.parentElement.querySelector('.form-text');
        if (help) help.textContent = 'PDF, DOC or DOCX · Maximum 5 MB. Replacing your CV will not change the copy attached to earlier requests.';
        await loadStudentCv();
      } catch (error) { showAlert(alert, error.message); }
      submit.disabled = false;
    });
  }

  async function setupStudentDashboard(session) {
    renderUserHeader(session);
    setupStudentCvManager();
    const tbody = $('#studentRequestsTable');
    try {
      const result = await api('requests');
      const requests = result.requests;
      $('#studentTotal').textContent = requests.length;
      $('#studentPending').textContent = requests.filter(r => r.status === 'Pending').length;
      $('#studentApproved').textContent = requests.filter(r => r.status === 'Approved').length;
      $('#studentCompleted').textContent = requests.filter(r => r.status === 'Letter drafted').length;
      if (!requests.length) { tbody.innerHTML = '<tr><td colspan="6" class="text-center text-muted py-4">No requests yet. Create your first recommendation request.</td></tr>'; return; }
      tbody.innerHTML = requests.map(request => `<tr><td><span class="table-primary-text">${escapeHtml(request.purpose)}</span><span class="table-subtext">${escapeHtml(request.destination)}</span></td><td>${escapeHtml(request.facultyName)}</td><td>${formatDate(request.deadline)}</td><td>${request.hasCv ? `<a class="table-action" href="api/index.php?action=download-request-cv&id=${encodeURIComponent(request.id)}">Download v${Number(request.cvVersion) || 1}</a>` : '<span class="small text-muted">Not attached</span>'}</td><td>${statusBadge(request.status)}</td><td>${request.status === 'Letter drafted' ? `<a class="table-action" href="letter-preview.html?id=${encodeURIComponent(request.id)}">View letter</a>` : '<span class="small text-muted">Not ready</span>'}</td></tr>`).join('');
    } catch (error) { tbody.innerHTML = `<tr><td colspan="6" class="text-danger py-4">${escapeHtml(error.message)}</td></tr>`; }
  }

  async function setupRequestForm(session) {
    renderUserHeader(session);
    $('#reqStudentName').value = session.name || '';
    $('#reqStudentId').value = session.studentId || '';
    $('#reqEmail').value = session.email || '';
    $('#reqDepartment').value = session.department || '';
    const deadline = $('#reqDeadline');
    if (deadline) deadline.min = new Date().toISOString().slice(0, 10);
    const facultySelect = $('#reqFaculty');
    const cvNotice = $('#requestCvNotice');
    if (cvNotice) {
      api('student-cv').then(result => {
        cvNotice.innerHTML = result.cv
          ? `<i class="bi bi-file-earmark-check"></i><span><strong>${escapeHtml(result.cv.name)}</strong> (version ${result.cv.version}) will be attached automatically to this request.</span>`
          : '<i class="bi bi-info-circle"></i><span>No saved CV yet. You can still submit this request, or upload a CV from your Student Dashboard first.</span>';
      }).catch(error => { cvNotice.innerHTML = `<i class="bi bi-exclamation-circle"></i><span>${escapeHtml(error.message)}</span>`; });
    }
    try {
      const result = await api('faculty');
      facultySelect.innerHTML = '<option value="">Choose a faculty member</option>' + result.faculty.map(f => `<option value="${f.id}">${escapeHtml(f.name)} — ${escapeHtml(f.department)}${f.designation ? ` (${escapeHtml(f.designation)})` : ''}</option>`).join('');
      if (!result.faculty.length) facultySelect.innerHTML = '<option value="">No active faculty accounts available</option>';
    } catch (error) { facultySelect.innerHTML = '<option value="">Could not load faculty directory</option>'; showAlert($('#requestAlert'), error.message); }

    const fileInput = $('#reqDocument');
    if (fileInput) fileInput.addEventListener('change', () => {
      const help = fileInput.nextElementSibling;
      if (help && fileInput.files[0]) help.textContent = `Selected: ${fileInput.files[0].name}`;
    });
    const form = $('#requestForm');
    form.addEventListener('submit', async event => {
      event.preventDefault();
      const alert = $('#requestAlert'); hideAlert(alert);
      if (!form.checkValidity()) { form.classList.add('was-validated'); showAlert(alert, 'Please complete all required fields.'); return; }
      const submit = $('button[type="submit"]', form); submit.disabled = true;
      const data = new FormData();
      data.append('facultyId', facultySelect.value);
      data.append('purpose', $('#reqPurpose').value);
      data.append('destination', $('#reqDestination').value.trim());
      data.append('programme', $('#reqProgramme').value.trim());
      data.append('deadline', $('#reqDeadline').value);
      data.append('notes', $('#reqNotes').value.trim());
      if (fileInput.files[0]) data.append('document', fileInput.files[0]);
      try {
        await api('request-create', { method: 'POST', formData: data });
        showAlert(alert, 'Your request has been submitted successfully. Returning to your dashboard…', 'success');
        setTimeout(() => { window.location.href = 'student-dashboard.html'; }, 800);
      } catch (error) { showAlert(alert, error.message); submit.disabled = false; }
    });
  }

  async function setupFacultyDashboard(session) {
    renderUserHeader(session);
    const filter = $('#facultyStatusFilter');
    const tbody = $('#facultyRequestsTable');
    let mine = [];
    function render() {
      const selected = filter.value;
      const filtered = mine.filter(request => selected === 'all' || request.status === selected);
      if (!filtered.length) { tbody.innerHTML = '<tr><td colspan="6" class="text-center text-muted py-4">No requests match this filter.</td></tr>'; return; }
      tbody.innerHTML = filtered.map(request => `<tr><td><span class="table-primary-text">${escapeHtml(request.studentName)}</span><span class="table-subtext">${escapeHtml(request.studentId)} · ${escapeHtml(request.department)}${request.hasCv ? ' · CV attached' : ''}</span></td><td>${escapeHtml(request.purpose)}</td><td>${escapeHtml(request.destination)}</td><td>${formatDate(request.deadline)}</td><td>${statusBadge(request.status)}</td><td><div class="d-flex gap-1"><a class="table-action" href="letter-preview.html?id=${encodeURIComponent(request.id)}">Open</a>${request.status === 'Pending' ? `<button class="table-action success" data-request-action="approve" data-request-id="${escapeHtml(request.id)}">Approve</button><button class="table-action danger" data-request-action="reject" data-request-id="${escapeHtml(request.id)}">Reject</button>` : ''}</div></td></tr>`).join('');
    }
    try {
      const result = await api('requests'); mine = result.requests;
      $('#facultyTotal').textContent = mine.length;
      $('#facultyPending').textContent = mine.filter(r => r.status === 'Pending').length;
      $('#facultyApproved').textContent = mine.filter(r => r.status === 'Approved').length;
      $('#facultyDrafted').textContent = mine.filter(r => r.status === 'Letter drafted').length;
      render();
    } catch (error) { tbody.innerHTML = `<tr><td colspan="6" class="text-danger py-4">${escapeHtml(error.message)}</td></tr>`; }
    filter.addEventListener('change', render);
    tbody.addEventListener('click', async event => {
      const button = event.target.closest('[data-request-action]');
      if (!button) return;
      const action = button.dataset.requestAction;
      const status = action === 'approve' ? 'Approved' : 'Rejected';
      const message = action === 'approve' ? 'Approve this recommendation request?' : 'Reject this recommendation request?';
      if (!window.confirm(message)) return;
      button.disabled = true;
      try { await api('request-status', { method: 'POST', data: { id: button.dataset.requestId, status } }); window.location.reload(); }
      catch (error) { window.alert(error.message); button.disabled = false; }
    });
  }

  async function setupLetterPreview(session) {
    renderUserHeader(session);
    const params = new URLSearchParams(window.location.search);
    const requestId = params.get('id');
    const alert = $('#letterAlert');
    const saveButton = $('#saveLetterBtn');
    const paper = $('#letterPaper');
    const backLink = $('#backToDashboard');
    if (backLink) backLink.href = routeForRole(session.role);
    const eyebrow = $('.page-heading-row .eyebrow');
    if (eyebrow) eyebrow.textContent = session.role === 'student' ? 'STUDENT WORKSPACE' : session.role === 'admin' ? 'ADMINISTRATION' : 'FACULTY WORKSPACE';
    try {
      const result = await api('request-detail', { query: `id=${encodeURIComponent(requestId || '')}` });
      const request = result.request;
      if (session.role === 'student' && request.status !== 'Letter drafted') {
        showAlert(alert, 'Your faculty member has not prepared the letter yet. Return to your dashboard to check the request status.');
        paper.classList.add('d-none'); saveButton.classList.add('d-none'); $('#printLetterBtn').classList.add('d-none'); return;
      }
      if (session.role !== 'faculty') saveButton.classList.add('d-none');
      if (session.role === 'student' || session.role === 'admin') $('#letterContent').readOnly = true;
      if (session.role === 'faculty' && request.status === 'Pending') {
        $('#letterContent').readOnly = true; saveButton.disabled = true;
        showAlert(alert, 'Review and approve this request from your Faculty Dashboard before preparing the recommendation letter.', 'warning');
      } else if (session.role === 'faculty' && request.status === 'Rejected') {
        $('#letterContent').readOnly = true; saveButton.classList.add('d-none');
        showAlert(alert, 'This request was rejected. A recommendation letter cannot be prepared for it.', 'warning');
      }
      if (session.role === 'student') document.body.classList.add('student-letter-view');

      const requestInfo = [
        ['Request ID', request.id, false], ['Student', request.studentName, false], ['Student ID', request.studentId, false],
        ['Department', request.department, false], ['Purpose', request.purpose, false], ['Destination', request.destination, false],
        ['Programme', request.programme || 'Not specified', false], ['Deadline', formatDate(request.deadline), false],
        ['Student CV', request.hasCv ? `<a href="api/index.php?action=download-request-cv&id=${encodeURIComponent(request.id)}">${escapeHtml(request.cvName || 'Download CV')} · v${Number(request.cvVersion) || 1}</a>` : 'No CV attached to this request', request.hasCv],
        ['Supporting file', request.hasDocument ? `<a href="api/index.php?action=download-document&id=${encodeURIComponent(request.id)}">${escapeHtml(request.documentName || 'Download document')}</a>` : 'None', request.hasDocument]
      ];
      $('#letterRequestInfo').innerHTML = requestInfo.map(([label, value, isHtml]) => `<div class="request-info-item"><small>${escapeHtml(label)}</small><strong>${isHtml ? value : escapeHtml(value)}</strong></div>`).join('');

      const content = $('#letterContent');
      content.value = request.letterContent || `It is my pleasure to recommend ${request.studentName} (Student ID: ${request.studentId}) for the ${request.programme || request.purpose} at ${request.destination}. I have had the opportunity to know the student through their academic studies at East Delta University.\n\nDuring the period of academic engagement, ${request.studentName} demonstrated commitment to learning, intellectual curiosity and the ability to approach academic challenges thoughtfully. The student has shown an interest in developing knowledge and applying it to practical situations.\n\nI believe that ${request.studentName} has the motivation and potential to benefit from this opportunity. I recommend the student for your consideration. Please feel free to contact me through my official university email if further information is required.\n\nI wish ${request.studentName} every success in future academic and professional endeavours.`;
      const meta = request.letterMeta || {};
      $('#recName').value = meta.name || request.facultyName || session.name;
      $('#recDesignation').value = meta.designation || request.facultyDesignation || 'Faculty Member';
      $('#recDepartment').value = meta.department || request.facultyDepartment || session.department || '';
      $('#recUniversity').value = meta.university || 'East Delta University, Chattogram';
      $('#recEmail').value = meta.email || request.facultyEmail || '';
      $('#letterDate').textContent = new Date().toLocaleDateString('en-GB', { day: 'numeric', month: 'long', year: 'numeric' });
      const syncSignature = () => {
        $('#letterSigner').textContent = $('#recName').value;
        $('#letterDesignation').textContent = $('#recDesignation').value;
        $('#letterDepartment').textContent = $('#recDepartment').value;
        $('#letterUniversity').textContent = $('#recUniversity').value;
        $('#letterEmail').textContent = $('#recEmail').value;
      };
      ['recName','recDesignation','recDepartment','recUniversity','recEmail'].forEach(id => document.getElementById(id).addEventListener('input', syncSignature));
      syncSignature();
      saveButton.addEventListener('click', async () => {
        const originalText = saveButton.innerHTML; saveButton.disabled = true;
        try {
          await api('letter-save', { method: 'POST', data: { id: request.id, content: content.value, meta: {
            name: $('#recName').value.trim(), designation: $('#recDesignation').value.trim(), department: $('#recDepartment').value.trim(), university: $('#recUniversity').value.trim(), email: $('#recEmail').value.trim()
          }}});
          showAlert(alert, 'Letter draft saved to the MySQL database. You can print it when ready.', 'success');
        } catch (error) { showAlert(alert, error.message); }
        saveButton.disabled = false; saveButton.innerHTML = originalText;
      });
      $('#printLetterBtn').addEventListener('click', () => window.print());
    } catch (error) {
      showAlert(alert, error.message);
      paper.classList.add('d-none');
      saveButton.classList.add('d-none');
      $('#printLetterBtn').classList.add('d-none');
    }
  }

  function renderAdminUsers() {
    const search = ($('#userSearch')?.value || '').trim().toLowerCase();
    const rows = allAdminUsers.filter(user => (activeUserFilter === 'all' || user.role === activeUserFilter) && (`${user.name} ${user.email}`.toLowerCase().includes(search)));
    const tbody = $('#adminUsersTable');
    if (!rows.length) { tbody.innerHTML = '<tr><td colspan="7" class="text-center text-muted py-4">No users match your search.</td></tr>'; return; }
    tbody.innerHTML = rows.map(user => {
      const isSelf = currentSession && Number(user.id) === Number(currentSession.id);
      const roleLabel = user.role === 'admin' ? 'Administrator' : user.role.charAt(0).toUpperCase() + user.role.slice(1);
      const statusLabel = user.status === 'pending' ? 'Pending approval' : user.status === 'rejected' ? 'Rejected' : user.status === 'active' ? 'Active' : 'Inactive';
      const statusClass = user.status === 'active' ? 'status-approved' : user.status === 'pending' ? 'status-pending' : 'status-rejected';
      const actions = user.status === 'pending' ? '<span class="small text-muted">Review in Faculty Applications</span>' : `<div class="d-flex flex-wrap gap-1"><button class="table-action" data-user-edit="${user.id}">Edit</button>${user.status !== 'rejected' ? `<button class="table-action" data-user-toggle="${user.id}">${user.status === 'active' ? 'Deactivate' : 'Activate'}</button>` : ''}<button class="table-action danger" data-user-delete="${user.id}">Delete</button></div>`;
      return `<tr><td><span class="table-primary-text">${escapeHtml(user.name)}</span>${isSelf ? '<span class="table-subtext">Your account</span>' : ''}</td><td>${escapeHtml(user.email)}</td><td>${escapeHtml(user.studentId || '—')}</td><td>${escapeHtml(user.department || '—')}</td><td>${escapeHtml(roleLabel)}</td><td><span class="status-badge ${statusClass}">${statusLabel}</span></td><td>${isSelf ? '<span class="small text-muted">Protected</span>' : actions}</td></tr>`;
    }).join('');
  }

  function refreshUserRoleFields() {
    const role = $('#userRole').value;
    const student = role === 'student';
    $('#userStudentIdWrap').classList.toggle('d-none', !student);
    $('#userStudentId').required = student;
    $('#userDesignationWrap').classList.toggle('d-none', role !== 'faculty');
  }

  function renderPendingFaculty(rows) {
    const tbody = $('#pendingFacultyTable');
    if (!rows || !rows.length) {
      tbody.innerHTML = '<tr><td colspan="6" class="text-center text-muted py-4">No pending faculty applications.</td></tr>';
    } else {
      tbody.innerHTML = rows.map(item => `<tr><td><span class="table-primary-text">${escapeHtml(item.name)}</span></td><td>${escapeHtml(item.email)}</td><td>${escapeHtml(item.department)}</td><td>${escapeHtml(item.designation || '—')}</td><td>${formatDate(item.created_at)}</td><td><div class="d-flex gap-1"><button class="table-action success" data-faculty-decision="approve" data-faculty-id="${item.id}">Approve</button><button class="table-action danger" data-faculty-decision="reject" data-faculty-id="${item.id}">Reject</button></div></td></tr>`).join('');
    }
    const count = $('#pendingFacultyCount');
    if (count) count.textContent = `${(rows || []).length} pending`;
  }

  function renderAdminDevelopers() {
    const tbody = $('#adminDevelopersTable');
    if (!tbody) return;
    if (!allDevelopers.length) {
      tbody.innerHTML = '<tr><td colspan="7" class="text-center text-muted py-4">No developer profiles yet.</td></tr>';
      return;
    }
    tbody.innerHTML = allDevelopers.map(developer => `<tr>
      <td><img class="developer-admin-thumb" src="${escapeHtml(developer.photoUrl)}" alt="${escapeHtml(developer.name)}"></td>
      <td><span class="table-primary-text">${escapeHtml(developer.name)}</span></td>
      <td>${escapeHtml(developer.studentId || '—')}</td>
      <td class="developer-role-cell">${escapeHtml(developer.projectRole)}</td>
      <td>${developer.displayOrder}</td>
      <td><span class="status-badge ${developer.isActive ? 'status-approved' : 'status-rejected'}">${developer.isActive ? 'Visible' : 'Hidden'}</span></td>
      <td><div class="d-flex gap-1"><button class="table-action" data-developer-edit="${developer.id}">Edit</button><button class="table-action danger" data-developer-delete="${developer.id}">Delete</button></div></td>
    </tr>`).join('');
  }

  async function loadAdminDashboard() {
    const result = await api('admin-overview');
    $('#adminUsers').textContent = result.counts.users;
    $('#adminStudents').textContent = result.counts.students;
    $('#adminPending').textContent = result.counts.pending;
    $('#adminDrafted').textContent = result.counts.drafted;
    const tbody = $('#adminRequestsTable');
    tbody.innerHTML = result.requests.length ? result.requests.map(request => `<tr><td><span class="table-primary-text">${escapeHtml(request.studentName)}</span><span class="table-subtext">${escapeHtml(request.studentId)}</span></td><td>${escapeHtml(request.facultyName)}</td><td>${escapeHtml(request.purpose)}</td><td>${formatDate(request.submittedAt)}</td><td>${statusBadge(request.status)}</td><td><a class="table-action" href="letter-preview.html?id=${encodeURIComponent(request.id)}">View</a></td></tr>`).join('') : '<tr><td colspan="6" class="text-center text-muted py-4">No requests yet.</td></tr>';
    $('#adminUsersList').innerHTML = result.users.map(user => `<div class="directory-item"><span class="directory-avatar">${initials(user.name)}</span><div><strong>${escapeHtml(user.name)}</strong><small>${escapeHtml(user.email)}</small></div><span class="directory-role">${escapeHtml(user.role)}</span></div>`).join('');
    allAdminUsers = result.users;
    allDevelopers = result.developers || [];
    renderAdminUsers();
    renderPendingFaculty(result.pendingFaculty || []);
    renderAdminDevelopers();
  }

  function setupAdminDashboard(session) {
    renderUserHeader(session);
    userModal = new bootstrap.Modal($('#userFormModal'));
    developerModal = new bootstrap.Modal($('#developerFormModal'));
    loadAdminDashboard().catch(error => showAlert($('#adminDashboardAlert'), error.message));
    $('#pendingFacultyTable').addEventListener('click', async event => {
      const button = event.target.closest('[data-faculty-decision]');
      if (!button) return;
      const decision = button.dataset.facultyDecision;
      if (!window.confirm(`${decision === 'approve' ? 'Approve' : 'Reject'} this faculty application?`)) return;
      button.disabled = true;
      try {
        const result = await api('admin-faculty-review', { method: 'POST', data: { id: Number(button.dataset.facultyId), decision } });
        showAlert($('#adminDashboardAlert'), result.message, 'success');
        await loadAdminDashboard();
      } catch (error) { window.alert(error.message); button.disabled = false; }
    });
    $('#userSearch').addEventListener('input', renderAdminUsers);
    $$('[data-user-filter]').forEach(button => button.addEventListener('click', () => {
      activeUserFilter = button.dataset.userFilter;
      $$('[data-user-filter]').forEach(item => item.classList.toggle('active', item === button));
      renderAdminUsers();
    }));
    $('#userRole').addEventListener('change', refreshUserRoleFields);
    $('#addUserBtn').addEventListener('click', () => {
      $('#userForm').reset(); $('#userId').value = ''; $('#userModalTitle').textContent = 'Add new user';
      $('#userPassword').required = true; $('#passwordRequiredLabel').textContent = '*';
      $('#passwordHelp').textContent = 'At least 8 characters. Share it securely with the new user.';
      $('#userFormAlert').classList.add('d-none'); refreshUserRoleFields(); userModal.show();
    });
    $('#adminUsersTable').addEventListener('click', async event => {
      const edit = event.target.closest('[data-user-edit]');
      const toggle = event.target.closest('[data-user-toggle]');
      const del = event.target.closest('[data-user-delete]');
      if (edit) {
        const user = allAdminUsers.find(item => Number(item.id) === Number(edit.dataset.userEdit));
        if (!user) return;
        $('#userForm').reset(); $('#userId').value = user.id; $('#userModalTitle').textContent = 'Edit user';
        $('#userName').value = user.name; $('#userEmail').value = user.email; $('#userRole').value = user.role;
        $('#userStudentId').value = user.studentId || ''; $('#userDepartment').value = user.department || ''; $('#userDesignation').value = user.designation || '';
        $('#userPassword').value = ''; $('#userPassword').required = false; $('#passwordRequiredLabel').textContent = '(optional)';
        $('#passwordHelp').textContent = 'Leave blank to keep the current password. Enter at least 8 characters to change it.';
        $('#userFormAlert').classList.add('d-none'); refreshUserRoleFields(); userModal.show();
      } else if (toggle) {
        const user = allAdminUsers.find(item => Number(item.id) === Number(toggle.dataset.userToggle));
        if (!user || !window.confirm(`${user.status === 'active' ? 'Deactivate' : 'Activate'} ${user.name}'s account?`)) return;
        toggle.disabled = true;
        try { await api('admin-user-toggle', { method: 'POST', data: { id: user.id } }); await loadAdminDashboard(); }
        catch (error) { window.alert(error.message); toggle.disabled = false; }
      } else if (del) {
        const user = allAdminUsers.find(item => Number(item.id) === Number(del.dataset.userDelete));
        if (!user || !window.confirm(`Permanently delete ${user.name}'s account? This cannot be undone.`)) return;
        del.disabled = true;
        try { await api('admin-user-delete', { method: 'POST', data: { id: user.id } }); await loadAdminDashboard(); }
        catch (error) { window.alert(error.message); del.disabled = false; }
      }
    });
    $('#userForm').addEventListener('submit', async event => {
      event.preventDefault();
      const form = event.currentTarget; const alert = $('#userFormAlert'); hideAlert(alert);
      if (!form.checkValidity()) { form.classList.add('was-validated'); showAlert(alert, 'Complete all required fields.'); return; }
      const id = $('#userId').value;
      const data = {
        id: id ? Number(id) : undefined,
        name: $('#userName').value.trim(), email: $('#userEmail').value.trim().toLowerCase(),
        role: $('#userRole').value, studentId: $('#userStudentId').value.trim(),
        department: $('#userDepartment').value.trim(), designation: $('#userDesignation').value.trim(),
        password: $('#userPassword').value
      };
      const submit = $('#saveUserBtn'); submit.disabled = true;
      try {
        await api(id ? 'admin-user-update' : 'admin-user-create', { method: 'POST', data });
        userModal.hide(); await loadAdminDashboard();
      } catch (error) { showAlert(alert, error.message); }
      submit.disabled = false;
    });

    $('#addDeveloperBtn').addEventListener('click', () => {
      $('#developerForm').reset(); $('#developerId').value = ''; $('#developerModalTitle').textContent = 'Add developer';
      $('#developerOrder').value = Math.max(0, ...allDevelopers.map(item => item.displayOrder)) + 1;
      $('#developerPhotoRequired').textContent = '*'; $('#developerFormAlert').classList.add('d-none'); developerModal.show();
    });
    $('#adminDevelopersTable').addEventListener('click', async event => {
      const edit = event.target.closest('[data-developer-edit]');
      const del = event.target.closest('[data-developer-delete]');
      if (edit) {
        const developer = allDevelopers.find(item => Number(item.id) === Number(edit.dataset.developerEdit));
        if (!developer) return;
        $('#developerForm').reset(); $('#developerId').value = developer.id; $('#developerModalTitle').textContent = 'Edit developer';
        $('#developerName').value = developer.name; $('#developerStudentId').value = developer.studentId || '';
        $('#developerRole').value = developer.projectRole; $('#developerOrder').value = developer.displayOrder;
        $('#developerActive').value = developer.isActive ? '1' : '0'; $('#developerPhotoRequired').textContent = '(optional)';
        $('#developerFormAlert').classList.add('d-none'); developerModal.show();
      } else if (del) {
        const developer = allDevelopers.find(item => Number(item.id) === Number(del.dataset.developerDelete));
        if (!developer || !window.confirm(`Delete ${developer.name}'s developer profile?`)) return;
        del.disabled = true;
        try { await api('admin-developer-delete', { method: 'POST', data: { id: developer.id } }); await loadAdminDashboard(); }
        catch (error) { window.alert(error.message); del.disabled = false; }
      }
    });
    $('#developerForm').addEventListener('submit', async event => {
      event.preventDefault();
      const form = event.currentTarget; const alert = $('#developerFormAlert'); hideAlert(alert);
      if (!form.checkValidity()) { form.classList.add('was-validated'); showAlert(alert, 'Complete the required developer details.'); return; }
      const id = $('#developerId').value;
      if (!id && !$('#developerPhoto').files[0]) { showAlert(alert, 'Choose a profile photo for the new developer.'); return; }
      const data = new FormData();
      data.append('id', id); data.append('name', $('#developerName').value.trim());
      data.append('studentId', $('#developerStudentId').value.trim()); data.append('projectRole', $('#developerRole').value.trim());
      data.append('displayOrder', $('#developerOrder').value); data.append('isActive', $('#developerActive').value);
      if ($('#developerPhoto').files[0]) data.append('photo', $('#developerPhoto').files[0]);
      const submit = $('#saveDeveloperBtn'); submit.disabled = true;
      try { await api('admin-developer-save', { method: 'POST', formData: data }); developerModal.hide(); await loadAdminDashboard(); }
      catch (error) { showAlert(alert, error.message); }
      submit.disabled = false;
    });
  }

  async function init() {
    setupCommon();
    const page = document.body.dataset.page;
    if (page === 'login') { setupLogin(); return; }
    if (page === 'register') { setupRegister(); return; }
    if (page === 'faculty-register') { setupFacultyRegister(); return; }
    if (page === 'home') { setupHome(); return; }
    try {
      const result = await api('me');
      currentSession = result.user;
      setThemeForUser(currentSession);
    } catch (error) {
      window.location.href = 'login.html'; return;
    }
    const expected = page === 'student-dashboard' || page === 'request-letter' ? 'student' : page === 'faculty-dashboard' ? 'faculty' : page === 'admin-dashboard' ? 'admin' : null;
    if (expected && currentSession.role !== expected) { window.location.href = routeForRole(currentSession.role); return; }
    if (page === 'student-dashboard') setupStudentDashboard(currentSession);
    if (page === 'request-letter') setupRequestForm(currentSession);
    if (page === 'faculty-dashboard') setupFacultyDashboard(currentSession);
    if (page === 'letter-preview') setupLetterPreview(currentSession);
    if (page === 'admin-dashboard') setupAdminDashboard(currentSession);
  }

  document.addEventListener('DOMContentLoaded', () => {
    init().catch(error => {
      console.error(error);
      const target = $('#loginAlert') || $('#registerAlert') || $('#requestAlert');
      if (target) showAlert(target, error.message || 'The portal could not start.');
    });
  });
})();
