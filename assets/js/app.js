/* DocVault front-end helpers: theme switch, toast messages, Fetch wrapper. */
(() => {
  'use strict';

  const root = document.documentElement;
  const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content ?? '';

  /* ---------- Theme (light / dark) ---------- */
  function applyTheme(theme) {
    root.setAttribute('data-bs-theme', theme);
    document.querySelectorAll('[data-theme-toggle]').forEach((btn) => {
      const dark = theme === 'dark';
      btn.setAttribute('aria-pressed', String(dark));
      const icon = btn.querySelector('i');
      if (icon) {
        icon.className = dark ? 'bi bi-sun' : 'bi bi-moon-stars';
      }
    });
  }

  function setTheme(theme) {
    try { localStorage.setItem('dv-theme', theme); } catch (e) { /* storage blocked: ignore */ }
    applyTheme(theme);
    // Later phases listen to this event to save the choice to the user's account.
    document.dispatchEvent(new CustomEvent('dv:theme', { detail: { theme } }));
  }

  applyTheme(root.getAttribute('data-bs-theme') || 'light');
  document.querySelectorAll('[data-theme-toggle]').forEach((btn) => {
    btn.addEventListener('click', () => {
      setTheme(root.getAttribute('data-bs-theme') === 'dark' ? 'light' : 'dark');
    });
  });

  /* ---------- Collapsible desktop sidebar ---------- */
  function applySidebarState(collapsed) {
    if (collapsed) {
      root.setAttribute('data-sidebar-collapsed', 'true');
    } else {
      root.removeAttribute('data-sidebar-collapsed');
    }
    document.querySelectorAll('[data-sidebar-toggle]').forEach((btn) => {
      btn.setAttribute('aria-expanded', String(!collapsed));
    });
  }

  applySidebarState(root.getAttribute('data-sidebar-collapsed') === 'true');
  document.querySelectorAll('[data-sidebar-toggle]').forEach((btn) => {
    btn.addEventListener('click', () => {
      const nextCollapsed = root.getAttribute('data-sidebar-collapsed') !== 'true';
      try { localStorage.setItem('dv-sidebar-collapsed', nextCollapsed ? '1' : '0'); } catch (e) { /* ignore */ }
      applySidebarState(nextCollapsed);
    });
  });

  /* ---------- Password visibility ---------- */
  document.querySelectorAll('[data-password-toggle]').forEach((button) => {
    button.addEventListener('click', () => {
      const input = document.getElementById(button.getAttribute('aria-controls'));
      if (!(input instanceof HTMLInputElement)) { return; }

      const showing = input.type === 'password';
      input.type = showing ? 'text' : 'password';
      button.textContent = showing ? 'Hide' : 'Show';
      button.setAttribute('aria-label', `${showing ? 'Hide' : 'Show'} password`);
      button.setAttribute('aria-pressed', String(showing));
    });
  });

  /* ---------- Toast messages ---------- */
  const toastIcons = {
    success: 'bi-check-circle-fill',
    danger: 'bi-exclamation-octagon-fill',
    warning: 'bi-exclamation-triangle-fill',
    info: 'bi-info-circle-fill',
  };

  function toast(message, type = 'success') {
    const area = document.getElementById('dvToastArea');
    if (!area || !window.bootstrap) { return; }
    const kind = toastIcons[type] ? type : 'info';

    const el = document.createElement('div');
    el.className = `toast align-items-center text-bg-${kind} border-0`;
    el.setAttribute('role', kind === 'danger' ? 'alert' : 'status');
    el.setAttribute('aria-live', kind === 'danger' ? 'assertive' : 'polite');
    el.setAttribute('aria-atomic', 'true');

    const wrap = document.createElement('div');
    wrap.className = 'd-flex';
    const body = document.createElement('div');
    body.className = 'toast-body d-flex align-items-center gap-2';
    const icon = document.createElement('i');
    icon.className = `bi ${toastIcons[kind]}`;
    icon.setAttribute('aria-hidden', 'true');
    const text = document.createElement('span');
    text.textContent = message; // textContent, never innerHTML: messages cannot inject HTML
    body.append(icon, text);

    const close = document.createElement('button');
    close.type = 'button';
    close.className = 'btn-close btn-close-white me-2 m-auto';
    close.setAttribute('data-bs-dismiss', 'toast');
    close.setAttribute('aria-label', 'Close');

    wrap.append(body, close);
    el.append(wrap);
    area.append(el);

    const instance = new bootstrap.Toast(el, { delay: kind === 'danger' ? 7000 : 4500 });
    el.addEventListener('hidden.bs.toast', () => el.remove());
    instance.show();
  }

  /* ---------- Fetch wrapper ----------
     Adds the CSRF header, sends JSON, and turns failures into readable errors:
       try { const data = await DocVault.fetch(url, { method: 'POST', body: {...} }); }
       catch (err) { DocVault.toast(err.message, 'danger'); }                      */
  async function dvFetch(url, options = {}) {
    const headers = {
      Accept: 'application/json',
      'X-CSRF-Token': csrfToken,
      'X-Requested-With': 'fetch',
      ...(options.headers || {}),
    };
    let body = options.body;
    if (body && !(body instanceof FormData) && typeof body === 'object') {
      headers['Content-Type'] = 'application/json';
      body = JSON.stringify(body);
    }

    let response;
    try {
      response = await fetch(url, { ...options, headers, body, credentials: 'same-origin' });
    } catch (err) {
      throw new Error('Network error. Check your connection and try again.');
    }

    let data = null;
    try { data = await response.json(); } catch (err) { /* not JSON */ }

    if (!response.ok || (data && data.success === false)) {
      throw new Error((data && data.message) || 'Something went wrong. Please try again.');
    }
    return data;
  }

  window.DocVault = { fetch: dvFetch, toast, csrfToken, setTheme };

  /* ---------- Persist theme choice for signed-in accounts ---------- */
  document.addEventListener('dv:theme', (event) => {
    const endpoint = document.body.dataset.themeEndpoint;
    const theme = event.detail && event.detail.theme;
    if (!endpoint || (theme !== 'light' && theme !== 'dark')) { return; }
    dvFetch(endpoint, { method: 'POST', body: { action: 'update_theme', theme } }).catch(() => {});
  });

  /* ---------- Show messages queued by PHP (flash) ---------- */
  document.addEventListener('DOMContentLoaded', () => {
    let flashes = [];
    try { flashes = JSON.parse(document.body.dataset.flashes || '[]'); } catch (e) { /* ignore */ }
    flashes.forEach((f) => toast(f.message, f.type));
  });
})();
