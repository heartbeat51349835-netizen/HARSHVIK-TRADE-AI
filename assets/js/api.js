/**
 * HARSHVIK AI - Shared API Client & Session Helpers
 */

const HVApi = {
  csrfToken: '',

  async request(path, options = {}) {
    const headers = new Headers(options.headers || {});
    if (this.csrfToken && !headers.has('X-CSRF-Token')) {
      headers.set('X-CSRF-Token', this.csrfToken);
    }
    if (!(options.body instanceof FormData) && options.body && !headers.has('Content-Type')) {
      headers.set('Content-Type', 'application/json');
    }

    const res = await fetch('/api/' + path.replace(/^\/+/, ''), {
      credentials: 'same-origin',
      ...options,
      headers,
    });

    let payload;
    try {
      payload = await res.json();
    } catch {
      throw new Error(`Unexpected response (HTTP ${res.status})`);
    }

    if (!res.ok || !payload.success) {
      const err = new Error(payload.message || 'Request failed');
      err.status = res.status;
      err.code = payload.error_code || 'ERROR';
      err.details = payload.details || null;
      throw err;
    }
    return payload;
  },

  get(path) {
    return this.request(path, { method: 'GET' });
  },

  post(path, body) {
    return this.request(path, {
      method: 'POST',
      body: body instanceof FormData ? body : JSON.stringify(body || {}),
    });
  },

  put(path, body) {
    return this.request(path, {
      method: 'PUT',
      body: JSON.stringify(body || {}),
    });
  },

  patch(path, body) {
    return this.request(path, {
      method: 'PATCH',
      body: JSON.stringify(body || {}),
    });
  },

  del(path) {
    return this.request(path, { method: 'DELETE' });
  },

  toast(message, type = 'info') {
    let box = document.getElementById('hv-toast-box');
    if (!box) {
      box = document.createElement('div');
      box.id = 'hv-toast-box';
      box.className = 'hv-toast-box';
      document.body.appendChild(box);
    }
    const t = document.createElement('div');
    t.className = 'hv-toast';
    t.style.borderColor = type === 'error' ? 'rgba(239,68,68,0.5)' : type === 'success' ? 'rgba(34,197,94,0.5)' : 'var(--border-strong)';
    t.textContent = message;
    box.appendChild(t);
    setTimeout(() => t.remove(), 4200);
  },

  escapeHtml(str) {
    return String(str ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  },

  getDeviceFingerprint() {
    const raw = [navigator.userAgent, screen.width + 'x' + screen.height, Intl.DateTimeFormat().resolvedOptions().timeZone].join('|');
    let hash = 0;
    for (let i = 0; i < raw.length; i++) {
      hash = ((hash << 5) - hash) + raw.charCodeAt(i);
      hash |= 0;
    }
    return 'fp_' + Math.abs(hash).toString(16);
  },
};

window.HVApi = HVApi;
