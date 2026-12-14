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

  initGoogleAuth({ buttonId, mode = 'login', msgId, noticeId = 'provider-notice' }) {
    const errorMessages = {
      google_not_configured: 'Google Sign-In is not configured on the server yet.',
      google_cancelled: 'Google Sign-In was cancelled before completion.',
      google_state_invalid: 'Google OAuth security verification expired. Please try again.',
      google_token_error: 'Could not complete Google authorization. Please try again.',
      google_id_token_missing: 'Google authentication token was missing. Please try again.',
      google_id_token_invalid: 'Google identity verification failed. Please try again.',
      google_token_expired: 'Google authentication token expired. Please try again.',
      google_unverified_email: 'A verified email address on your Google account is required.',
      google_account_conflict: 'This email is linked to another Google identity or unverified credential. Contact support.',
      google_admin_blocked: 'Administrator accounts must sign in through Admin Login.',
      google_server_error: 'Temporary authentication error while signing in with Google.',
      account_inactive: 'Your account is suspended or deactivated. Contact support.',
    };

    const msgEl = msgId ? document.getElementById(msgId) : null;
    const params = new URLSearchParams(window.location.search);
    const errCode = params.get('error');
    const errReason = params.get('reason');
    if (errCode && msgEl) {
      msgEl.style.color = 'var(--bearish)';
      let text = errorMessages[errCode] || 'Google Sign-In could not be completed. Please try again.';
      if (errReason) text += ` (${errReason})`;
      msgEl.textContent = text;
    }

    if (noticeId) {
      (async () => {
        try {
          const res = await this.get('auth/providers');
          const d = res.data || {};
          const notices = [];
          if (!d.google_configured) notices.push('Google Sign-In is currently unavailable.');
          if (!d.sms_configured) notices.push('SMS OTP is currently unavailable.');
          const box = document.getElementById(noticeId);
          if (notices.length && box) {
            box.style.display = 'flex';
            box.innerHTML = `<span style="font-size:12px;">${this.escapeHtml(notices.join(' • '))}</span>`;
          }
        } catch {}
      })();
    }

    const btn = document.getElementById(buttonId);
    if (!btn) return;
    btn.addEventListener('click', async () => {
      const originalHtml = btn.innerHTML;
      btn.disabled = true;
      btn.textContent = 'Redirecting to Google...';
      if (msgEl) msgEl.textContent = '';
      try {
        const fp = encodeURIComponent(this.getDeviceFingerprint());
        const m = mode === 'register' ? 'register' : 'login';
        const res = await this.get(`auth/google/url?mode=${m}&fp=${fp}`);
        window.location.href = res.data.url;
      } catch (e) {
        btn.disabled = false;
        btn.innerHTML = originalHtml;
        if (msgEl) {
          msgEl.style.color = 'var(--bearish)';
          msgEl.textContent = e.message;
        }
      }
    });
  },
};

window.HVApi = HVApi;
