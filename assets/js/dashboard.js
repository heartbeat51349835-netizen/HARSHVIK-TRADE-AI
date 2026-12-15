/**
 * HARSHVIK GROUP - Customer Dashboard Controller (All 13 Modules)
 */

const HVDash = {
  SUPPORTED_TIMEFRAMES: [
    { tf_code: '1M',  tf_label: '1 Minute',   tf_minutes: 1 },
    { tf_code: '3M',  tf_label: '3 Minutes',  tf_minutes: 3 },
    { tf_code: '5M',  tf_label: '5 Minutes',  tf_minutes: 5 },
    { tf_code: '15M', tf_label: '15 Minutes', tf_minutes: 15 },
    { tf_code: '30M', tf_label: '30 Minutes', tf_minutes: 30 },
    { tf_code: '45M', tf_label: '45 Minutes', tf_minutes: 45 },
    { tf_code: '1H',  tf_label: '1 Hour',     tf_minutes: 60 },
    { tf_code: '2H',  tf_label: '2 Hours',    tf_minutes: 120 },
    { tf_code: '4H',  tf_label: '4 Hours',    tf_minutes: 240 },
    { tf_code: '6H',  tf_label: '6 Hours',    tf_minutes: 360 },
    { tf_code: '8H',  tf_label: '8 Hours',    tf_minutes: 480 },
    { tf_code: '12H', tf_label: '12 Hours',   tf_minutes: 720 },
    { tf_code: 'D1',  tf_label: '1 Day',      tf_minutes: 1440 },
    { tf_code: 'W1',  tf_label: '1 Week',     tf_minutes: 10080 },
    { tf_code: 'MN',  tf_label: '1 Month',    tf_minutes: 43200 },
  ],

  getTimeframeCatalog() {
    const cfgList = this.state.tradingConfig?.supported_timeframes || this.state.tradingConfig?.timeframes;
    if (Array.isArray(cfgList) && cfgList.length >= 15) {
      return cfgList;
    }
    return this.SUPPORTED_TIMEFRAMES;
  },

  getPreferredDefaultTimeframe(fallback = '1H') {
    const saved = (localStorage.getItem('hv_default_timeframe') || '').toUpperCase().trim();
    const valid = this.getTimeframeCatalog().some(t => t.tf_code === saved);
    return valid ? saved : fallback;
  },

  formatTimeframeDisplay(tfCode) {
    const up = String(tfCode || '1H').toUpperCase().trim();
    const alias = { D1: '1D', W1: '1W', MN: '1MN' };
    return alias[up] || up;
  },

  setPreferredDefaultTimeframe(tfCode) {
    const up = String(tfCode || '1H').toUpperCase().trim();
    localStorage.setItem('hv_default_timeframe', up);
    HVApi.toast(`Default timeframe saved: ${this.formatTimeframeDisplay(up)}`, 'success');
  },

  buildTimeframeOptionsHtml(selectedTf = '1H', includeAll = false) {
    const upSel = String(selectedTf || '1H').toUpperCase().trim();
    const list = this.getTimeframeCatalog();
    const opts = includeAll ? ['<option value="ALL">All Timeframes</option>'] : [];
    for (const t of list) {
      const codeDisp = this.formatTimeframeDisplay(t.tf_code);
      opts.push(`<option value="${HVApi.escapeHtml(t.tf_code)}" ${t.tf_code === upSel ? 'selected' : ''}>${HVApi.escapeHtml(codeDisp)} — ${HVApi.escapeHtml(t.tf_label)}</option>`);
    }
    return opts.join('');
  },

  state: {
    user: null,
    isAdmin: false,
    subscription: null,
    accessPolicy: {},
    entitlements: [],
    tradingConfig: { markets: [], timeframes: [], concepts: [] },
    analyses: [],
    currentView: 'overview',
    activeReport: null,
    activeThreadUuid: '',
    tvSelections: {},
  },

  async init() {
    if (localStorage.getItem('hv_dash_theme') === 'light') {
      document.body.classList.add('hv-dash-light');
    }
    if (localStorage.getItem('hv_sidebar_collapsed') === '1') {
      document.body.classList.add('hv-sidebar-collapsed');
    }
    try {
      const me = await HVApi.get('auth/me');
      if (!me.data.authenticated) {
        window.location.replace('/login.html');
        return;
      }
      this.state.user = me.data.user;
      this.state.isAdmin = me.data.is_admin;
      this.state.subscription = me.data.active_subscription;
      this.state.accessPolicy = me.data.access_policy || {};
      this.state.entitlements = me.data.feature_statuses || [];
      HVApi.csrfToken = me.data.csrf_token || '';

      document.getElementById('dd-user-name').textContent = this.state.user.full_name;
      document.getElementById('dd-user-role').textContent = this.state.isAdmin
        ? 'Administrator'
        : 'Trader Account';
      this.renderUserAvatar(this.state.user.full_name, this.state.user.email);
      if (this.state.isAdmin) {
        document.getElementById('admin-link-item').style.display = 'flex';
      }

      try {
        const cfg = await HVApi.get('config/trading');
        this.state.tradingConfig = cfg.data;
      } catch {}

      this.initGlobalSearch();
      this.initNotifPopover();
      this.refreshUnreadCount();
      if (navigator.serviceWorker && navigator.serviceWorker.addEventListener) {
        navigator.serviceWorker.addEventListener('message', (ev) => {
          if (ev.data && ev.data.type === 'HV_OPEN_URL' && ev.data.url) {
            this.navigateNotificationUrl(ev.data.url);
          }
        });
      }
      if (this.state.notifPollTimer) clearInterval(this.state.notifPollTimer);
      this.state.notifPollTimer = setInterval(() => this.refreshUnreadCount(), 30000);

      document.addEventListener('click', (ev) => {
        const pWrap = document.getElementById('profile-wrap');
        const dd = document.getElementById('user-dropdown');
        if (dd && pWrap && !pWrap.contains(ev.target)) dd.classList.remove('open');

        const nWrap = document.getElementById('notif-wrap');
        const np = document.getElementById('notif-popover');
        if (np && nWrap && !nWrap.contains(ev.target)) np.classList.remove('open');

        const sWrap = document.getElementById('global-search-wrap');
        const sr = document.getElementById('global-search-results');
        if (sr && sWrap && !sWrap.contains(ev.target)) sr.classList.remove('open');
      });

      window.addEventListener('hashchange', () => {
        const rawHash = window.location.hash.replace('#', '') || 'overview';
        const cleanView = rawHash.split('?')[0];
        if (cleanView !== this.state.currentView || rawHash.includes('signal=')) {
          this.go(rawHash);
        }
      });

      const hashView = window.location.hash.replace('#', '');
      await this.go(hashView || 'overview');
    } catch (err) {
      document.getElementById('dash-main').innerHTML = `<div class="hv-card hv-banner-error">Session error: ${HVApi.escapeHtml(err.message)}. <a href="/login.html" class="btn btn-primary btn-sm">Sign In</a></div>`;
    }
  },

  toggleDesktopCollapse() {
    const collapsed = document.body.classList.toggle('hv-sidebar-collapsed');
    localStorage.setItem('hv_sidebar_collapsed', collapsed ? '1' : '0');
  },

  toggleTheme() {
    const isLight = document.body.classList.toggle('hv-dash-light');
    localStorage.setItem('hv_dash_theme', isLight ? 'light' : 'dark');
    const mountId = this.state.tvMountId;
    if ((this.state.currentView === 'analyzer' || this.state.currentView === 'mtf') && mountId && document.getElementById(mountId)) {
      this.mountTradingViewChart(
        this.state.tvSymbol || 'BTCUSD',
        this.state.tvTf || '1H',
        { mountId, extLinkId: this.state.tvExtLinkId || 'tv-ext-link' }
      );
    }
  },

  initGlobalSearch() {
    const input = document.getElementById('global-search-input');
    const results = document.getElementById('global-search-results');
    if (!input || !results) return;

    const moduleIndex = [
      { type: 'Page', title: 'Dashboard Overview', view: 'overview' },
      { type: 'Page', title: 'Web Terminal (Demo Trading)', view: 'terminal' },
      { type: 'Page', title: 'Demo Accounts & Brokers', view: 'demo-accounts' },
      { type: 'Page', title: 'AI Chart Analyzer', view: 'analyzer' },
      { type: 'Page', title: 'Multi-Timeframe Analysis', view: 'mtf' },
      { type: 'Page', title: 'AI Trading Assistant', view: 'assistant' },
      { type: 'Page', title: 'Trading Signals', view: 'signals' },
      { type: 'Page', title: 'Market Scanner', view: 'scanner' },
      { type: 'Page', title: 'Market Watchlist', view: 'watchlist' },
      { type: 'Page', title: 'Trading Tools & Calculators', view: 'tools' },
      { type: 'Page', title: 'Economic Calendar', view: 'calendar' },
      { type: 'Page', title: 'Trading Journal', view: 'journal' },
      { type: 'Page', title: 'Portfolio Tracker', view: 'portfolio' },
      { type: 'Page', title: 'Strategy Backtesting', view: 'backtesting' },
      { type: 'Page', title: 'Analysis History', view: 'history' },
      { type: 'Page', title: 'Bookmarked Reports', view: 'bookmarks' },
      { type: 'Page', title: 'Trading Academy', view: 'academy' },
      { type: 'Page', title: 'Learning Progress', view: 'progress' },
      { type: 'Page', title: 'Profile', view: 'profile' },
      { type: 'Page', title: 'Account Settings', view: 'settings' },
      { type: 'Page', title: 'Security', view: 'security' },
      { type: 'Page', title: 'Help & Support', view: 'support' },
    ];

    const runQuery = () => {
      const q = input.value.trim().toLowerCase();
      if (!q) { results.classList.remove('open'); return; }
      const hits = [];
      for (const m of moduleIndex) {
        if (m.title.toLowerCase().includes(q) || m.view.includes(q)) hits.push(m);
      }
      for (const a of (this.state.analyses || []).slice(0, 30)) {
        const lbl = `${a.instrument} (${a.timeframe})`;
        if (lbl.toLowerCase().includes(q) || String(a.market_bias || '').toLowerCase().includes(q)) {
          hits.push({ type: 'Report', title: `${lbl} — ${a.market_bias || a.status}`, uuid: a.uuid });
        }
      }
      const top = hits.slice(0, 8);
      results.innerHTML = top.length
        ? top.map((h, idx) => `
            <button type="button" class="fv-search-hit" data-idx="${idx}">
              <span>${HVApi.escapeHtml(h.title)}</span>
              <span class="hv-badge">${HVApi.escapeHtml(h.type)}</span>
            </button>`).join('')
        : '<div style="padding:10px; font-size:12px; color:var(--text-muted);">No matching workspace pages or saved reports.</div>';
      results.querySelectorAll('.fv-search-hit').forEach((btn, idx) => {
        btn.addEventListener('click', () => {
          const item = top[idx];
          results.classList.remove('open');
          input.value = '';
          if (item.uuid) this.openHistoryDetail(item.uuid, false, 'overview');
          else if (item.view) this.go(item.view);
        });
      });
      results.classList.add('open');
    };

    input.addEventListener('input', runQuery);
    input.addEventListener('focus', () => { if (input.value.trim()) runQuery(); });
    document.addEventListener('keydown', (ev) => {
      if ((ev.ctrlKey || ev.metaKey) && ev.key.toLowerCase() === 'k') {
        ev.preventDefault();
        input.focus();
      } else if (ev.key === 'Escape') {
        results.classList.remove('open');
      }
    });
  },

  setNotifBadge(count) {
    const n = Math.max(0, Number(count) || 0);
    const badgeEl = document.getElementById('notif-badge');
    if (!badgeEl) return;
    if (n > 0) {
      badgeEl.style.display = 'inline-flex';
      badgeEl.textContent = n > 99 ? '99+' : String(n);
    } else {
      badgeEl.style.display = 'none';
      badgeEl.textContent = '0';
    }
  },

  async refreshUnreadCount() {
    try {
      const res = await HVApi.get('notifications/unread-count');
      this.setNotifBadge(res.data?.unread_count ?? 0);
    } catch {}
  },

  navigateNotificationUrl(destUrl) {
    const raw = String(destUrl || '').trim();
    if (!raw) {
      this.go('notifications');
      return;
    }
    if (raw.startsWith('/dashboard/#') || raw.startsWith('#')) {
      const hashPart = raw.includes('#') ? raw.split('#')[1] : 'notifications';
      this.go(hashPart || 'notifications');
      return;
    }
    if (raw.startsWith('/')) {
      window.location.href = raw;
      return;
    }
    this.go('notifications');
  },

  async openNotificationItem(id, destUrl, isRead) {
    if (!isRead && id) {
      try {
        const res = await HVApi.post(`notifications/${id}/read`, {});
        this.setNotifBadge(res.data?.unread_count ?? 0);
      } catch {}
    }
    document.getElementById('notif-popover')?.classList.remove('open');
    if (destUrl) {
      this.navigateNotificationUrl(destUrl);
    } else if (this.state.currentView === 'notifications') {
      this.renderNotifications();
    }
  },

  initNotifPopover() {
    const bell = document.getElementById('notif-bell-btn');
    const pop = document.getElementById('notif-popover');
    if (!bell || !pop) return;
    bell.addEventListener('click', async (ev) => {
      ev.stopPropagation();
      document.getElementById('user-dropdown')?.classList.remove('open');
      const willOpen = !pop.classList.contains('open');
      pop.classList.toggle('open', willOpen);
      if (!willOpen) return;
      const list = document.getElementById('notif-popover-list');
      list.innerHTML = '<div style="padding:10px 4px; color:var(--text-muted);">Loading notifications...</div>';
      try {
        const res = await HVApi.get('notifications');
        const payload = res.data || {};
        const items = Array.isArray(payload) ? payload : (payload.items || []);
        if (typeof payload.unread_count === 'number') this.setNotifBadge(payload.unread_count);
        const rows = items.slice(0, 7);
        list.innerHTML = rows.length
          ? rows.map(n => {
              const typeBadge = String(n.notification_type || n.category || 'system').replace(/_/g, ' ').toUpperCase();
              const isRead = Number(n.is_read) === 1;
              return `
                <button type="button" class="hv-notif-pop-item" data-nid="${Number(n.id)}" data-url="${HVApi.escapeHtml(n.destination_url || '')}" data-read="${isRead ? '1' : '0'}"
                  style="display:block; width:100%; text-align:left; background:none; border:none; border-bottom:1px solid var(--border-subtle); padding:8px 4px; cursor:pointer; opacity:${isRead ? 0.65 : 1}; color:inherit;">
                  <div class="hv-flex-between" style="gap:6px; margin-bottom:2px;">
                    <span style="font-weight:600; font-size:12px; color:var(--text-primary);">${!isRead ? '<span style="display:inline-block;width:6px;height:6px;border-radius:50%;background:var(--accent);margin-right:5px;"></span>' : ''}${HVApi.escapeHtml(n.title)}</span>
                    <span class="hv-badge" style="font-size:9.5px; padding:1px 5px;">${HVApi.escapeHtml(typeBadge)}</span>
                  </div>
                  <div style="font-size:11.5px; color:var(--text-muted); line-height:1.4;">${HVApi.escapeHtml(n.message)}</div>
                </button>`;
            }).join('')
          : '<div style="padding:12px 4px; color:var(--text-muted);">No notifications yet.</div>';

        list.querySelectorAll('.hv-notif-pop-item').forEach(btn => {
          btn.addEventListener('click', () => {
            this.openNotificationItem(
              Number(btn.dataset.nid),
              btn.dataset.url || '',
              btn.dataset.read === '1'
            );
          });
        });
      } catch {
        list.innerHTML = '<div style="padding:10px 4px; color:var(--text-muted);">Unable to load notifications.</div>';
      }
    });
  },

  renderSkeleton(cards = 4) {
    return `
      <div class="fv-section-card" style="margin-bottom:16px;">
        <div class="fv-skeleton" style="height:24px; width:220px; margin-bottom:10px;"></div>
        <div class="fv-skeleton" style="height:14px; width:360px; max-width:100%;"></div>
      </div>
      <div class="hv-grid-2">
        ${Array.from({ length: cards }).map(() => '<div class="fv-section-card"><div class="fv-skeleton" style="height:96px; width:100%;"></div></div>').join('')}
      </div>`;
  },

  getUserInitials(name, email = '') {
    const words = String(name || '')
      .trim()
      .split(/\s+/)
      .map(w => w.replace(/[^A-Za-z]/g, ''))
      .filter(Boolean);
    if (words.length >= 2) {
      return (words[0][0] + words[words.length - 1][0]).toUpperCase();
    }
    if (words.length === 1) {
      return words[0][0].toUpperCase();
    }
    const emailLetters = String(email || '').replace(/[^A-Za-z]/g, '');
    if (emailLetters.length > 0) {
      return emailLetters[0].toUpperCase();
    }
    return '';
  },

  renderUserAvatar(name, email = '') {
    const el = document.getElementById('user-initials');
    if (!el) return;
    const initials = this.getUserInitials(name, email);
    if (initials) {
      el.textContent = initials;
    } else {
      el.innerHTML = '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>';
    }
  },

  toggleSidebar(force) {
    const sidebar = document.getElementById('dash-sidebar');
    const backdrop = document.getElementById('dash-sidebar-backdrop');
    if (!sidebar) return;
    const next = typeof force === 'boolean' ? force : !sidebar.classList.contains('open');
    sidebar.classList.toggle('open', next);
    if (backdrop) backdrop.classList.toggle('open', next);
  },

  async logout() {
    try { await HVApi.post('auth/logout', {}); } catch {}
    window.location.href = '/login.html';
  },

  getEntitlement(featureKey) {
    return this.state.entitlements.find(f => f.feature_key === featureKey) || { status: 'ACTIVE', allowed: true, banner: '' };
  },

  renderEntitlementBanner(featureKey) {
    const ent = this.getEntitlement(featureKey);
    if (ent.allowed) {
      return '';
    }
    if (ent.status !== 'MAINTENANCE' && ent.status !== 'SUSPENDED' && ent.status !== 'DISABLED') {
      return '';
    }
    return `
      <div class="hv-banner hv-banner-error" style="margin-bottom:16px;">
        <div>
          <span class="hv-badge hv-badge-warning" style="margin-right:8px;">${HVApi.escapeHtml(ent.status)}</span>
          <span style="font-size:13px;">${HVApi.escapeHtml(ent.banner || 'This module is currently unavailable.')}</span>
        </div>
      </div>`;
  },

  updateHeaderBreadcrumb(view) {
    const crumbEl = document.getElementById('dash-header-crumb');
    if (!crumbEl) return;
    const labels = {
      overview: ['Workspace', 'Dashboard Overview'],
      terminal: ['Workspace', 'Web Terminal (Demo)'],
      'demo-accounts': ['Trading Management', 'Demo Accounts & Brokers'],
      analyzer: ['Workspace', 'AI Chart Analyzer'],
      mtf: ['Workspace', 'Multi-Timeframe Analysis'],
      assistant: ['Workspace', 'AI Trading Assistant'],
      signals: ['Workspace', 'Trading Signals'],
      scanner: ['Markets & Tools', 'Market Scanner'],
      watchlist: ['Markets & Tools', 'Market Watchlist'],
      tools: ['Markets & Tools', 'Trading Tools'],
      calendar: ['Markets & Tools', 'Economic Calendar'],
      journal: ['Trading Management', 'Trading Journal'],
      portfolio: ['Trading Management', 'Portfolio Tracker'],
      backtesting: ['Trading Management', 'Strategy Backtesting'],
      history: ['Trading Management', 'Analysis History'],
      bookmarks: ['Trading Management', 'Bookmarked Reports'],
      academy: ['Learning', 'Trading Academy'],
      progress: ['Learning', 'Learning Progress'],
      profile: ['Account', 'Profile'],
      settings: ['Account', 'Account Settings'],
      notifications: ['Account', 'Notifications'],
      security: ['Account', 'Security'],
      support: ['Account', 'Help & Support'],
    };
    const pair = labels[view] || ['Workspace', 'Dashboard Overview'];
    crumbEl.innerHTML = `<span>${HVApi.escapeHtml(pair[0])}</span><span>/</span><strong>${HVApi.escapeHtml(pair[1])}</strong>`;
  },

  async refreshEntitlements() {
    const res = await HVApi.get('billing/entitlements');
    this.state.entitlements = res.data.features || [];
  },

  async go(view) {
    if (typeof view === 'string' && view.startsWith('history/')) {
      const uuid = view.slice('history/'.length);
      this.state.currentView = 'history';
      this.updateHeaderBreadcrumb('history');
      document.querySelectorAll('.hv-sidebar-item').forEach(el => {
        el.classList.toggle('active', el.dataset.view === 'history');
      });
      this.toggleSidebar(false);
      await this.openHistoryDetail(uuid, false, 'history');
      return;
    }

    if (this.state.signalsPollTimer) {
      clearInterval(this.state.signalsPollTimer);
      this.state.signalsPollTimer = null;
    }
    if (this.state.terminalPollTimer) {
      clearInterval(this.state.terminalPollTimer);
      this.state.terminalPollTimer = null;
    }

    if (typeof view === 'string' && view.includes('?')) {
      const [vPart, qPart] = view.split('?');
      const params = new URLSearchParams(qPart || '');
      const sigId = params.get('signal');
      if (sigId) {
        this.state.focusSignalUuid = sigId;
        this.state.signalsTab = 'all-signals';
      }
      view = vPart || 'overview';
    }

    if (view === 'subscription') {
      view = 'overview';
    }

    this.state.currentView = view;
    this.updateHeaderBreadcrumb(view);
    const targetHash = (view === 'signals' && this.state.focusSignalUuid)
      ? `signals?signal=${encodeURIComponent(this.state.focusSignalUuid)}`
      : view;
    if (window.location.hash !== '#' + targetHash) {
      window.location.hash = targetHash;
    }
    document.querySelectorAll('.hv-sidebar-item').forEach(el => {
      el.classList.toggle('active', el.dataset.view === view);
    });
    this.toggleSidebar(false);

    const map = {
      overview: () => this.renderOverview(),
      terminal: () => this.renderTerminal(),
      'demo-accounts': () => this.renderDemoAccounts(),
      analyzer: () => this.renderAnalyzer(),
      mtf: () => this.renderMtf(),
      assistant: () => this.renderAssistant(),
      signals: () => this.renderSignals(),
      scanner: () => this.renderScanner(),
      watchlist: () => this.renderWatchlist(),
      tools: () => this.renderTools(),
      calendar: () => this.renderCalendar(),
      journal: () => this.renderJournal(),
      portfolio: () => this.renderPortfolio(),
      backtesting: () => this.renderBacktesting(),
      history: () => this.renderHistory(false),
      bookmarks: () => this.renderHistory(true),
      academy: () => this.renderAcademy(),
      progress: () => this.renderLearningProgress(),
      profile: () => this.renderProfile(),
      settings: () => this.renderSettings(),
      notifications: () => this.renderNotifications(),
      security: () => this.renderSecurity(),
      support: () => this.renderSupport(),
    };
    try {
      await (map[view] || map.overview)();
    } catch (err) {
      const main = document.getElementById('dash-main');
      if (main) {
        main.innerHTML = `<div class="hv-card hv-banner-error">Unable to load section: ${HVApi.escapeHtml(err.message || 'Unknown error')}</div>`;
      }
      HVApi.toast(err.message || 'Unable to load section', 'error');
    }
  },

  isIdentifiable(val) {
    const s = String(val ?? '').trim();
    if (!s) return false;
    const low = s.toLowerCase();
    return low !== 'n/a' && low !== 'none' && low !== '—' && !low.startsWith('not identifiable');
  },

  openImageModal(imageUrl, title = 'Original Chart Screenshot') {
    if (!imageUrl) return;
    const existing = document.getElementById('hv-lightbox-modal');
    if (existing) existing.remove();

    const backdrop = document.createElement('div');
    backdrop.id = 'hv-lightbox-modal';
    backdrop.className = 'hv-modal-backdrop';
    backdrop.innerHTML = `
      <div class="hv-modal-dialog" role="dialog" aria-modal="true" aria-label="${HVApi.escapeHtml(title)}">
        <div class="hv-modal-header">
          <div style="font-weight:600; font-size:14px;">${HVApi.escapeHtml(title)}</div>
          <div style="display:flex; gap:8px; align-items:center;">
            <a href="${HVApi.escapeHtml(imageUrl)}" target="_blank" rel="noopener" class="btn btn-secondary btn-sm">Open in Tab</a>
            <button type="button" id="hv-modal-close" class="btn btn-secondary btn-sm">Close</button>
          </div>
        </div>
        <div class="hv-modal-body">
          <div id="hv-modal-loading" class="hv-img-status">Loading high-resolution chart...</div>
          <img id="hv-modal-img" src="${HVApi.escapeHtml(imageUrl)}" alt="${HVApi.escapeHtml(title)}" style="display:none;" />
        </div>
      </div>
    `;
    document.body.appendChild(backdrop);

    const img = backdrop.querySelector('#hv-modal-img');
    const loading = backdrop.querySelector('#hv-modal-loading');
    img.addEventListener('load', () => {
      loading.style.display = 'none';
      img.style.display = 'block';
    });
    img.addEventListener('error', () => {
      loading.innerHTML = '<div style="color:var(--bearish);">Unable to load chart image. Check your session or verify the file exists.</div>';
    });

    const closeModal = () => {
      document.removeEventListener('keydown', onEsc);
      backdrop.remove();
    };
    const onEsc = (ev) => {
      if (ev.key === 'Escape') closeModal();
    };
    document.addEventListener('keydown', onEsc);
    backdrop.querySelector('#hv-modal-close').addEventListener('click', closeModal);
    backdrop.addEventListener('click', (ev) => {
      if (ev.target === backdrop) closeModal();
    });
  },

  // 1. DASHBOARD OVERVIEW (FinTech KPI Strip + 4 Real Performance Charts + Recent Analyses & Watchlist)
  async renderOverview() {
    const main = document.getElementById('dash-main');
    main.innerHTML = this.renderSkeleton(4);
    try {
      const res = await HVApi.get('dashboard/overview');
      const d = res.data;
      this.state.entitlements = d.entitlements || this.state.entitlements;
      if (Array.isArray(d.recent_analyses)) {
        this.state.analyses = d.recent_analyses;
      }
      this.setNotifBadge(d.unread_notifications);

      const js = d.journal_stats || { total_trades: 0, winning_trades: 0, losing_trades: 0, breakeven_trades: 0, win_rate: 0, avg_rr: 0, profit_factor: 0, net_pnl: 0, max_drawdown: 0, equity_series: [], monthly_breakdown: {} };
      const chartEnt = this.getEntitlement('ai_chart_analysis');
      const totalAnalyses = Number(d.total_analyses ?? (d.recent_analyses || []).length);
      const firstName = String(this.state.user.full_name || 'Trader').trim().split(/\s+/)[0] || 'Trader';
      const hr = new Date().getHours();
      const dayPart = hr < 12 ? 'Good morning' : (hr < 17 ? 'Good afternoon' : 'Good evening');
      const dateStr = new Date().toLocaleDateString(undefined, { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });
      const acad = d.academy_progress || { completed_lessons: 0, total_lessons: 16 };
      const acadPct = acad.total_lessons > 0 ? Math.min(100, Math.round((acad.completed_lessons / acad.total_lessons) * 100)) : 0;
      const sys = d.system_status || { database: 'Connected', ai_analysis: 'Operational', market_feed: 'Demo Mode', platform_access: 'Open Access' };
      const watchlist = Array.isArray(d.watchlist) ? d.watchlist : [];
      const qData = d.watchlist_quotes || { connected: false, quotes: [] };
      const quotesMap = {};
      (qData.quotes || []).forEach(q => { if (q && q.symbol) quotesMap[String(q.symbol).toUpperCase().replace(/[^A-Z0-9]/g, '')] = q; });

      const buildEquitySvg = () => {
        const pts = Array.isArray(js.equity_series) ? js.equity_series : [];
        if (pts.length < 2) {
          return `<div class="fv-empty-state">Log at least 1 closed trade in your Trading Journal to plot your live cumulative equity curve.<br/><button type="button" class="btn btn-secondary btn-sm" style="margin-top:10px;" onclick="HVDash.go('journal')">Add Journal Trade</button></div>`;
        }
        const vals = pts.map(p => Number(p.equity));
        const minV = Math.min(0, ...vals);
        const maxV = Math.max(1, ...vals);
        const span = Math.max(1, maxV - minV);
        const coords = pts.map((p, idx) => {
          const x = 14 + (idx / (pts.length - 1)) * 572;
          const y = 142 - (((Number(p.equity) - minV) / span) * 120);
          return `${x.toFixed(1)},${y.toFixed(1)}`;
        });
        const stroke = Number(js.net_pnl) >= 0 ? '#10b981' : '#ef4444';
        const areaCoords = `14,142 ${coords.join(' ')} 586,142`;
        return `
          <svg viewBox="0 0 600 156" style="width:100%; height:158px; display:block;" aria-label="Equity curve chart">
            <defs>
              <linearGradient id="fvEqGrad" x1="0" y1="0" x2="0" y2="1">
                <stop offset="0%" stop-color="${stroke}" stop-opacity="0.28"/>
                <stop offset="100%" stop-color="${stroke}" stop-opacity="0.01"/>
              </linearGradient>
            </defs>
            <line x1="14" y1="142" x2="586" y2="142" stroke="rgba(148,163,184,0.16)" stroke-width="1"/>
            <polygon points="${areaCoords}" fill="url(#fvEqGrad)" />
            <polyline fill="none" stroke="${stroke}" stroke-width="2.2" stroke-linejoin="round" points="${coords.join(' ')}" />
          </svg>
          <div class="hv-flex-between" style="font-size:11.5px; color:var(--text-muted); margin-top:6px;">
            <span>${pts.length - 1} tracked trade(s)</span>
            <span class="tabular-nums">Max DD: -${js.max_drawdown} &bull; Profit Factor: ${js.profit_factor ?? 0}</span>
          </div>`;
      };

      const buildWinLossChart = () => {
        const w = Number(js.winning_trades || 0);
        const l = Number(js.losing_trades || 0);
        const be = Number(js.breakeven_trades || 0);
        const closed = w + l + be;
        if (closed === 0) {
          return `<div class="fv-empty-state">Win / Loss / Breakeven ratios populate automatically from your closed journal executions.</div>`;
        }
        const wp = Math.round((w / closed) * 100);
        const lp = Math.round((l / closed) * 100);
        const bp = Math.max(0, 100 - wp - lp);
        const r = 44;
        const c = 2 * Math.PI * r;
        const wLen = (wp / 100) * c;
        const lLen = (lp / 100) * c;
        return `
          <div style="display:flex; align-items:center; gap:20px; flex-wrap:wrap;">
            <svg width="112" height="112" viewBox="0 0 112 112" aria-label="Win loss distribution">
              <circle cx="56" cy="56" r="${r}" fill="none" stroke="rgba(148,163,184,0.16)" stroke-width="11"/>
              <circle cx="56" cy="56" r="${r}" fill="none" stroke="#10b981" stroke-width="11" stroke-dasharray="${wLen.toFixed(1)} ${c.toFixed(1)}" transform="rotate(-90 56 56)"/>
              <circle cx="56" cy="56" r="${r}" fill="none" stroke="#ef4444" stroke-width="11" stroke-dasharray="${lLen.toFixed(1)} ${c.toFixed(1)}" stroke-dashoffset="${(-wLen).toFixed(1)}" transform="rotate(-90 56 56)"/>
              <text x="56" y="60" text-anchor="middle" fill="var(--text-primary)" font-size="15" font-weight="700" font-family="JetBrains Mono, monospace">${js.win_rate}%</text>
            </svg>
            <div style="flex:1; min-width:160px; display:flex; flex-direction:column; gap:8px; font-size:12.5px;">
              <div class="hv-flex-between"><span><span style="color:#10b981;">&#9679;</span> Wins</span><strong class="tabular-nums">${w} (${wp}%)</strong></div>
              <div class="hv-flex-between"><span><span style="color:#ef4444;">&#9679;</span> Losses</span><strong class="tabular-nums">${l} (${lp}%)</strong></div>
              <div class="hv-flex-between"><span><span style="color:#94a3b8;">&#9679;</span> Breakeven</span><strong class="tabular-nums">${be} (${bp}%)</strong></div>
            </div>
          </div>`;
      };

      const buildMonthlyChart = () => {
        const entries = Object.entries(js.monthly_breakdown || {}).slice(-6);
        if (!entries.length) {
          return `<div class="fv-empty-state">Monthly performance bars will appear after you record your first trade.</div>`;
        }
        const maxAbs = Math.max(1, ...entries.map(([, v]) => Math.abs(Number(v.net_pnl || 0))));
        return `
          <div style="display:flex; align-items:flex-end; gap:10px; height:142px; padding-top:12px;">
            ${entries.map(([mo, v]) => {
              const pnl = Number(v.net_pnl || 0);
              const h = Math.max(10, Math.round((Math.abs(pnl) / maxAbs) * 96));
              const col = pnl >= 0 ? '#10b981' : '#ef4444';
              return `
                <div style="flex:1; display:flex; flex-direction:column; align-items:center; gap:5px; min-width:0;">
                  <span class="tabular-nums" style="font-size:10.5px; color:${col};">${pnl >= 0 ? '+' : ''}${Math.round(pnl)}</span>
                  <div style="width:100%; max-width:34px; height:${h}px; border-radius:4px 4px 0 0; background:${col}; opacity:0.88;"></div>
                  <span class="tabular-nums" style="font-size:10.5px; color:var(--text-muted);">${HVApi.escapeHtml(mo.slice(2))}</span>
                </div>`;
            }).join('')}
          </div>`;
      };

      const buildActivityChart = () => {
        const act = Array.isArray(d.activity_series) ? d.activity_series : [];
        const totalAct = act.reduce((s, x) => s + Number(x.analyses || 0) + Number(x.trades || 0), 0);
        if (!act.length || totalAct === 0) {
          return `<div class="fv-empty-state">Analyze charts or log journal entries to visualize your 7-day trading activity cadence.</div>`;
        }
        const maxDay = Math.max(1, ...act.map(x => Number(x.analyses || 0) + Number(x.trades || 0)));
        return `
          <div style="display:flex; align-items:flex-end; gap:10px; height:128px; padding-top:8px;">
            ${act.map(day => {
              const aCnt = Number(day.analyses || 0);
              const tCnt = Number(day.trades || 0);
              const ah = Math.round((aCnt / maxDay) * 86);
              const th = Math.round((tCnt / maxDay) * 86);
              return `
                <div style="flex:1; display:flex; flex-direction:column; align-items:center; gap:4px;">
                  <span class="tabular-nums" style="font-size:10.5px; color:var(--text-secondary);">${aCnt + tCnt}</span>
                  <div style="display:flex; gap:3px; align-items:flex-end; height:88px;">
                    <div title="Analyses: ${aCnt}" style="width:10px; height:${Math.max(3, ah)}px; background:#10b981; border-radius:3px 3px 0 0;"></div>
                    <div title="Journal Trades: ${tCnt}" style="width:10px; height:${Math.max(3, th)}px; background:#38bdf8; border-radius:3px 3px 0 0;"></div>
                  </div>
                  <span style="font-size:10.5px; color:var(--text-muted);">${HVApi.escapeHtml(day.label)}</span>
                </div>`;
            }).join('')}
          </div>
          <div style="display:flex; gap:14px; font-size:11px; color:var(--text-muted); margin-top:6px;">
            <span><span style="color:#10b981;">&#9632;</span> Chart Analyses</span>
            <span><span style="color:#38bdf8;">&#9632;</span> Journal Trades</span>
          </div>`;
      };

      main.innerHTML = `
        <!-- Welcome Banner -->
        <div class="fv-page-head">
          <div>
            <div class="hv-micro-label" style="color:var(--accent); margin-bottom:4px;">HARSHVIK GROUP WORKSPACE &bull; ${HVApi.escapeHtml(dateStr)}</div>
            <h1 class="fv-page-title">${dayPart}, ${HVApi.escapeHtml(firstName)}</h1>
            <p class="fv-page-sub">Rule-based Smart Money intelligence, structured execution tracking, and portfolio oversight.</p>
          </div>
          <div style="display:flex; gap:8px; flex-wrap:wrap;">
            <button type="button" class="btn btn-secondary" onclick="HVDash.go('signals')">Trading Signals</button>
            <button type="button" class="btn btn-secondary" onclick="HVDash.go('terminal')">Web Terminal</button>
            <button type="button" class="btn btn-primary" onclick="HVDash.go('analyzer')">+ Analyze New Chart</button>
          </div>
        </div>

        <!-- 6 FinTech KPI Cards -->
        <div class="fv-kpi-grid">
          <div class="fv-kpi-card" onclick="HVDash.go('history')">
            <div class="fv-kpi-top">
              <span class="hv-micro-label">Total Chart Analyses</span>
              <span class="fv-kpi-icon"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 3v18h18"/><path d="m19 9-5 5-4-4-3 3"/></svg></span>
            </div>
            <div class="fv-kpi-val">${totalAnalyses}</div>
            <div class="fv-kpi-foot">${totalAnalyses ? 'View saved reports' : 'Upload first screenshot'}</div>
          </div>

          <div class="fv-kpi-card" onclick="HVDash.go('journal')">
            <div class="fv-kpi-top">
              <span class="hv-micro-label">Journal Entries</span>
              <span class="fv-kpi-icon"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 19.5v-15A2.5 2.5 0 0 1 6.5 2H20v20H6.5a2.5 2.5 0 0 1 0-5H20"/></svg></span>
            </div>
            <div class="fv-kpi-val">${js.total_trades || 0}</div>
            <div class="fv-kpi-foot">${js.total_trades ? `${js.winning_trades || 0}W / ${js.losing_trades || 0}L logged` : 'No trades logged yet'}</div>
          </div>

          <div class="fv-kpi-card" onclick="HVDash.go('journal')">
            <div class="fv-kpi-top">
              <span class="hv-micro-label">Win Rate</span>
              <span class="fv-kpi-icon"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><path d="m9 12 2 2 4-4"/></svg></span>
            </div>
            <div class="fv-kpi-val">${js.total_trades > 0 ? `${js.win_rate}%` : '&mdash;'}</div>
            <div class="fv-kpi-foot">${js.total_trades > 0 ? `Avg R:R 1:${js.avg_rr}` : 'Calculated after closed trade'}</div>
          </div>

          <div class="fv-kpi-card" onclick="HVDash.go('journal')">
            <div class="fv-kpi-top">
              <span class="hv-micro-label">Net P&amp;L</span>
              <span class="fv-kpi-icon"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="22 7 13.5 15.5 8.5 10.5 2 17"/><polyline points="16 7 22 7 22 13"/></svg></span>
            </div>
            <div class="fv-kpi-val" style="color:${Number(js.net_pnl) > 0 ? 'var(--bullish)' : Number(js.net_pnl) < 0 ? 'var(--bearish)' : 'var(--text-primary)'};">
              ${js.total_trades > 0 ? `${Number(js.net_pnl) >= 0 ? '+' : ''}${js.net_pnl}` : '0'}
            </div>
            <div class="fv-kpi-foot">${js.total_trades > 0 ? `Max DD -${js.max_drawdown}` : 'Realized net journal result'}</div>
          </div>

          <div class="fv-kpi-card" onclick="HVDash.go('watchlist')">
            <div class="fv-kpi-top">
              <span class="hv-micro-label">Active Watchlist</span>
              <span class="fv-kpi-icon"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/></svg></span>
            </div>
            <div class="fv-kpi-val">${watchlist.length}</div>
            <div class="fv-kpi-foot">${watchlist.length ? 'Tracked instruments' : 'Add symbols to track'}</div>
          </div>

          <div class="fv-kpi-card" onclick="HVDash.go('analyzer')">
            <div class="fv-kpi-top">
              <span class="hv-micro-label">AI Analysis Status</span>
              <span class="fv-kpi-icon"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 2v4"/><path d="M12 18v4"/><path d="M4.93 4.93l2.83 2.83"/><path d="M16.24 16.24l2.83 2.83"/><path d="M2 12h4"/><path d="M18 12h4"/></svg></span>
            </div>
            <div class="fv-kpi-val" style="font-size:17px; color:${chartEnt.allowed ? 'var(--bullish)' : 'var(--warning)'};">${HVApi.escapeHtml(chartEnt.allowed ? 'Operational' : chartEnt.status)}</div>
            <div class="fv-kpi-foot">${HVApi.escapeHtml(sys.ai_analysis)} &bull; ${HVApi.escapeHtml(sys.platform_access)}</div>
          </div>
        </div>

        <!-- Quick Actions -->
        <div class="fv-quick-grid">
          <button type="button" class="fv-quick-btn" onclick="HVDash.go('analyzer')">
            <span class="fv-quick-btn-icon"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 3v18h18"/><path d="m19 9-5 5-4-4-3 3"/></svg></span>
            <div><strong style="font-size:12.5px; display:block;">Analyze New Chart</strong><span style="font-size:11px; color:var(--text-muted);">SMC &amp; ICT screenshot scan</span></div>
          </button>
          <button type="button" class="fv-quick-btn" onclick="HVDash.go('assistant')">
            <span class="fv-quick-btn-icon"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M7.9 20A9 9 0 1 0 4 16.1L2 22Z"/></svg></span>
            <div><strong style="font-size:12.5px; display:block;">Open AI Assistant</strong><span style="font-size:11px; color:var(--text-muted);">Context-linked guidance</span></div>
          </button>
          <button type="button" class="fv-quick-btn" onclick="HVDash.go('journal')">
            <span class="fv-quick-btn-icon"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 5v14"/><path d="M5 12h14"/></svg></span>
            <div><strong style="font-size:12.5px; display:block;">Add Journal Entry</strong><span style="font-size:11px; color:var(--text-muted);">Log execution &amp; review</span></div>
          </button>
          <button type="button" class="fv-quick-btn" onclick="HVDash.go('scanner')">
            <span class="fv-quick-btn-icon"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg></span>
            <div><strong style="font-size:12.5px; display:block;">Open Market Scanner</strong><span style="font-size:11px; color:var(--text-muted);">BOS, sweeps &amp; zones</span></div>
          </button>
          <button type="button" class="fv-quick-btn" onclick="HVDash.go('tools')">
            <span class="fv-quick-btn-icon"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect width="16" height="20" x="4" y="2" rx="2"/><line x1="8" x2="16" y1="6" y2="6"/></svg></span>
            <div><strong style="font-size:12.5px; display:block;">Calculate Position Size</strong><span style="font-size:11px; color:var(--text-muted);">Lot size &amp; R:R math</span></div>
          </button>
        </div>

        <!-- Trading Performance Visualizations (100% Real DB Records) -->
        <div class="hv-grid-2" style="margin-bottom:18px;">
          <section class="fv-section-card">
            <div class="fv-card-header">
              <h2 class="fv-card-title">Equity Curve</h2>
              <span class="hv-badge">${js.total_trades > 0 ? `Net ${Number(js.net_pnl) >= 0 ? '+' : ''}${js.net_pnl}` : 'Journal Telemetry'}</span>
            </div>
            ${buildEquitySvg()}
          </section>

          <section class="fv-section-card">
            <div class="fv-card-header">
              <h2 class="fv-card-title">Win / Loss Distribution</h2>
              <span class="hv-badge">${js.total_trades > 0 ? `PF ${js.profit_factor ?? 0}` : 'No Closed Trades'}</span>
            </div>
            ${buildWinLossChart()}
          </section>

          <section class="fv-section-card">
            <div class="fv-card-header">
              <h2 class="fv-card-title">Monthly Performance</h2>
              <span class="hv-badge">Realized P&amp;L</span>
            </div>
            ${buildMonthlyChart()}
          </section>

          <section class="fv-section-card">
            <div class="fv-card-header">
              <h2 class="fv-card-title">Trading Activity (7 Days)</h2>
              <span class="hv-badge">Analyses &amp; Trades</span>
            </div>
            ${buildActivityChart()}
          </section>
        </div>

        <!-- Recent Chart Analyses & Market Watchlist -->
        <div class="hv-grid-asymmetric" style="align-items:start; margin-bottom:18px;">
          <section class="fv-section-card">
            <div class="fv-card-header">
              <h2 class="fv-card-title">Recent Chart Analyses</h2>
              <button type="button" class="btn btn-ghost btn-sm" onclick="HVDash.go('history')">View Full History &rarr;</button>
            </div>
            ${(d.recent_analyses || []).length ? `
              <div class="hv-table-wrap">
                <table class="hv-table">
                  <thead><tr><th>Instrument</th><th>TF</th><th>Date</th><th>Bias</th><th>Status</th><th>Action</th></tr></thead>
                  <tbody>
                    ${d.recent_analyses.map(a => {
                      const bStr = String(a.market_bias || 'NEUTRAL');
                      return `
                        <tr class="hv-clickable-row" onclick="HVDash.openHistoryDetail('${HVApi.escapeHtml(a.uuid)}', false, 'overview')">
                          <td><strong>${HVApi.escapeHtml(a.instrument)}</strong><div style="font-size:11px; color:var(--text-muted);">${HVApi.escapeHtml(a.market_code)}</div></td>
                          <td><span class="hv-badge">${HVApi.escapeHtml(a.timeframe)}</span></td>
                          <td class="tabular-nums" style="font-size:12px;">${HVApi.escapeHtml(String(a.created_at || '').slice(0, 16))}</td>
                          <td><span class="hv-badge ${bStr.toUpperCase().includes('BULL') ? 'hv-badge-bullish' : bStr.toUpperCase().includes('BEAR') ? 'hv-badge-bearish' : ''}">${HVApi.escapeHtml(bStr)}</span></td>
                          <td><span class="hv-badge">${HVApi.escapeHtml(a.status)}</span></td>
                          <td><button type="button" class="btn btn-secondary btn-sm">View Report</button></td>
                        </tr>`;
                    }).join('')}
                  </tbody>
                </table>
              </div>
            ` : `<div class="fv-empty-state">No chart analyses saved yet.<br/><button type="button" class="btn btn-primary btn-sm" style="margin-top:10px;" onclick="HVDash.go('analyzer')">Analyze First Chart</button></div>`}
          </section>

          <div style="display:flex; flex-direction:column; gap:18px;">
            <section class="fv-section-card">
              <div class="fv-card-header">
                <h2 class="fv-card-title">Market Watchlist</h2>
                <button type="button" class="btn btn-ghost btn-sm" onclick="HVDash.go('watchlist')">Manage &rarr;</button>
              </div>
              ${watchlist.length ? `
                <div class="hv-table-wrap">
                  <table class="hv-table">
                    <thead><tr><th>Symbol</th><th>Price</th><th>Change</th></tr></thead>
                    <tbody>
                      ${watchlist.slice(0, 6).map(w => {
                        const norm = String(w.instrument).toUpperCase().replace(/[^A-Z0-9]/g, '');
                        const q = quotesMap[norm] || null;
                        const chg = q && q.percent_change !== null ? Number(q.percent_change) : null;
                        return `
                          <tr>
                            <td><strong>${HVApi.escapeHtml(w.instrument)}</strong><div style="font-size:11px; color:var(--text-muted);">${HVApi.escapeHtml(w.market_code)}</div></td>
                            <td class="tabular-nums">${q && q.price !== null ? q.price : '<span style="color:var(--text-muted); font-size:11.5px;">Feed Pending</span>'}</td>
                            <td class="tabular-nums">${chg !== null ? `<span class="hv-badge ${chg >= 0 ? 'hv-badge-bullish' : 'hv-badge-bearish'}">${chg >= 0 ? '+' : ''}${chg}%</span>` : '<span style="color:var(--text-muted); font-size:11.5px;">&mdash;</span>'}</td>
                          </tr>`;
                      }).join('')}
                    </tbody>
                  </table>
                </div>
              ` : `<div class="fv-empty-state">No symbols in watchlist.<br/><button type="button" class="btn btn-secondary btn-sm" style="margin-top:8px;" onclick="HVDash.go('watchlist')">Add Instruments</button></div>`}
            </section>

            <section class="fv-section-card">
              <div class="fv-card-header">
                <h2 class="fv-card-title">Learning &amp; System Health</h2>
                <button type="button" class="btn btn-ghost btn-sm" onclick="HVDash.go('academy')">Academy &rarr;</button>
              </div>
              <div style="margin-bottom:12px;">
                <div class="hv-flex-between" style="font-size:12px; color:var(--text-secondary); margin-bottom:5px;">
                  <span>Academy Progress</span>
                  <strong class="tabular-nums">${acad.completed_lessons} / ${acad.total_lessons} (${acadPct}%)</strong>
                </div>
                <div class="hv-bar-track"><div class="hv-bar-fill bullish" style="width:${acadPct}%;"></div></div>
              </div>
              <div class="hv-grid-2" style="gap:8px; font-size:12px;">
                <div style="padding:7px 10px; border:1px solid var(--border-subtle); border-radius:6px; background:var(--bg-canvas);"><span style="color:var(--text-muted);">Database:</span> <strong style="color:var(--bullish);">${HVApi.escapeHtml(sys.database)}</strong></div>
                <div style="padding:7px 10px; border:1px solid var(--border-subtle); border-radius:6px; background:var(--bg-canvas);"><span style="color:var(--text-muted);">AI Engine:</span> <strong>${HVApi.escapeHtml(sys.ai_analysis)}</strong></div>
                <div style="padding:7px 10px; border:1px solid var(--border-subtle); border-radius:6px; background:var(--bg-canvas);"><span style="color:var(--text-muted);">Quotes Feed:</span> <strong>${HVApi.escapeHtml(sys.market_feed)}</strong></div>
                <div style="padding:7px 10px; border:1px solid var(--border-subtle); border-radius:6px; background:var(--bg-canvas);"><span style="color:var(--text-muted);">Signals Published:</span> <strong class="tabular-nums">${d.published_signals_count ?? 0}</strong></div>
              </div>
            </section>
          </div>
        </div>
      `;
    } catch (e) {
      main.innerHTML = `<div class="hv-card hv-banner-error">${HVApi.escapeHtml(e.message)}</div>`;
    }
  },

  // 2. CHART INTELLIGENCE (Full-Width Stacked Input Card + Full-Width Analysis Output Below)
  renderAnalyzer() {
    const main = document.getElementById('dash-main');
    const markets = this.state.tradingConfig.markets || [];
    const tfs = this.state.tradingConfig.timeframes || [];
    const maxMb = Number(this.state.tradingConfig.max_upload_mb || 8);
    const maxBytes = Number(this.state.tradingConfig.max_upload_bytes || 8388608);

    main.innerHTML = `
      <div class="hv-flex-between" style="margin-bottom:14px; flex-wrap:wrap; gap:10px;">
        <div>
          <h1 style="margin:0 0 4px; font-size:24px;">Chart Intelligence</h1>
          <p style="color:var(--text-secondary); margin:0; font-size:13.5px;">Upload PNG, JPG, JPEG, or WEBP chart screenshots for rule-based SMC/ICT market structure, Order Blocks, FVG, Liquidity, and chart-supported trade setups.</p>
        </div>
        <button type="button" class="btn btn-secondary btn-sm" onclick="HVDash.go('history')">Saved Reports</button>
      </div>
      ${this.renderEntitlementBanner('ai_chart_analysis')}

      <!-- Dedicated Live Market Chart Section (Official Free TradingView Advanced Chart Widget) -->
      ${this.renderTradingViewSection({
        prefix: 'tv',
        subtitle: 'Search any symbol, choose any custom interval, apply indicators, or open fullscreen directly below.',
        defaultSymbol: this.state.tvSelections?.tv?.symbol || (markets[0]?.instruments?.[0] || 'EURUSD'),
        defaultTf: this.state.tvSelections?.tv?.tf || this.getPreferredDefaultTimeframe('1H'),
        footerNote: 'Interactive chart powered by official free TradingView widget &bull; Syncs with your selected instrument &amp; timeframe.',
      })}

      <div class="hv-card" style="margin-bottom:20px;">
        <div class="hv-micro-label" style="margin-bottom:14px;">Chart Input &amp; Analysis Parameters</div>
        <form id="chart-analyze-form" style="display:flex; flex-direction:column; gap:14px;">
          <div class="hv-grid-3">
            <div class="hv-field">
              <label class="hv-micro-label" for="an-market">Market</label>
              <select id="an-market" class="hv-select">
                ${markets.map(m => `<option value="${HVApi.escapeHtml(m.market_code)}">${HVApi.escapeHtml(m.market_name)}</option>`).join('')}
              </select>
            </div>
            <div class="hv-field">
              <label class="hv-micro-label" for="an-instrument">Instrument / Symbol</label>
              <input id="an-instrument" list="an-instrument-list" class="hv-input" placeholder="e.g. EURUSD, XAUUSD, BTCUSD, NIFTY" required />
              <datalist id="an-instrument-list"></datalist>
            </div>
            <div class="hv-field">
              <div class="hv-flex-between" style="gap:6px;">
                <label class="hv-micro-label" for="an-tf">Timeframe</label>
                <button type="button" id="an-set-def-tf" class="btn btn-ghost btn-sm" style="padding:1px 6px; font-size:11px;">Set Default</button>
              </div>
              <select id="an-tf" class="hv-select">
                ${this.buildTimeframeOptionsHtml(this.state.tvSelections?.tv?.tf || this.getPreferredDefaultTimeframe('1H'))}
              </select>
            </div>
          </div>

          <div class="hv-grid-3">
            <div class="hv-field">
              <label class="hv-micro-label" for="an-platform">Chart Platform</label>
              <select id="an-platform" class="hv-select">
                <option>TradingView</option><option>MetaTrader 4</option><option>MetaTrader 5</option><option>Other Broker Chart</option>
              </select>
            </div>
            <div class="hv-field">
              <label class="hv-micro-label" for="an-depth">Analysis Depth</label>
              <select id="an-depth" class="hv-select">
                <option value="institutional">Institutional</option><option value="advanced">Advanced</option><option value="basic">Basic</option>
              </select>
            </div>
            <div class="hv-field">
              <label class="hv-micro-label" for="an-question">Optional Question</label>
              <input id="an-question" class="hv-input" maxlength="500" placeholder="e.g. Is this bullish Order Block valid after sweep?" />
            </div>
          </div>

          <div id="an-dropzone" class="hv-dropzone" onclick="document.getElementById('an-file').click()">
            <input id="an-file" type="file" accept="image/png,image/jpeg,image/webp" style="display:none;" required />
            <div id="an-file-label" style="font-weight:600;">Click or Drop Chart Screenshot (PNG, JPG, JPEG, WEBP &bull; Max ${maxMb}MB)</div>
            <div id="an-file-meta" style="font-size:12px; color:var(--text-muted); margin-top:4px;">Ensure candles, price scale, and swing structures are crisp and clearly visible</div>
          </div>

          <div id="an-preview-wrap" style="display:none; padding:12px; background:var(--bg-canvas); border:1px solid var(--border-subtle); border-radius:var(--radius-sm);">
            <div class="hv-flex-between" style="margin-bottom:8px;">
              <span class="hv-micro-label">Uploaded Chart Preview (Click Image to Enlarge)</span>
              <div style="display:flex; gap:6px;">
                <button type="button" id="an-replace-img" class="btn btn-secondary btn-sm">Replace Image</button>
                <button type="button" id="an-clear-img" class="btn btn-ghost btn-sm">Clear Image</button>
              </div>
            </div>
            <img id="an-preview" alt="Chart Screenshot Preview" style="max-height:320px; width:100%; object-fit:contain; border-radius:6px; cursor:zoom-in; background:#050506;" />
          </div>

          <div style="display:flex; justify-content:flex-end;">
            <button type="submit" id="an-submit" class="btn btn-primary btn-lg" style="min-width:220px;">Analyze Chart</button>
          </div>
        </form>
      </div>

      <div id="an-result-panel"></div>
    `;

    const mSel = document.getElementById('an-market');
    const iInput = document.getElementById('an-instrument');
    const tfSel = document.getElementById('an-tf');
    const iList = document.getElementById('an-instrument-list');
    const savedAn = this.state.tvSelections?.tv || {};
    if (savedAn.market && markets.some(m => m.market_code === savedAn.market)) {
      mSel.value = savedAn.market;
    }
    const syncInstruments = (preserveCurrent = false) => {
      const m = markets.find(x => x.market_code === mSel.value);
      const list = m && Array.isArray(m.instruments) && m.instruments.length ? m.instruments : ['EURUSD'];
      iList.innerHTML = list.map(inst => `<option value="${HVApi.escapeHtml(inst)}"></option>`).join('');
      if (!preserveCurrent || !iInput.value.trim()) {
        iInput.value = (preserveCurrent && savedAn.symbol) ? savedAn.symbol : list[0];
      }
    };
    syncInstruments(Boolean(savedAn.symbol));
    const tvCtrl = this.bindTradingViewSection({
      prefix: 'tv',
      instrumentInput: iInput,
      timeframeSelect: tfSel,
      syncExternalTfSelect: true,
      defaultSymbol: savedAn.symbol || iInput.value || 'EURUSD',
      defaultTf: savedAn.tf || tfSel.value || this.getPreferredDefaultTimeframe('1H'),
    });
    document.getElementById('an-set-def-tf')?.addEventListener('click', () => {
      this.setPreferredDefaultTimeframe(tfSel.value);
    });
    mSel.addEventListener('change', () => {
      syncInstruments(false);
      this.state.tvSelections.tv = { ...(this.state.tvSelections.tv || {}), market: mSel.value, symbol: iInput.value, tf: tfSel.value };
      tvCtrl.refreshChart(iInput.value, tfSel.value);
    });

    const fileInput = document.getElementById('an-file');
    const previewWrap = document.getElementById('an-preview-wrap');
    const previewImg = document.getElementById('an-preview');
    let previewUrl = '';

    const clearSelectedPreview = () => {
      if (previewUrl) {
        URL.revokeObjectURL(previewUrl);
        previewUrl = '';
      }
      fileInput.value = '';
      previewImg.removeAttribute('src');
      previewWrap.style.display = 'none';
      document.getElementById('an-file-label').textContent = `Click or Drop Chart Screenshot (PNG, JPG, JPEG, WEBP \u2022 Max ${maxMb}MB)`;
      document.getElementById('an-file-meta').textContent = 'Ensure candles, price scale, and swing structures are crisp and clearly visible';
    };

    const setSelectedPreview = (file) => {
      if (!file) return;
      if (!['image/png', 'image/jpeg', 'image/webp'].includes(file.type)) {
        HVApi.toast('Unsupported image format. Upload PNG, JPG, JPEG, or WEBP.', 'error');
        clearSelectedPreview();
        return;
      }
      if (file.size > maxBytes) {
        HVApi.toast(`Screenshot exceeds ${maxMb}MB server limit.`, 'error');
        clearSelectedPreview();
        return;
      }
      if (previewUrl) URL.revokeObjectURL(previewUrl);
      previewUrl = URL.createObjectURL(file);
      document.getElementById('an-file-label').textContent = file.name;
      document.getElementById('an-file-meta').textContent = `${(file.size / 1024).toFixed(1)} KB \u2022 Ready for AI analysis`;
      previewImg.src = previewUrl;
      previewWrap.style.display = 'block';
    };

    previewImg.addEventListener('click', () => {
      if (previewImg.src) this.openImageModal(previewImg.src, `${iInput.value || 'Chart'} Screenshot Preview`);
    });
    previewImg.addEventListener('error', () => {
      HVApi.toast('Unable to preview selected image file.', 'error');
      clearSelectedPreview();
    });
    document.getElementById('an-replace-img').addEventListener('click', () => fileInput.click());
    document.getElementById('an-clear-img').addEventListener('click', clearSelectedPreview);
    fileInput.addEventListener('change', (e) => setSelectedPreview(e.target.files[0]));

    const dropzone = document.getElementById('an-dropzone');
    dropzone.addEventListener('dragover', (e) => { e.preventDefault(); dropzone.style.borderColor = 'var(--text-primary)'; });
    dropzone.addEventListener('dragleave', () => { dropzone.style.borderColor = ''; });
    dropzone.addEventListener('drop', (e) => {
      e.preventDefault();
      dropzone.style.borderColor = '';
      const f = e.dataTransfer?.files?.[0];
      if (f) {
        const dt = new DataTransfer();
        dt.items.add(f);
        fileInput.files = dt.files;
        setSelectedPreview(f);
      }
    });

    document.getElementById('chart-analyze-form').addEventListener('submit', async (e) => {
      e.preventDefault();
      const btn = document.getElementById('an-submit');
      const resultPanel = document.getElementById('an-result-panel');
      const file = fileInput.files[0];
      if (!file) { HVApi.toast('Please select a chart image.', 'error'); return; }

      btn.disabled = true;
      btn.textContent = 'Analyzing Chart...';
      resultPanel.innerHTML = `
        <div class="fv-section-card">
          <div class="hv-flex-between" style="margin-bottom:10px;">
            <strong style="font-size:14px;">Chart Intelligence Processing</strong>
            <span class="hv-badge hv-badge-info">Vision Engine Active</span>
          </div>
          <div class="fv-step-loader" id="an-step-loader">
            <div class="fv-step-pill active" data-step="0"><span>1.</span><span>Validating Image</span></div>
            <div class="fv-step-pill" data-step="1"><span>2.</span><span>Market Structure</span></div>
            <div class="fv-step-pill" data-step="2"><span>3.</span><span>Zones &amp; Liquidity</span></div>
            <div class="fv-step-pill" data-step="3"><span>4.</span><span>Compiling Report</span></div>
          </div>
        </div>`;
      let stepIdx = 0;
      const stepTimer = setInterval(() => {
        const pills = document.querySelectorAll('#an-step-loader .fv-step-pill');
        if (!pills.length) { clearInterval(stepTimer); return; }
        pills.forEach((p, i) => {
          p.classList.toggle('done', i < stepIdx);
          p.classList.toggle('active', i === stepIdx);
        });
        if (stepIdx < 3) stepIdx++;
      }, 1400);
      try {
        const fd = new FormData();
        fd.append('chart_image', file);
        fd.append('market_code', mSel.value);
        fd.append('instrument', iInput.value.trim());
        fd.append('timeframe', document.getElementById('an-tf').value);
        fd.append('chart_platform', document.getElementById('an-platform').value);
        fd.append('analysis_depth', document.getElementById('an-depth').value);
        fd.append('user_question', document.getElementById('an-question').value.trim());

        const res = await HVApi.post('ai/analyze-chart', fd);
        clearInterval(stepTimer);
        this.state.activeReport = res.data;
        await this.refreshEntitlements();
        this.renderAnalysisReport(res.data, resultPanel);
        resultPanel.scrollIntoView({ behavior: 'smooth', block: 'start' });
        HVApi.toast(res.message, 'success');
      } catch (err) {
        clearInterval(stepTimer);
        HVApi.toast(err.message, 'error');
        resultPanel.innerHTML = `<div class="hv-card hv-banner-error">${HVApi.escapeHtml(err.message)}</div>`;
      } finally {
        clearInterval(stepTimer);
        btn.disabled = false;
        btn.textContent = 'Analyze Chart';
      }
    });
  },

  resolveTradingViewSymbol(rawSymbol) {
    const clean = String(rawSymbol || 'BTCUSD').trim().toUpperCase();
    if (clean.includes(':')) return clean;
    const map = {
      BTCUSD: 'BITSTAMP:BTCUSD',
      BTCUSDT: 'BINANCE:BTCUSDT',
      ETHUSD: 'BITSTAMP:ETHUSD',
      ETHUSDT: 'BINANCE:ETHUSDT',
      SOLUSDT: 'BINANCE:SOLUSDT',
      XAUUSD: 'OANDA:XAUUSD',
      GOLD: 'OANDA:XAUUSD',
      XAGUSD: 'OANDA:XAGUSD',
      EURUSD: 'FX:EURUSD',
      GBPUSD: 'FX:GBPUSD',
      USDJPY: 'FX:USDJPY',
      GBPJPY: 'FX:GBPJPY',
      AUDUSD: 'FX:AUDUSD',
      USDCAD: 'FX:USDCAD',
      USDCHF: 'FX:USDCHF',
      NIFTY: 'NSE:NIFTY',
      'NIFTY 50': 'NSE:NIFTY',
      BANKNIFTY: 'NSE:BANKNIFTY',
      'BANK NIFTY': 'NSE:BANKNIFTY',
      SENSEX: 'BSE:SENSEX',
      US30: 'TVC:DJI',
      NAS100: 'NASDAQ:NDX',
      SPX500: 'SP:SPX',
    };
    return map[clean] || clean.replace(/\s+/g, '');
  },

  resolveTradingViewInterval(tfCode) {
    const map = {
      '1M': '1',
      '3M': '3',
      '5M': '5',
      '15M': '15',
      '30M': '30',
      '45M': '45',
      '1H': '60',
      '2H': '120',
      '4H': '240',
      '6H': '360',
      '8H': '480',
      '12H': '720',
      D1: 'D',
      '1D': 'D',
      W1: 'W',
      '1W': 'W',
      MN: 'M',
      '1MN': 'M',
    };
    return map[String(tfCode || '1H').toUpperCase()] || '60';
  },

  renderTradingViewSection(opts = {}) {
    const prefix = opts.prefix || 'tv';
    const subtitle = opts.subtitle || 'Search any symbol, choose any custom timeframe, apply indicators, use drawing tools, or open fullscreen directly below.';
    const saved = this.state.tvSelections?.[prefix] || {};
    const defaultSymbol = saved.symbol || opts.defaultSymbol || 'BTCUSD';
    const defaultTf = saved.tf || opts.defaultTf || this.getPreferredDefaultTimeframe('1H');
    const footerNote = opts.footerNote || 'Interactive chart powered by official free TradingView widget &bull; Syncs with your selected instrument &amp; timeframe.';
    const symbols = ['BTCUSD', 'ETHUSD', 'XAUUSD', 'EURUSD', 'NIFTY 50'];

    return `
      <section class="fv-section-card" id="${prefix}-section-card" style="margin-bottom:20px;">
        <div class="fv-card-header" style="margin-bottom:10px;">
          <div>
            <h2 class="fv-card-title">Live Market Chart</h2>
            <div style="font-size:12px; color:var(--text-muted); margin-top:2px;">${subtitle}</div>
          </div>
          <div style="display:flex; gap:6px; flex-wrap:wrap; align-items:center;">
            <button type="button" id="${prefix}-fullscreen-btn" class="btn btn-secondary btn-sm" title="Fullscreen Live Chart">Fullscreen</button>
            <button type="button" id="${prefix}-toggle-btn" class="btn btn-ghost btn-sm">Hide Chart</button>
          </div>
        </div>
        <div style="display:flex; gap:10px; flex-wrap:wrap; align-items:center; justify-content:space-between; margin-bottom:10px; padding:8px 10px; background:var(--bg-canvas); border:1px solid var(--border-subtle); border-radius:6px;">
          <div style="display:flex; gap:6px; flex-wrap:wrap; align-items:center;">
            <span class="hv-micro-label" style="margin:0 4px 0 0;">Instrument:</span>
            ${symbols.map(sym => `
              <button type="button" class="fv-tv-chip ${sym === defaultSymbol ? 'active' : ''}" data-tv-sym="${sym}">${sym}</button>
            `).join('')}
          </div>
          <div style="display:flex; gap:8px; flex-wrap:wrap; align-items:center;">
            <label class="hv-micro-label" for="${prefix}-tf-select" style="margin:0;">Timeframe:</label>
            <select id="${prefix}-tf-select" class="hv-select" style="width:170px; padding:5px 8px; font-size:12.5px;">
              ${this.buildTimeframeOptionsHtml(defaultTf)}
            </select>
            <span id="${prefix}-tf-pill" class="hv-badge hv-badge-info" style="font-size:11.5px;">Active: ${HVApi.escapeHtml(this.formatTimeframeDisplay(defaultTf))}</span>
            <button type="button" id="${prefix}-tf-default-btn" class="btn btn-ghost btn-sm" style="font-size:11px; padding:4px 8px;" title="Save as default timeframe">Set Default</button>
          </div>
        </div>
        <div id="${prefix}-chart-body">
          <div id="${prefix}-chart-mount" class="fv-tv-wrap"></div>
          <div style="display:flex; justify-content:space-between; flex-wrap:wrap; gap:8px; margin-top:8px; font-size:11px; color:var(--text-muted);">
            <span>${footerNote}</span>
            <a id="${prefix}-ext-link" href="https://www.tradingview.com/chart/" target="_blank" rel="noopener nofollow" style="color:var(--accent);">Open on TradingView &rarr;</a>
          </div>
        </div>
      </section>
    `;
  },

  bindTradingViewSection(opts = {}) {
    const prefix = opts.prefix || 'tv';
    const section = document.getElementById(`${prefix}-section-card`);
    const mountId = `${prefix}-chart-mount`;
    const extLinkId = `${prefix}-ext-link`;
    const iInput = opts.instrumentInput;
    const tfSel = opts.timeframeSelect;
    const widgetTfSel = document.getElementById(`${prefix}-tf-select`);
    const tfPill = document.getElementById(`${prefix}-tf-pill`);
    const saved = this.state.tvSelections?.[prefix] || {};
    let activeSym = saved.symbol || opts.defaultSymbol || 'BTCUSD';
    let activeTf = saved.tf || opts.defaultTf || (widgetTfSel?.value || tfSel?.value || '1H');

    const syncChips = (sym, tf) => {
      const upperSym = String(sym || '').trim().toUpperCase();
      const upperTf = String(tf || '').trim().toUpperCase();
      if (widgetTfSel && widgetTfSel.value !== upperTf) widgetTfSel.value = upperTf;
      if (opts.syncExternalTfSelect && tfSel && tfSel.value !== upperTf) tfSel.value = upperTf;
      if (tfPill) tfPill.textContent = `Active: ${this.formatTimeframeDisplay(upperTf)}`;
      if (!section) return;
      section.querySelectorAll('[data-tv-sym]').forEach(c => c.classList.toggle('active', c.dataset.tvSym === upperSym));
    };

    const refreshChart = (sym, tf) => {
      activeSym = sym || activeSym;
      activeTf = tf || activeTf;
      this.state.tvSelections = this.state.tvSelections || {};
      this.state.tvSelections[prefix] = {
        ...(this.state.tvSelections[prefix] || {}),
        symbol: activeSym,
        tf: activeTf,
      };
      syncChips(activeSym, activeTf);
      this.mountTradingViewChart(activeSym, activeTf, { mountId, extLinkId });
    };

    section?.querySelectorAll('[data-tv-sym]').forEach(chip => {
      chip.addEventListener('click', () => {
        const sym = chip.dataset.tvSym || 'BTCUSD';
        if (iInput) iInput.value = sym;
        refreshChart(sym, activeTf);
      });
    });

    widgetTfSel?.addEventListener('change', () => {
      refreshChart(iInput?.value.trim() || activeSym, widgetTfSel.value);
    });

    document.getElementById(`${prefix}-tf-default-btn`)?.addEventListener('click', () => {
      this.setPreferredDefaultTimeframe(activeTf);
    });

    iInput?.addEventListener('change', () => {
      const val = iInput.value.trim();
      if (val) refreshChart(val, activeTf);
    });

    tfSel?.addEventListener('change', () => {
      refreshChart(iInput?.value.trim() || activeSym, tfSel.value);
    });

    document.getElementById(`${prefix}-toggle-btn`)?.addEventListener('click', () => {
      const body = document.getElementById(`${prefix}-chart-body`);
      const btn = document.getElementById(`${prefix}-toggle-btn`);
      if (!body || !btn) return;
      const hidden = body.style.display === 'none';
      body.style.display = hidden ? 'block' : 'none';
      btn.textContent = hidden ? 'Hide Chart' : 'Show Live Chart';
    });

    document.getElementById(`${prefix}-fullscreen-btn`)?.addEventListener('click', () => {
      const wrap = document.getElementById(mountId);
      if (!wrap) return;
      if (document.fullscreenElement) {
        document.exitFullscreen?.();
      } else if (wrap.requestFullscreen) {
        wrap.requestFullscreen().catch(() => HVApi.toast('Use the fullscreen icon inside the chart toolbar.', 'info'));
      }
    });

    refreshChart(activeSym, activeTf);
    return { refreshChart, syncChips };
  },

  mountTradingViewChart(symbolRaw = 'BTCUSD', timeframeCode = '1H', opts = {}) {
    const mountId = opts.mountId || 'tv-chart-mount';
    const extLinkId = opts.extLinkId || 'tv-ext-link';
    const mount = document.getElementById(mountId);
    if (!mount) return;
    const tvSymbol = this.resolveTradingViewSymbol(symbolRaw);
    const tvInterval = this.resolveTradingViewInterval(timeframeCode);
    const isLight = document.body.classList.contains('hv-dash-light');
    this.state.tvSymbol = symbolRaw;
    this.state.tvTf = timeframeCode;
    this.state.tvMountId = mountId;
    this.state.tvExtLinkId = extLinkId;

    const extLink = document.getElementById(extLinkId);
    if (extLink) {
      extLink.href = `https://www.tradingview.com/chart/?symbol=${encodeURIComponent(tvSymbol)}`;
    }

    const renderKey = `${tvSymbol}|${tvInterval}|${isLight ? 'light' : 'dark'}`;
    if (mount.dataset.tvKey === renderKey && mount.querySelector('iframe')) {
      return;
    }
    mount.dataset.tvKey = renderKey;

    mount.innerHTML = '';
    const wrapper = document.createElement('div');
    wrapper.className = 'tradingview-widget-container';
    wrapper.style.width = '100%';
    wrapper.style.height = '100%';

    const widgetDiv = document.createElement('div');
    widgetDiv.className = 'tradingview-widget-container__widget';
    widgetDiv.style.width = '100%';
    widgetDiv.style.height = '100%';
    wrapper.appendChild(widgetDiv);

    const script = document.createElement('script');
    script.type = 'text/javascript';
    script.src = 'https://s3.tradingview.com/external-embedding/embed-widget-advanced-chart.js';
    script.async = true;
    script.text = JSON.stringify({
      autosize: true,
      symbol: tvSymbol,
      interval: tvInterval,
      timezone: 'Etc/UTC',
      theme: isLight ? 'light' : 'dark',
      style: '1',
      locale: 'en',
      backgroundColor: isLight ? '#ffffff' : '#0b0f18',
      gridColor: isLight ? 'rgba(15, 23, 42, 0.06)' : 'rgba(148, 163, 184, 0.08)',
      withdateranges: true,
      hide_top_toolbar: false,
      hide_side_toolbar: false,
      allow_symbol_change: true,
      save_image: true,
      details: false,
      hotlist: false,
      calendar: false,
      support_host: 'https://www.tradingview.com',
    });
    script.addEventListener('error', () => {
      mount.innerHTML = '<div class="fv-empty-state" style="height:100%; display:flex; align-items:center; justify-content:center;">Unable to load TradingView widget (network or content blocker may have blocked s3.tradingview.com). You can still upload and analyze chart screenshots below.</div>';
    });

    wrapper.appendChild(script);
    mount.appendChild(wrapper);
  },

  async reanalyzeSavedReport(uuid, container, opts = {}) {
    if (!uuid || !container) return;
    if (!window.confirm('Run a fresh AI analysis on this chart screenshot? This creates a new saved report and keeps the original report unchanged.')) {
      return;
    }
    try {
      HVApi.toast('Running fresh analysis on saved chart...', 'info');
      const res = await HVApi.post(`ai/analyses/${uuid}/reanalyze`, {});
      await this.refreshEntitlements();
      this.renderAnalysisReport(res.data, container, {
        ...opts,
        onDelete: () => this.deleteAnalysis(res.data.analysis_uuid, opts.onlyBookmarks || false, opts.returnTo || 'history'),
      });
      HVApi.toast(res.message, 'success');
    } catch (err) {
      HVApi.toast(err.message, 'error');
    }
  },

  renderAnalysisReport(data, container, opts = {}) {
    const rep = data.report || {};
    const concepts = rep.concepts || {};
    const conceptRows = Object.values(concepts);
    const activeKeys = new Set((rep.annotations || []).map(a => a.concept_key));
    const fallback = 'Not Identifiable from the uploaded chart.';
    const bias = String(rep.market_bias || fallback);
    const trend = String(rep.market_trend || fallback);
    const instLabel = data.instrument || rep.meta?.instrument || 'Chart';
    const marketLabel = data.market_code || rep.meta?.market_code || '';
    const tfLabel = data.timeframe || rep.meta?.timeframe || '';
    const platformLabel = data.chart_platform || rep.meta?.chart_platform || '';
    const depthLabel = data.analysis_depth || rep.meta?.analysis_depth || '';
    const dateLabel = data.created_at || '';
    const userQ = data.user_question || rep.user_question || '';

    const findConcept = (...keys) => keys.map(k => concepts[k]).find(c => c && this.isIdentifiable(c.finding));
    const bosItem = findConcept('bos');
    const chochItem = findConcept('choch', 'mss');
    const hasBosChoch = Boolean(bosItem || chochItem);

    const obItems = ['ob', 'breaker', 'mitigation']
      .map(k => concepts[k])
      .filter(c => c && this.isIdentifiable(c.finding));
    const fvgItems = ['fvg', 'ifvg', 'volume_imbalance']
      .map(k => concepts[k])
      .filter(c => c && this.isIdentifiable(c.finding));

    const zoneRows = [];
    for (const z of (Array.isArray(rep.key_zones) ? rep.key_zones : [])) {
      if (this.isIdentifiable(z.price_or_region) || this.isIdentifiable(z.rationale)) {
        zoneRows.push({
          category: z.zone_type || 'Key Zone',
          level: z.price_or_region || '—',
          details: z.rationale || '',
        });
      }
    }
    for (const [key, label] of [
      ['sr', 'Support & Resistance'],
      ['supply_demand', 'Supply & Demand'],
      ['equilibrium', 'Premium / Discount / Equilibrium'],
      ['ote', 'Optimal Trade Entry (OTE)'],
    ]) {
      if (concepts[key] && this.isIdentifiable(concepts[key].finding)) {
        zoneRows.push({
          category: label,
          level: concepts[key].short_code || key.toUpperCase(),
          details: concepts[key].finding,
        });
      }
    }
    const pois = Array.isArray(rep.points_of_interest) ? rep.points_of_interest.filter(p => this.isIdentifiable(p)) : [];

    const liqObj = rep.liquidity_analysis || {};
    const bslVal = this.isIdentifiable(liqObj.buy_side_liquidity) ? liqObj.buy_side_liquidity : (findConcept('bsl')?.finding || '');
    const sslVal = this.isIdentifiable(liqObj.sell_side_liquidity) ? liqObj.sell_side_liquidity : (findConcept('ssl')?.finding || '');
    const sweepVal = this.isIdentifiable(liqObj.liquidity_sweeps) ? liqObj.liquidity_sweeps : (findConcept('liquidity_sweeps', 'inducement', 'eqh', 'eql')?.finding || '');
    const ieLiqVal = this.isIdentifiable(liqObj.internal_external_liquidity) ? liqObj.internal_external_liquidity : (findConcept('irl', 'erl')?.finding || '');
    const hasLiquidity = Boolean(bslVal || sslVal || sweepVal || ieLiqVal);

    const hasTradeSetup = this.isIdentifiable(rep.trade_direction) || this.isIdentifiable(rep.setup_notes);
    const hasLevels = this.isIdentifiable(rep.possible_entry) || this.isIdentifiable(rep.stop_loss) || this.isIdentifiable(rep.take_profit);
    const hasRR = this.isIdentifiable(rep.risk_reward);

    let threadUuid = data.assistant_thread_uuid || '';
    const existingFollowUps = Array.isArray(data.follow_up_messages) ? data.follow_up_messages : [];

    container.innerHTML = `
      <div class="fv-section-card" style="margin-bottom:16px;">
        <div class="hv-flex-between" style="flex-wrap:wrap; gap:10px; margin-bottom:12px;">
          <div style="display:flex; gap:8px; flex-wrap:wrap; align-items:center;">
            ${opts.onBack ? `<button type="button" id="rep-back-btn" class="btn btn-secondary btn-sm">&larr; ${HVApi.escapeHtml(opts.backLabel || 'Back to Analysis History')}</button>` : ''}
            <div>
              <h2 style="margin:0; font-size:19px;">${HVApi.escapeHtml(instLabel)} ${tfLabel ? `<span class="hv-badge">${HVApi.escapeHtml(tfLabel)}</span>` : ''}</h2>
              <div style="font-size:12px; color:var(--text-muted); margin-top:2px;">
                ${[marketLabel, platformLabel, depthLabel ? `Depth: ${depthLabel}` : '', dateLabel].filter(Boolean).map(x => HVApi.escapeHtml(x)).join(' &bull; ')}
              </div>
            </div>
          </div>
          <div style="display:flex; gap:6px; flex-wrap:wrap;">
            ${data.image_url ? `<button type="button" id="rep-open-img-btn" class="btn btn-secondary btn-sm">Enlarge Chart</button>` : ''}
            ${data.analysis_uuid ? `<button type="button" id="rep-reanalyze-btn" class="btn btn-secondary btn-sm">Re-Analyze</button>` : ''}
            <button type="button" class="btn btn-secondary btn-sm" id="copy-report-btn">Copy Summary</button>
            <button type="button" class="btn btn-secondary btn-sm" id="dl-report-btn">Export JSON</button>
            <button type="button" class="btn btn-primary btn-sm" onclick="HVDash.askAssistantAbout('${HVApi.escapeHtml(data.analysis_uuid)}')">Ask Assistant</button>
            ${opts.onDelete ? `<button type="button" class="btn btn-danger btn-sm" id="del-report-btn">Delete</button>` : ''}
          </div>
        </div>

        ${rep.quality_note ? `<div class="hv-banner ${rep.image_quality === 'insufficient' ? 'hv-banner-error' : ''}" style="margin-bottom:12px; font-size:12.5px;"><span><strong>Image Quality (${HVApi.escapeHtml(rep.image_quality || 'clear')}):</strong> ${HVApi.escapeHtml(rep.quality_note)}</span></div>` : ''}

        <div id="ann-stage-wrap" style="margin-bottom:10px;"></div>
        <div id="ann-layer-toggles" style="display:flex; gap:6px; flex-wrap:wrap;"></div>
      </div>

      <div class="hv-report-stack">
        <!-- 1. Market Overview -->
        <section class="fv-section-card">
          <div class="fv-card-header">
            <h3 class="fv-card-title">1. Market Overview</h3>
            <div style="display:flex; gap:6px; flex-wrap:wrap;">
              <span class="hv-badge ${bias.toUpperCase().includes('BULL') ? 'hv-badge-bullish' : bias.toUpperCase().includes('BEAR') ? 'hv-badge-bearish' : ''}">${HVApi.escapeHtml(bias)}</span>
              ${this.isIdentifiable(rep.confidence) ? `<span class="hv-badge hv-badge-info">Confidence: ${HVApi.escapeHtml(rep.confidence)}</span>` : ''}
            </div>
          </div>
          <div class="hv-grid-4" style="gap:12px;">
            <div><div class="hv-micro-label">Instrument</div><div style="font-weight:600; margin-top:3px;">${HVApi.escapeHtml(instLabel)}${marketLabel ? ` (${HVApi.escapeHtml(marketLabel)})` : ''}</div></div>
            <div><div class="hv-micro-label">Timeframe</div><div style="font-weight:600; margin-top:3px;">${HVApi.escapeHtml(tfLabel || '&mdash;')}</div></div>
            <div><div class="hv-micro-label">Directional Bias</div><div style="font-weight:600; margin-top:3px;">${HVApi.escapeHtml(bias)}</div></div>
            <div><div class="hv-micro-label">Analysis Date</div><div class="tabular-nums" style="font-size:12.5px; margin-top:3px;">${HVApi.escapeHtml(dateLabel || 'Just now')}</div></div>
          </div>
          ${userQ ? `
            <div style="margin-top:12px; padding:10px 12px; background:var(--bg-canvas); border:1px solid var(--border-subtle); border-radius:var(--radius-sm);">
              <div class="hv-micro-label">Your Question</div>
              <div style="font-size:13px; margin:4px 0 6px;">${HVApi.escapeHtml(userQ)}</div>
              ${this.isIdentifiable(rep.question_answer) ? `<div class="hv-micro-label">AI Answer</div><div style="font-size:13px; color:var(--text-secondary); margin-top:3px;">${HVApi.escapeHtml(rep.question_answer)}</div>` : ''}
            </div>
          ` : ''}
        </section>

        <!-- 2. Trend & Market Structure -->
        <section class="fv-section-card">
          <div class="fv-card-header"><h3 class="fv-card-title">2. Trend &amp; Market Structure</h3></div>
          <div class="hv-grid-2" style="gap:12px; margin-bottom:10px;">
            <div><div class="hv-micro-label">Overall Trend</div><div style="font-weight:600; margin-top:3px;">${HVApi.escapeHtml(trend)}</div></div>
            ${this.isIdentifiable(rep.hh_hl_lh_ll) ? `<div><div class="hv-micro-label">Swing Progression (HH / HL / LH / LL)</div><div style="margin-top:3px; font-size:13px;">${HVApi.escapeHtml(rep.hh_hl_lh_ll)}</div></div>` : ''}
          </div>
          <p style="margin:0 0 8px; font-size:13.5px; line-height:1.6;">${HVApi.escapeHtml(rep.market_structure_summary || fallback)}</p>
          ${this.isIdentifiable(rep.candlestick_observations) ? `<div style="font-size:12.5px; color:var(--text-secondary);"><strong>Candlestick Behavior:</strong> ${HVApi.escapeHtml(rep.candlestick_observations)}</div>` : ''}
        </section>

        <!-- 3. BOS / CHoCH -->
        ${hasBosChoch ? `
          <section class="fv-section-card">
            <div class="fv-card-header"><h3 class="fv-card-title">3. BOS / CHoCH</h3></div>
            <div class="hv-grid-2" style="gap:12px;">
              ${bosItem ? `<div style="padding:11px; background:var(--bg-canvas); border:1px solid var(--border-subtle); border-radius:6px;"><div class="hv-micro-label">Break of Structure (BOS)</div><div style="font-size:13px; margin-top:4px;">${HVApi.escapeHtml(bosItem.finding)}</div></div>` : ''}
              ${chochItem ? `<div style="padding:11px; background:var(--bg-canvas); border:1px solid var(--border-subtle); border-radius:6px;"><div class="hv-micro-label">${HVApi.escapeHtml(chochItem.name)}</div><div style="font-size:13px; margin-top:4px;">${HVApi.escapeHtml(chochItem.finding)}</div></div>` : ''}
            </div>
          </section>
        ` : ''}

        <!-- 4. Order Blocks -->
        ${obItems.length ? `
          <section class="fv-section-card">
            <div class="fv-card-header"><h3 class="fv-card-title">4. Order Blocks</h3></div>
            <div class="hv-grid-2" style="gap:12px;">
              ${obItems.map(c => `<div style="padding:11px; background:var(--bg-canvas); border:1px solid var(--border-subtle); border-radius:6px;"><div class="hv-micro-label">${HVApi.escapeHtml(c.name)} (${HVApi.escapeHtml(c.short_code)})</div><div style="font-size:13px; margin-top:4px;">${HVApi.escapeHtml(c.finding)}</div></div>`).join('')}
            </div>
          </section>
        ` : ''}

        <!-- 5. Fair Value Gaps -->
        ${fvgItems.length ? `
          <section class="fv-section-card">
            <div class="fv-card-header"><h3 class="fv-card-title">5. Fair Value Gaps</h3></div>
            <div class="hv-grid-2" style="gap:12px;">
              ${fvgItems.map(c => `<div style="padding:11px; background:var(--bg-canvas); border:1px solid var(--border-subtle); border-radius:6px;"><div class="hv-micro-label">${HVApi.escapeHtml(c.name)} (${HVApi.escapeHtml(c.short_code)})</div><div style="font-size:13px; margin-top:4px;">${HVApi.escapeHtml(c.finding)}</div></div>`).join('')}
            </div>
          </section>
        ` : ''}

        <!-- 6. Liquidity Analysis -->
        ${hasLiquidity ? `
          <section class="fv-section-card">
            <div class="fv-card-header"><h3 class="fv-card-title">6. Liquidity Analysis</h3></div>
            <div class="hv-grid-2" style="gap:12px;">
              ${bslVal ? `<div style="padding:11px; background:var(--bg-canvas); border:1px solid var(--border-subtle); border-radius:6px;"><div class="hv-micro-label">Buy-Side Liquidity (BSL)</div><div style="font-size:13px; margin-top:4px;">${HVApi.escapeHtml(bslVal)}</div></div>` : ''}
              ${sslVal ? `<div style="padding:11px; background:var(--bg-canvas); border:1px solid var(--border-subtle); border-radius:6px;"><div class="hv-micro-label">Sell-Side Liquidity (SSL)</div><div style="font-size:13px; margin-top:4px;">${HVApi.escapeHtml(sslVal)}</div></div>` : ''}
              ${sweepVal ? `<div style="padding:11px; background:var(--bg-canvas); border:1px solid var(--border-subtle); border-radius:6px;"><div class="hv-micro-label">Liquidity Sweeps</div><div style="font-size:13px; margin-top:4px;">${HVApi.escapeHtml(sweepVal)}</div></div>` : ''}
              ${ieLiqVal ? `<div style="padding:11px; background:var(--bg-canvas); border:1px solid var(--border-subtle); border-radius:6px;"><div class="hv-micro-label">Internal / External Liquidity</div><div style="font-size:13px; margin-top:4px;">${HVApi.escapeHtml(ieLiqVal)}</div></div>` : ''}
            </div>
          </section>
        ` : ''}

        <!-- 7. Key Price Zones -->
        ${(zoneRows.length || pois.length) ? `
          <section class="fv-section-card">
            <div class="fv-card-header"><h3 class="fv-card-title">7. Key Price Zones</h3></div>
            ${zoneRows.length ? `
              <div class="hv-table-wrap">
                <table class="hv-table">
                  <thead><tr><th>Zone / Concept</th><th>Level / Code</th><th>Chart Observation</th></tr></thead>
                  <tbody>
                    ${zoneRows.map(r => `
                      <tr>
                        <td><strong>${HVApi.escapeHtml(r.category)}</strong></td>
                        <td class="tabular-nums">${HVApi.escapeHtml(r.level)}</td>
                        <td style="color:var(--text-secondary);">${HVApi.escapeHtml(r.details)}</td>
                      </tr>
                    `).join('')}
                  </tbody>
                </table>
              </div>
            ` : ''}
            ${pois.length ? `<div style="margin-top:10px; display:flex; gap:6px; flex-wrap:wrap;">${pois.map(p => `<span class="hv-badge">${HVApi.escapeHtml(p)}</span>`).join('')}</div>` : ''}
          </section>
        ` : ''}

        <!-- 8. Possible Trading Setup -->
        ${hasTradeSetup ? `
          <section class="fv-section-card">
            <div class="fv-card-header">
              <h3 class="fv-card-title">8. Possible Trading Setup</h3>
              ${this.isIdentifiable(rep.trade_direction) ? `<span class="hv-badge ${rep.trade_direction === 'LONG' ? 'hv-badge-bullish' : rep.trade_direction === 'SHORT' ? 'hv-badge-bearish' : ''}">${HVApi.escapeHtml(rep.trade_direction)}</span>` : ''}
            </div>
            ${rep.setup_notes ? `<p style="margin:0; font-size:13px; color:var(--text-secondary);">${HVApi.escapeHtml(rep.setup_notes)}</p>` : '<div style="font-size:13px; color:var(--text-secondary);">Directional setup supported by visible structural evidence.</div>'}
          </section>
        ` : ''}

        <!-- 9. Entry, Stop Loss and Targets -->
        ${hasLevels ? `
          <section class="fv-section-card">
            <div class="fv-card-header"><h3 class="fv-card-title">9. Entry, Stop Loss and Targets</h3></div>
            <div class="hv-grid-3" style="gap:12px;">
              <div><div class="hv-micro-label">Entry Zone</div><div class="tabular-nums" style="font-weight:600; margin-top:3px;">${HVApi.escapeHtml(rep.possible_entry || fallback)}</div></div>
              <div><div class="hv-micro-label">Stop Loss</div><div class="tabular-nums" style="font-weight:600; margin-top:3px; color:var(--bearish);">${HVApi.escapeHtml(rep.stop_loss || fallback)}</div></div>
              <div><div class="hv-micro-label">Targets (Take Profit)</div><div class="tabular-nums" style="font-weight:600; margin-top:3px; color:var(--bullish);">${HVApi.escapeHtml(rep.take_profit || fallback)}</div></div>
            </div>
          </section>
        ` : ''}

        <!-- 10. Risk/Reward -->
        ${hasRR ? `
          <section class="fv-section-card">
            <div class="fv-card-header"><h3 class="fv-card-title">10. Risk/Reward</h3></div>
            <div class="tabular-nums" style="font-size:18px; font-weight:700; color:var(--accent);">${HVApi.escapeHtml(rep.risk_reward)}</div>
          </section>
        ` : ''}

        <!-- 11. Final Conclusion -->
        <section class="fv-section-card">
          <div class="fv-card-header"><h3 class="fv-card-title">11. Final Conclusion</h3></div>
          ${this.isIdentifiable(rep.conclusion) ? `<p style="margin:0 0 10px; font-size:13.5px; line-height:1.6;">${HVApi.escapeHtml(rep.conclusion)}</p>` : ''}
          <div style="font-size:12px; color:var(--text-muted); padding:10px 12px; background:var(--bg-canvas); border:1px solid var(--border-subtle); border-radius:6px;">
            ${HVApi.escapeHtml(rep.risk_note || 'Structural observation only. Not financial advice or profit guarantee.')}
          </div>
        </section>

        ${conceptRows.length ? `
          <details class="fv-section-card" style="padding:14px 18px;">
            <summary style="cursor:pointer; font-weight:600; font-size:13px;">View All Enabled Concept Findings (${conceptRows.length})</summary>
            <div class="hv-grid-2" style="gap:10px; margin-top:12px;">
              ${conceptRows.map(c => `
                <div style="padding:10px; border:1px solid var(--border-subtle); border-radius:6px; background:var(--bg-canvas);">
                  <div style="font-weight:600; font-size:12.5px;">${HVApi.escapeHtml(c.name)} <span class="hv-badge">${HVApi.escapeHtml(c.short_code)}</span></div>
                  <div style="font-size:12px; color:var(--text-secondary); margin-top:4px;">${HVApi.escapeHtml(c.finding)}</div>
                </div>
              `).join('')}
            </div>
          </details>
        ` : ''}

        <!-- Follow-Up Q&A -->
        <section class="fv-section-card">
          <div class="hv-micro-label" style="margin-bottom:8px;">Follow-Up Questions About This Chart</div>
          <div id="rep-followup-msgs" style="display:flex; flex-direction:column; gap:8px; max-height:240px; overflow-y:auto; margin-bottom:10px;">
            ${existingFollowUps.length ? existingFollowUps.map(m => `
              <div style="align-self:${m.role === 'user' ? 'flex-end' : 'flex-start'}; background:${m.role === 'user' ? 'var(--bg-elevated)' : 'var(--bg-canvas)'}; border:1px solid var(--border-subtle); padding:8px 12px; border-radius:8px; font-size:12.5px; max-width:90%; white-space:pre-wrap;">${HVApi.escapeHtml(m.content)}</div>
            `).join('') : '<div id="rep-followup-empty" style="color:var(--text-muted); font-size:12.5px;">Ask about any Order Block, BOS/CHoCH, key zone, liquidity pool, or invalidation level from this report.</div>'}
          </div>
          <form id="rep-followup-form" style="display:flex; gap:8px;">
            <input id="rep-followup-input" class="hv-input" placeholder="e.g. Why is this BOS confirmed or where is the nearest liquidity pool?" required />
            <button type="submit" id="rep-followup-btn" class="btn btn-secondary btn-sm">Ask</button>
          </form>
        </section>
      </div>
    `;

    const stage = document.getElementById('ann-stage-wrap');
    if (data.image_url) {
      HVAnnotator.render(stage, data.image_url, rep.annotations || [], activeKeys, {
        onOpenOriginal: (url) => this.openImageModal(url, `${instLabel} (${tfLabel}) Original Chart`),
      });
    } else {
      stage.innerHTML = '<div style="color:var(--text-muted); font-size:12.5px;">No chart image URL associated with this report.</div>';
    }

    const uniqueKeys = [...new Set((rep.annotations || []).map(a => a.concept_key))];
    const togglesWrap = document.getElementById('ann-layer-toggles');
    if (uniqueKeys.length) {
      togglesWrap.innerHTML = uniqueKeys.map(k => `
        <label class="hv-badge" style="cursor:pointer;">
          <input type="checkbox" checked data-layer="${HVApi.escapeHtml(k)}" /> ${HVApi.escapeHtml(k.toUpperCase())}
        </label>
      `).join('');
      togglesWrap.querySelectorAll('input[data-layer]').forEach(cb => {
        cb.addEventListener('change', () => {
          if (cb.checked) activeKeys.add(cb.dataset.layer); else activeKeys.delete(cb.dataset.layer);
          HVAnnotator.render(stage, data.image_url, rep.annotations, activeKeys, {
            onOpenOriginal: (url) => this.openImageModal(url, `${instLabel} (${tfLabel}) Original Chart`),
          });
        });
      });
    } else {
      togglesWrap.style.display = 'none';
    }

    if (opts.onBack && document.getElementById('rep-back-btn')) {
      document.getElementById('rep-back-btn').addEventListener('click', opts.onBack);
    }
    if (document.getElementById('rep-open-img-btn')) {
      document.getElementById('rep-open-img-btn').addEventListener('click', () => {
        this.openImageModal(data.image_url, `${instLabel} (${tfLabel}) Original Chart`);
      });
    }
    if (document.getElementById('rep-reanalyze-btn')) {
      document.getElementById('rep-reanalyze-btn').addEventListener('click', () => {
        this.reanalyzeSavedReport(data.analysis_uuid, container, opts);
      });
    }

    document.getElementById('copy-report-btn')?.addEventListener('click', async () => {
      const summaryLines = [
        `HARSHVIK GROUP — ${instLabel} (${tfLabel || ''}) [${marketLabel}]`,
        `Bias: ${bias} | Trend: ${trend}`,
        `Structure: ${rep.market_structure_summary || fallback}`,
        hasLevels ? `Entry: ${rep.possible_entry || fallback} | SL: ${rep.stop_loss || fallback} | TP: ${rep.take_profit || fallback}` : '',
        rep.conclusion ? `Conclusion: ${rep.conclusion}` : '',
      ].filter(Boolean).join('\n');
      try {
        await navigator.clipboard.writeText(summaryLines);
        HVApi.toast('Report summary copied to clipboard.', 'success');
      } catch {
        HVApi.toast('Clipboard permission unavailable in browser.', 'error');
      }
    });

    document.getElementById('dl-report-btn').addEventListener('click', () => {
      const blob = new Blob([JSON.stringify(data, null, 2)], { type: 'application/json' });
      const a = document.createElement('a');
      a.href = URL.createObjectURL(blob);
      a.download = `harshvik-analysis-${data.analysis_uuid}.json`;
      a.click();
    });

    if (opts.onDelete && document.getElementById('del-report-btn')) {
      document.getElementById('del-report-btn').addEventListener('click', opts.onDelete);
    }

    document.getElementById('rep-followup-form').addEventListener('submit', async (e) => {
      e.preventDefault();
      const input = document.getElementById('rep-followup-input');
      const btn = document.getElementById('rep-followup-btn');
      const q = input.value.trim();
      if (!q) return;

      const box = document.getElementById('rep-followup-msgs');
      const emptyEl = document.getElementById('rep-followup-empty');
      if (emptyEl) emptyEl.remove();

      input.value = '';
      btn.disabled = true;
      btn.textContent = '...';
      box.innerHTML += `<div style="align-self:flex-end; background:var(--bg-elevated); border:1px solid var(--border-subtle); padding:8px 12px; border-radius:8px; font-size:12.5px; max-width:90%;">${HVApi.escapeHtml(q)}</div>`;
      box.scrollTop = box.scrollHeight;

      try {
        const res = await HVApi.post('ai/assistant/chat', {
          message: q,
          thread_uuid: threadUuid,
          linked_analysis_uuid: data.analysis_uuid,
        });
        threadUuid = res.data.thread_uuid;
        box.innerHTML += `<div style="align-self:flex-start; background:var(--bg-canvas); border:1px solid var(--border-subtle); padding:8px 12px; border-radius:8px; font-size:12.5px; max-width:92%; white-space:pre-wrap;">${HVApi.escapeHtml(res.data.reply)}</div>`;
        box.scrollTop = box.scrollHeight;
        await this.refreshEntitlements();
      } catch (err) {
        HVApi.toast(err.message, 'error');
      } finally {
        btn.disabled = false;
        btn.textContent = 'Ask';
      }
    });
  },

  askAssistantAbout(analysisUuid) {
    this.state.pendingLinkedUuid = analysisUuid;
    this.go('assistant');
  },

  // 3. MULTI-TIMEFRAME ANALYSIS
  renderMtf() {
    const main = document.getElementById('dash-main');
    const markets = this.state.tradingConfig.markets || [];
    const tfs = this.getTimeframeCatalog().map(t => t.tf_code);

    main.innerHTML = `
      <div class="hv-flex-between" style="margin-bottom:10px; flex-wrap:wrap; gap:8px;">
        <div>
          <h1 style="margin:0 0 4px; font-size:24px;">Multi-Timeframe Analysis (MTF)</h1>
          <p style="color:var(--text-secondary); margin:0; font-size:13.5px;">Upload 2 to 5 screenshots across any custom timeframes (1M to Monthly). Each timeframe is analyzed independently before synthesizing directional alignment.</p>
        </div>
        <div class="hv-tabs">
          <button type="button" class="hv-tab active" id="mtf-pre-intraday">Intraday (1D/4H/1H/15M)</button>
          <button type="button" class="hv-tab" id="mtf-pre-swing">Swing (1MN/1W/1D/4H)</button>
        </div>
      </div>
      ${this.renderEntitlementBanner('multi_timeframe_analysis')}

      <!-- Dedicated Live Market Chart Section Inside Multi-Timeframe Analysis -->
      ${this.renderTradingViewSection({
        prefix: 'mtf-tv',
        subtitle: 'Inspect any custom timeframe interactively with live symbol search, indicators, and drawing tools.',
        defaultSymbol: this.state.tvSelections?.['mtf-tv']?.symbol || 'EURUSD',
        defaultTf: this.state.tvSelections?.['mtf-tv']?.tf || this.getPreferredDefaultTimeframe('D1'),
        footerNote: 'Interactive chart powered by official free TradingView widget &bull; Independent timeframe inspection without altering other workspace charts.',
      })}

      <div class="hv-card" style="margin-bottom:20px;">
        <form id="mtf-form" style="display:flex; flex-direction:column; gap:14px;">
          <div class="hv-grid-2">
            <div class="hv-field"><label class="hv-micro-label" for="mtf-market">Market</label><select id="mtf-market" class="hv-select">${markets.map(m => `<option value="${HVApi.escapeHtml(m.market_code)}">${HVApi.escapeHtml(m.market_name)}</option>`).join('')}</select></div>
            <div class="hv-field"><label class="hv-micro-label" for="mtf-inst">Instrument</label><input id="mtf-inst" list="mtf-inst-list" class="hv-input" value="EURUSD" required /><datalist id="mtf-inst-list"></datalist></div>
          </div>
          <div id="mtf-rows" class="hv-grid-3">
            ${['D1', '4H', '1H', '15M', '5M'].map((defTf, idx) => `
              <div class="hv-card hv-card-compact" style="background:var(--bg-canvas);">
                <label class="hv-micro-label">Chart #${idx + 1} Timeframe ${idx === 4 ? '(Optional)' : ''}</label>
                <select class="hv-select mtf-tf" style="margin:6px 0;">
                  ${this.buildTimeframeOptionsHtml(defTf)}
                </select>
                <input type="file" accept="image/png,image/jpeg,image/webp" class="mtf-file" style="font-size:12px; width:100%;" />
              </div>
            `).join('')}
          </div>
          <div style="display:flex; justify-content:flex-end;">
            <button type="submit" id="mtf-submit" class="btn btn-primary btn-lg">Run Multi-Timeframe Synthesis</button>
          </div>
        </form>
      </div>
      <div id="mtf-output"></div>
    `;

    const mtfMarketSel = document.getElementById('mtf-market');
    const mtfInstInput = document.getElementById('mtf-inst');
    const mtfInstList = document.getElementById('mtf-inst-list');
    const mtfFirstTf = document.querySelector('#mtf-rows .mtf-tf');
    const savedMtf = this.state.tvSelections?.['mtf-tv'] || {};
    if (savedMtf.market && markets.some(m => m.market_code === savedMtf.market)) {
      mtfMarketSel.value = savedMtf.market;
    }

    const syncMtfInstruments = (preserveCurrent = false) => {
      const m = markets.find(x => x.market_code === mtfMarketSel.value);
      const list = m && Array.isArray(m.instruments) && m.instruments.length ? m.instruments : ['EURUSD'];
      if (mtfInstList) {
        mtfInstList.innerHTML = list.map(inst => `<option value="${HVApi.escapeHtml(inst)}"></option>`).join('');
      }
      if (!preserveCurrent || !mtfInstInput.value.trim()) {
        mtfInstInput.value = (preserveCurrent && savedMtf.symbol) ? savedMtf.symbol : list[0];
      }
    };

    syncMtfInstruments(Boolean(savedMtf.symbol));
    const mtfTvCtrl = this.bindTradingViewSection({
      prefix: 'mtf-tv',
      instrumentInput: mtfInstInput,
      timeframeSelect: mtfFirstTf,
      syncExternalTfSelect: false,
      defaultSymbol: savedMtf.symbol || mtfInstInput.value || 'EURUSD',
      defaultTf: savedMtf.tf || mtfFirstTf?.value || this.getPreferredDefaultTimeframe('D1'),
    });

    mtfMarketSel.addEventListener('change', () => {
      syncMtfInstruments(false);
      this.state.tvSelections['mtf-tv'] = { ...(this.state.tvSelections['mtf-tv'] || {}), market: mtfMarketSel.value, symbol: mtfInstInput.value, tf: document.getElementById('mtf-tv-tf-select')?.value || 'D1' };
      mtfTvCtrl.refreshChart(mtfInstInput.value, document.getElementById('mtf-tv-tf-select')?.value || mtfFirstTf?.value || 'D1');
    });

    const applyPreset = (arr, btnId) => {
      document.querySelectorAll('#mtf-rows .mtf-tf').forEach((sel, i) => {
        if (arr[i] && tfs.includes(arr[i])) sel.value = arr[i];
      });
      document.getElementById('mtf-pre-intraday').classList.toggle('active', btnId === 'mtf-pre-intraday');
      document.getElementById('mtf-pre-swing').classList.toggle('active', btnId === 'mtf-pre-swing');
      mtfTvCtrl.refreshChart(mtfInstInput.value.trim() || 'EURUSD', arr[0] || 'D1');
    };
    document.getElementById('mtf-pre-intraday').addEventListener('click', () => applyPreset(['D1', '4H', '1H', '15M', '5M'], 'mtf-pre-intraday'));
    document.getElementById('mtf-pre-swing').addEventListener('click', () => applyPreset(['MN', 'W1', 'D1', '4H', '1H'], 'mtf-pre-swing'));

    document.getElementById('mtf-form').addEventListener('submit', async (e) => {
      e.preventDefault();
      const fd = new FormData();
      fd.append('market_code', document.getElementById('mtf-market').value);
      fd.append('instrument', document.getElementById('mtf-inst').value);

      let count = 0;
      document.querySelectorAll('#mtf-rows > div').forEach(row => {
        const f = row.querySelector('.mtf-file').files[0];
        const tf = row.querySelector('.mtf-tf').value;
        if (f) {
          fd.append('charts[]', f);
          fd.append('timeframes[]', tf);
          count++;
        }
      });
      if (count < 2) { HVApi.toast('Upload at least 2 timeframe charts.', 'error'); return; }

      const btn = document.getElementById('mtf-submit');
      btn.disabled = true; btn.textContent = 'Processing Multi-Timeframe Vision...';
      try {
        const res = await HVApi.post('ai/analyze-mtf', fd);
        const c = res.data.combined || {};
        const pois = Array.isArray(c.higher_timeframe_pois) ? c.higher_timeframe_pois : [];
        document.getElementById('mtf-output').innerHTML = `
          <div class="hv-card">
            <div class="hv-flex-between" style="margin-bottom:12px;">
              <h3 style="margin:0;">Combined MTF Synthesis</h3>
              <span class="hv-badge hv-badge-info">${HVApi.escapeHtml(c.alignment_status)}</span>
            </div>
            <div class="hv-grid-2" style="gap:12px;">
              <div><div class="hv-micro-label">Higher Timeframe Bias</div><p style="margin:4px 0 0;">${HVApi.escapeHtml(c.higher_timeframe_bias)}</p></div>
              <div><div class="hv-micro-label">Intermediate Structure</div><p style="margin:4px 0 0;">${HVApi.escapeHtml(c.intermediate_market_structure)}</p></div>
              <div><div class="hv-micro-label">Lower Timeframe Structure</div><p style="margin:4px 0 0;">${HVApi.escapeHtml(c.lower_timeframe_structure)}</p></div>
              <div><div class="hv-micro-label">Liquidity Alignment</div><p style="margin:4px 0 0;">${HVApi.escapeHtml(c.liquidity_alignment)}</p></div>
              <div><div class="hv-micro-label">LTF Confirmation</div><p style="margin:4px 0 0;">${HVApi.escapeHtml(c.lower_timeframe_confirmation)}</p></div>
              <div><div class="hv-micro-label">Overall Observation</div><p style="margin:4px 0 0;">${HVApi.escapeHtml(c.overall_market_observation)}</p></div>
            </div>
            ${pois.length ? `<div style="margin-top:14px; padding-top:12px; border-top:1px solid var(--border-subtle);"><div class="hv-micro-label" style="margin-bottom:6px;">Key HTF Points of Interest</div><div style="display:flex; gap:6px; flex-wrap:wrap;">${pois.map(p => `<span class="hv-badge">${HVApi.escapeHtml(typeof p === 'string' ? p : JSON.stringify(p))}</span>`).join('')}</div></div>` : ''}
          </div>`;
        await this.refreshEntitlements();
      } catch (err) {
        HVApi.toast(err.message, 'error');
      } finally {
        btn.disabled = false; btn.textContent = 'Run Multi-Timeframe Synthesis';
      }
    });
  },

  // 4. HARSHVIK AI TRADING ASSISTANT
  formatAssistantMarkdown(rawText) {
    const safe = HVApi.escapeHtml(String(rawText || ''));
    const codeBlocks = [];
    let processed = safe.replace(/```(?:[a-zA-Z0-9_-]+)?\n([\s\S]*?)```/g, (_, code) => {
      const idx = codeBlocks.push(`<pre><code>${code.trim()}</code></pre>`) - 1;
      return `@@CODEBLOCK_${idx}@@`;
    });

    const lines = processed.split(/\r?\n/);
    const out = [];
    let inUl = false;
    let inOl = false;

    const closeLists = () => {
      if (inUl) { out.push('</ul>'); inUl = false; }
      if (inOl) { out.push('</ol>'); inOl = false; }
    };

    const formatInline = (str) => str
      .replace(/`([^`]+)`/g, '<code>$1</code>')
      .replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>');

    for (const rawLine of lines) {
      const line = rawLine.trim();
      if (!line) {
        closeLists();
        continue;
      }
      if (/^@@CODEBLOCK_(\d+)@@$/.test(line)) {
        closeLists();
        out.push(line);
        continue;
      }
      if (/^#{1,4}\s+/.test(line)) {
        closeLists();
        out.push(`<h3>${formatInline(line.replace(/^#{1,4}\s+/, ''))}</h3>`);
        continue;
      }
      if (/^[-*•]\s+/.test(line)) {
        if (inOl) { out.push('</ol>'); inOl = false; }
        if (!inUl) { out.push('<ul>'); inUl = true; }
        out.push(`<li>${formatInline(line.replace(/^[-*•]\s+/, ''))}</li>`);
        continue;
      }
      if (/^\d+\.\s+/.test(line)) {
        if (inUl) { out.push('</ul>'); inUl = false; }
        if (!inOl) { out.push('<ol>'); inOl = true; }
        out.push(`<li>${formatInline(line.replace(/^\d+\.\s+/, ''))}</li>`);
        continue;
      }
      closeLists();
      out.push(`<p>${formatInline(line)}</p>`);
    }
    closeLists();

    let html = out.join('');
    codeBlocks.forEach((blk, i) => {
      html = html.replace(`@@CODEBLOCK_${i}@@`, blk);
    });
    return `<div class="fv-md">${html}</div>`;
  },

  renderAssistantBubble(m) {
    const isUser = m.role === 'user';
    const imgHtml = m.attached_image_url
      ? `<div style="margin-bottom:8px;"><img src="${HVApi.escapeHtml(m.attached_image_url)}" alt="Attached chart" style="max-height:180px; border-radius:6px; border:1px solid var(--border-subtle); cursor:zoom-in;" onclick="HVDash.openLightbox('${HVApi.escapeHtml(m.attached_image_url)}', 'Attached Assistant Chart')" /></div>`
      : '';
    const body = isUser
      ? `<div style="white-space:pre-wrap; font-size:13.5px;">${HVApi.escapeHtml(m.content)}</div>`
      : this.formatAssistantMarkdown(m.content);
    return `
      <div style="align-self:${isUser ? 'flex-end' : 'flex-start'}; background:${isUser ? 'var(--bg-elevated)' : 'var(--bg-canvas)'}; border:1px solid var(--border-subtle); padding:11px 14px; border-radius:10px; max-width:88%;">
        ${imgHtml}${body}
      </div>`;
  },

  async renderAssistant() {
    const main = document.getElementById('dash-main');
    const starterPrompts = [
      'Hello',
      'What is a liquidity sweep?',
      'Difference between BOS and CHoCH?',
      'Explain XAUUSD daily bias',
      'Checklist for Premium vs Discount alignment before entry.',
    ];
    main.innerHTML = `
      <div class="hv-flex-between" style="margin-bottom:12px; flex-wrap:wrap; gap:8px;">
        <div>
          <h1 style="margin:0 0 4px; font-size:24px;">HARSHVIK AI Trading Assistant</h1>
          <p style="color:var(--text-secondary); margin:0; font-size:13.5px;">Ask general SMC/ICT, Forex, Gold, Crypto, or risk questions, inspect live market bias, or upload/link a chart screenshot.</p>
        </div>
      </div>
      ${this.renderEntitlementBanner('ai_trading_assistant')}

      <div class="hv-grid-asymmetric">
        <div class="hv-card" style="display:flex; flex-direction:column; min-height:580px; max-height:740px;">
          <div class="hv-flex-between" style="padding-bottom:12px; border-bottom:1px solid var(--border-subtle); gap:8px; flex-wrap:wrap;">
            <select id="asst-link-analysis" class="hv-select" style="flex:1; min-width:180px;">
              <option value="">General Trading &amp; Live Market Mode (No Linked Chart)</option>
            </select>
            <div style="display:flex; gap:6px;">
              <button type="button" class="btn btn-secondary btn-sm" onclick="HVDash.state.activeThreadUuid=''; HVDash.renderAssistant();">New Chat</button>
              <button type="button" id="asst-clear-btn" class="btn btn-danger btn-sm">Clear Chat</button>
            </div>
          </div>
          <div style="display:flex; gap:6px; flex-wrap:wrap; padding:8px 0; border-bottom:1px solid var(--border-subtle);">
            ${starterPrompts.map(q => `<button type="button" class="hv-badge asst-chip" style="cursor:pointer; text-transform:none;" data-q="${HVApi.escapeHtml(q)}">${HVApi.escapeHtml(q)}</button>`).join('')}
          </div>
          <div id="asst-messages" style="flex:1; overflow-y:auto; padding:14px 0; display:flex; flex-direction:column; gap:10px;">
            <div style="color:var(--text-muted); font-size:13px;">Ask anything about trading strategy, SMC/ICT concepts, risk management, or live market bias — or attach a chart screenshot below.</div>
          </div>
          <div id="asst-attach-preview" style="display:none; padding:6px 10px; margin-bottom:6px; border:1px solid var(--border-subtle); border-radius:6px; background:var(--bg-canvas); align-items:center; justify-content:space-between; gap:8px;">
            <span id="asst-attach-name" style="font-size:12px; color:var(--text-secondary);"></span>
            <button type="button" id="asst-attach-clear" class="btn btn-ghost btn-sm">Remove Chart</button>
          </div>
          <form id="asst-form" style="display:flex; gap:8px; padding-top:10px; border-top:1px solid var(--border-subtle); align-items:center;">
            <input id="asst-chart-file" type="file" accept="image/png,image/jpeg,image/webp" style="display:none;" />
            <button type="button" id="asst-attach-btn" class="btn btn-secondary btn-sm" title="Attach chart screenshot">Attach Chart</button>
            <input id="asst-input" class="hv-input" style="flex:1;" placeholder="Ask a trading question, e.g. 'Difference between BOS and CHoCH?' or 'Explain XAUUSD daily bias'..." />
            <button type="submit" id="asst-send-btn" class="btn btn-primary">Send</button>
          </form>
        </div>

        <div class="hv-card">
          <div class="hv-micro-label" style="margin-bottom:10px;">Recent Assistant Sessions</div>
          <div id="asst-threads" style="display:flex; flex-direction:column; gap:8px;"></div>
        </div>
      </div>
    `;

    try {
      const [analysesRes, threadsRes] = await Promise.all([HVApi.get('ai/analyses'), HVApi.get('ai/assistant/threads')]);
      const sel = document.getElementById('asst-link-analysis');
      (analysesRes.data || []).forEach(a => {
        const opt = document.createElement('option');
        opt.value = a.uuid;
        opt.textContent = `${a.instrument} (${a.timeframe}) \u2014 ${a.market_bias || a.status}`;
        if (this.state.pendingLinkedUuid === a.uuid) opt.selected = true;
        sel.appendChild(opt);
      });

      document.getElementById('asst-threads').innerHTML = (threadsRes.data || []).map(t => `
        <button type="button" class="hv-sidebar-item ${t.uuid === this.state.activeThreadUuid ? 'active' : ''}" onclick="HVDash.loadThread('${t.uuid}')">${HVApi.escapeHtml(t.title)}</button>
      `).join('') || '<div style="color:var(--text-muted); font-size:12px;">No past sessions yet.</div>';
    } catch {}

    const chartFileInp = document.getElementById('asst-chart-file');
    const attachPrev = document.getElementById('asst-attach-preview');
    const attachName = document.getElementById('asst-attach-name');

    document.getElementById('asst-attach-btn').addEventListener('click', () => chartFileInp.click());
    document.getElementById('asst-attach-clear').addEventListener('click', () => {
      chartFileInp.value = '';
      attachPrev.style.display = 'none';
      attachName.textContent = '';
    });
    chartFileInp.addEventListener('change', () => {
      const f = chartFileInp.files[0];
      if (!f) return;
      attachName.textContent = `Chart attached: ${f.name} (${(f.size / 1024).toFixed(0)} KB)`;
      attachPrev.style.display = 'flex';
    });

    document.querySelectorAll('.asst-chip').forEach(btn => {
      btn.addEventListener('click', () => {
        const inp = document.getElementById('asst-input');
        if (inp) { inp.value = btn.dataset.q || ''; inp.focus(); }
      });
    });

    document.getElementById('asst-clear-btn').addEventListener('click', async () => {
      if (this.state.activeThreadUuid) {
        if (!window.confirm('Delete the active conversation history?')) return;
        try {
          await HVApi.del(`ai/assistant/threads/${this.state.activeThreadUuid}`);
        } catch {}
      }
      this.state.activeThreadUuid = '';
      await this.renderAssistant();
      HVApi.toast('Assistant conversation cleared.', 'success');
    });

    document.getElementById('asst-form').addEventListener('submit', async (e) => {
      e.preventDefault();
      const input = document.getElementById('asst-input');
      const sendBtn = document.getElementById('asst-send-btn');
      const attachedFile = chartFileInp.files[0] || null;
      const text = input.value.trim() || (attachedFile ? 'Please analyze this uploaded chart screenshot.' : '');
      if (!text && !attachedFile) return;

      input.value = '';
      sendBtn.disabled = true;
      sendBtn.textContent = 'Thinking...';

      const box = document.getElementById('asst-messages');
      const userPreviewMsg = attachedFile ? `${text}\n[Attached chart: ${attachedFile.name}]` : text;
      box.innerHTML += this.renderAssistantBubble({ role: 'user', content: userPreviewMsg });
      const loadingId = 'asst-loading-' + Date.now();
      box.innerHTML += `<div id="${loadingId}" style="align-self:flex-start; background:var(--bg-canvas); border:1px solid var(--border-subtle); padding:10px 14px; border-radius:10px; color:var(--text-muted); font-size:13px;">HARSHVIK AI is analyzing...</div>`;
      box.scrollTop = box.scrollHeight;

      try {
        let res;
        if (attachedFile) {
          const fd = new FormData();
          fd.append('message', text);
          fd.append('thread_uuid', this.state.activeThreadUuid || '');
          fd.append('linked_analysis_uuid', document.getElementById('asst-link-analysis').value || '');
          fd.append('chart', attachedFile);
          res = await HVApi.post('ai/assistant/chat', fd);
          chartFileInp.value = '';
          attachPrev.style.display = 'none';
          attachName.textContent = '';
        } else {
          res = await HVApi.post('ai/assistant/chat', {
            message: text,
            thread_uuid: this.state.activeThreadUuid,
            linked_analysis_uuid: document.getElementById('asst-link-analysis').value,
          });
        }
        document.getElementById(loadingId)?.remove();
        this.state.activeThreadUuid = res.data.thread_uuid;
        box.innerHTML += this.renderAssistantBubble({
          role: 'assistant',
          content: res.data.reply,
          attached_image_url: res.data.attached_image_url || null,
        });
        box.scrollTop = box.scrollHeight;
        await this.refreshEntitlements();
      } catch (err) {
        document.getElementById(loadingId)?.remove();
        box.innerHTML += `<div style="align-self:flex-start; background:var(--bg-canvas); border:1px solid rgba(239,68,68,0.45); padding:10px 14px; border-radius:10px; max-width:88%; font-size:13px; color:var(--bearish);">Unable to complete request: ${HVApi.escapeHtml(err.message)}</div>`;
        box.scrollTop = box.scrollHeight;
      } finally {
        sendBtn.disabled = false;
        sendBtn.textContent = 'Send';
      }
    });
  },

  async loadThread(uuid) {
    this.state.activeThreadUuid = uuid;
    const res = await HVApi.get(`ai/assistant/threads/${uuid}`);
    const box = document.getElementById('asst-messages');
    box.innerHTML = (res.data.messages || []).map(m => this.renderAssistantBubble(m)).join('');
    box.scrollTop = box.scrollHeight;
  },

  // 5. MARKET SCANNER
  renderScanner() {
    const main = document.getElementById('dash-main');
    main.innerHTML = `
      <h1 style="margin:0 0 6px; font-size:24px;">SMC Market Scanner</h1>
      <p style="color:var(--text-secondary); margin:0 0 16px;">Filter instruments by market bias, BOS, CHoCH, liquidity sweeps, Order Block proximity, and FVG presence.</p>
      ${this.renderEntitlementBanner('market_scanner')}

      <div class="hv-card" style="margin-bottom:16px;">
        <div class="hv-grid-4" style="gap:12px; align-items:end;">
          <div class="hv-field"><label class="hv-micro-label">Bias</label><select id="sc-bias" class="hv-select"><option value="ALL">All</option><option>BULLISH</option><option>BEARISH</option><option>NEUTRAL</option></select></div>
          <div class="hv-field"><label class="hv-micro-label">Timeframe</label><select id="sc-tf" class="hv-select">${this.buildTimeframeOptionsHtml('1H', true)}</select></div>
          <div class="hv-field"><label class="hv-micro-label">Zone</label><select id="sc-zone" class="hv-select"><option value="ALL">All</option><option>DISCOUNT</option><option>PREMIUM</option><option>EQUILIBRIUM</option></select></div>
          <button id="sc-run" class="btn btn-primary">Run Market Scan</button>
        </div>
        <div style="display:flex; gap:14px; flex-wrap:wrap; margin-top:12px; font-size:13px;">
          <label><input type="checkbox" id="sc-bos" /> BOS Confirmed</label>
          <label><input type="checkbox" id="sc-choch" /> CHoCH</label>
          <label><input type="checkbox" id="sc-sweep" /> Liquidity Sweep</label>
          <label><input type="checkbox" id="sc-fvg" /> FVG Present</label>
        </div>
      </div>
      <div id="sc-output"></div>
    `;

    document.getElementById('sc-run').addEventListener('click', async () => {
      try {
        const res = await HVApi.post('market/scanner', {
          bias: document.getElementById('sc-bias').value,
          timeframe: document.getElementById('sc-tf').value,
          zone: document.getElementById('sc-zone').value,
          bos: document.getElementById('sc-bos').checked,
          choch: document.getElementById('sc-choch').checked,
          liquidity_sweep: document.getElementById('sc-sweep').checked,
          fvg: document.getElementById('sc-fvg').checked,
        });
        const d = res.data;
        document.getElementById('sc-output').innerHTML = `
          <div class="hv-banner ${d.is_live ? 'hv-banner-free' : 'hv-banner-paid'}" style="margin-bottom:14px;">${HVApi.escapeHtml(d.banner)}</div>
          <div class="hv-table-wrap">
            <table class="hv-table">
              <thead><tr><th>Instrument</th><th>Market</th><th>TF</th><th>Bias</th><th>OB Proximity</th><th>Liquidity Sweep</th><th>FVG</th><th>Zone</th></tr></thead>
              <tbody>
                ${(d.results || []).map(r => `
                  <tr>
                    <td><strong>${HVApi.escapeHtml(r.instrument)}</strong></td>
                    <td>${HVApi.escapeHtml(r.market)}</td>
                    <td>${HVApi.escapeHtml(r.timeframe)}</td>
                    <td><span class="hv-badge ${r.bias === 'BULLISH' ? 'hv-badge-bullish' : r.bias === 'BEARISH' ? 'hv-badge-bearish' : ''}">${HVApi.escapeHtml(r.bias)}</span></td>
                    <td>${HVApi.escapeHtml(r.ob_proximity)}</td>
                    <td>${r.liquidity_sweep ? 'Detected' : '—'}</td>
                    <td>${r.fvg_present ? 'Yes' : 'No'}</td>
                    <td>${HVApi.escapeHtml(r.zone)}</td>
                  </tr>
                `).join('') || '<tr><td colspan="8" style="color:var(--text-muted);">No matching instruments found.</td></tr>'}
              </tbody>
            </table>
          </div>`;
        await this.refreshEntitlements();
      } catch (err) {
        HVApi.toast(err.message, 'error');
      }
    });
  },

  // 6. WATCHLIST & ALERTS
  async renderWatchlist() {
    const main = document.getElementById('dash-main');
    const res = await HVApi.get('watchlist');
    const quotes = await HVApi.get('market/quotes?symbols=EUR/USD,XAU/USD,BTC/USD');
    const wlItems = res.data.watchlist || [];
    const alItems = res.data.alerts || [];

    main.innerHTML = `
      <h1 style="margin:0 0 14px; font-size:24px;">Market Watchlist &amp; Alerts</h1>
      ${this.renderEntitlementBanner('watchlist_alerts')}
      ${!quotes.data.connected ? `<div class="hv-banner hv-banner-paid" style="margin-bottom:16px;">${HVApi.escapeHtml(quotes.data.message)}</div>` : ''}

      <div class="hv-grid-2">
        <div class="hv-card">
          <div class="hv-flex-between" style="margin-bottom:12px;">
            <h3 style="margin:0;">Watchlist Instruments (${wlItems.length})</h3>
            <input id="wl-search" class="hv-input" style="max-width:190px; padding:6px 10px;" placeholder="Filter instruments..." />
          </div>
          <form id="wl-form" style="display:flex; gap:8px; flex-wrap:wrap; margin-bottom:16px;">
            <select id="wl-mkt" class="hv-select" style="width:140px;"><option>FOREX</option><option>COMMODITIES</option><option>CRYPTO</option><option>INDIAN</option><option>US_EQUITIES</option></select>
            <input id="wl-inst" class="hv-input" style="flex:1;" placeholder="e.g. XAUUSD or NIFTY 50" required />
            <button type="submit" class="btn btn-primary btn-sm">Add</button>
          </form>
          <div id="wl-list-body">
            ${wlItems.map(w => `
              <div class="hv-flex-between wl-row" data-search="${HVApi.escapeHtml((w.instrument + ' ' + w.market_code).toLowerCase())}" style="padding:9px 0; border-bottom:1px solid var(--border-subtle);">
                <span>
                  <button type="button" class="btn btn-ghost btn-sm" title="Pin to top" style="padding:2px 6px; min-height:auto;" onclick="HVApi.patch('watchlist/${w.id}/pin', {}).then(()=>HVDash.renderWatchlist())">${w.is_favourite ? '★' : '☆'}</button>
                  <strong>${HVApi.escapeHtml(w.instrument)}</strong> <span class="hv-badge">${HVApi.escapeHtml(w.market_code)}</span>
                </span>
                <div style="display:flex; gap:6px;">
                  <button type="button" class="btn btn-secondary btn-sm" onclick="HVDash.go('analyzer')">Analyze</button>
                  <button type="button" class="btn btn-ghost btn-sm" onclick="HVApi.del('watchlist/${w.id}').then(()=>HVDash.renderWatchlist())">Remove</button>
                </div>
              </div>
            `).join('') || '<div style="color:var(--text-muted); font-size:13px;">Watchlist is empty.</div>'}
          </div>
        </div>

        <div class="hv-card">
          <h3 style="margin:0 0 12px;">Configure Alert</h3>
          <form id="al-form" style="display:flex; flex-direction:column; gap:10px; margin-bottom:16px;">
            <div class="hv-grid-2">
              <input id="al-inst" class="hv-input" placeholder="Instrument (e.g. EURUSD)" required />
              <select id="al-type" class="hv-select">
                <option value="price_above">Price Above</option><option value="price_below">Price Below</option>
                <option value="bos_event">BOS Event</option><option value="liquidity_sweep">Liquidity Sweep</option><option value="ob_touch">Order Block Touch</option>
              </select>
            </div>
            <div class="hv-grid-2">
              <input id="al-val" type="number" step="any" class="hv-input" placeholder="Threshold Price (if applicable)" />
              <button type="submit" class="btn btn-primary btn-sm">Create Alert</button>
            </div>
          </form>
          ${alItems.map(a => `
            <div class="hv-flex-between" style="padding:8px 0; border-bottom:1px solid var(--border-subtle); font-size:13px;">
              <span><strong>${HVApi.escapeHtml(a.instrument)}</strong> &bull; ${HVApi.escapeHtml(a.alert_type)} ${a.threshold_value ? '@ ' + a.threshold_value : ''}</span>
              <button type="button" class="btn btn-ghost btn-sm" onclick="HVApi.del('alerts/${a.id}').then(()=>HVDash.renderWatchlist())">Delete</button>
            </div>
          `).join('') || '<div style="color:var(--text-muted); font-size:13px;">No alerts configured.</div>'}
        </div>
      </div>
    `;

    const wlSearch = document.getElementById('wl-search');
    if (wlSearch) {
      wlSearch.addEventListener('input', () => {
        const q = wlSearch.value.trim().toLowerCase();
        document.querySelectorAll('#wl-list-body .wl-row').forEach(row => {
          row.style.display = (!q || (row.dataset.search || '').includes(q)) ? 'flex' : 'none';
        });
      });
    }

    document.getElementById('wl-form').addEventListener('submit', async (e) => {
      e.preventDefault();
      await HVApi.post('watchlist', { market_code: document.getElementById('wl-mkt').value, instrument: document.getElementById('wl-inst').value });
      this.renderWatchlist();
    });
    document.getElementById('al-form').addEventListener('submit', async (e) => {
      e.preventDefault();
      try {
        await HVApi.post('alerts', { instrument: document.getElementById('al-inst').value, alert_type: document.getElementById('al-type').value, threshold_value: document.getElementById('al-val').value });
        await this.refreshEntitlements();
        this.renderWatchlist();
      } catch (err) { HVApi.toast(err.message, 'error'); }
    });
  },

  // 7. TRADING TOOLS & CALCULATORS (Risk + Technical + Market Sessions)
  renderTools() {
    const main = document.getElementById('dash-main');
    const sessionsInfo = HVCalculators.marketSessionsUtc();
    main.innerHTML = `
      <div class="hv-flex-between" style="margin-bottom:14px; flex-wrap:wrap; gap:10px;">
        <div>
          <h1 style="margin:0 0 4px; font-size:24px;">Trading Tools &amp; Calculators (12)</h1>
          <p style="color:var(--text-secondary); margin:0; font-size:13.5px;">Validated mathematical formulas for risk management, technical levels, and active session schedules.</p>
        </div>
        <div style="display:flex; gap:8px; flex-wrap:wrap; align-items:center;">
          <input id="tool-search" class="hv-input" style="max-width:210px; padding:7px 10px;" placeholder="Search calculator..." />
          <div class="hv-tabs" id="tool-cats">
            <button type="button" class="hv-tab active" data-cat="all">All</button>
            <button type="button" class="hv-tab" data-cat="risk">Risk</button>
            <button type="button" class="hv-tab" data-cat="technical">Technical</button>
            <button type="button" class="hv-tab" data-cat="market">Market</button>
          </div>
        </div>
      </div>
      ${this.renderEntitlementBanner('risk_calculator')}
      <div id="tools-grid" class="hv-grid-2">
        <div class="hv-card hv-tool-card" data-cat="risk" data-title="position size lot risk">
          <h3>1. Position Size &amp; Lot Calculator</h3>
          <div class="hv-grid-2" style="gap:8px;">
            <input id="t-ps-bal" type="number" class="hv-input" value="100000" placeholder="Balance" />
            <input id="t-ps-risk" type="number" step="0.1" class="hv-input" value="1" placeholder="Risk %" />
            <input id="t-ps-entry" type="number" step="any" class="hv-input" value="1.0850" placeholder="Entry" />
            <input id="t-ps-sl" type="number" step="any" class="hv-input" value="1.0825" placeholder="Stop Loss" />
          </div>
          <div style="display:flex; gap:8px; margin-top:10px;">
            <button type="button" class="btn btn-primary btn-sm" onclick="HVDash.calcTool('ps')">Calculate</button>
            <button type="button" class="btn btn-ghost btn-sm" onclick="HVDash.resetTool(['t-ps-bal','t-ps-risk','t-ps-entry','t-ps-sl'], ['100000','1','1.0850','1.0825'], 't-ps-out')">Reset</button>
          </div>
          <div id="t-ps-out" class="tabular-nums" style="margin-top:8px; font-size:12.5px;"></div>
        </div>

        <div class="hv-card hv-tool-card" data-cat="risk" data-title="risk reward stop loss take profit">
          <h3>2. Risk / Reward &amp; SL/TP Ratio</h3>
          <div class="hv-grid-3" style="gap:8px;">
            <input id="t-rr-e" type="number" step="any" class="hv-input" value="2400" placeholder="Entry" />
            <input id="t-rr-s" type="number" step="any" class="hv-input" value="2390" placeholder="SL" />
            <input id="t-rr-t" type="number" step="any" class="hv-input" value="2430" placeholder="TP" />
          </div>
          <div style="display:flex; gap:8px; margin-top:10px;">
            <button type="button" class="btn btn-primary btn-sm" onclick="HVDash.calcTool('rr')">Calculate</button>
            <button type="button" class="btn btn-ghost btn-sm" onclick="HVDash.resetTool(['t-rr-e','t-rr-s','t-rr-t'], ['2400','2390','2430'], 't-rr-out')">Reset</button>
          </div>
          <div id="t-rr-out" class="tabular-nums" style="margin-top:8px; font-size:12.5px;"></div>
        </div>

        <div class="hv-card hv-tool-card" data-cat="risk" data-title="profit loss pnl roi">
          <h3>3. Profit / Loss Calculator</h3>
          <div class="hv-grid-4" style="gap:8px;">
            <select id="t-pl-dir" class="hv-select"><option>LONG</option><option>SHORT</option></select>
            <input id="t-pl-e" type="number" step="any" class="hv-input" value="22500" placeholder="Entry" />
            <input id="t-pl-x" type="number" step="any" class="hv-input" value="22750" placeholder="Exit" />
            <input id="t-pl-u" type="number" step="any" class="hv-input" value="50" placeholder="Qty" />
          </div>
          <button type="button" class="btn btn-primary btn-sm" style="margin-top:10px;" onclick="HVDash.calcTool('pl')">Calculate</button>
          <div id="t-pl-out" class="tabular-nums" style="margin-top:8px; font-size:12.5px;"></div>
        </div>

        <div class="hv-card hv-tool-card" data-cat="risk" data-title="pip value margin leverage">
          <h3>4. Pip Value &amp; 5. Margin Calculator</h3>
          <div class="hv-grid-4" style="gap:8px;">
            <input id="t-pm-lot" type="number" step="0.01" class="hv-input" value="1.0" placeholder="Lots" />
            <input id="t-pm-pip" type="number" step="any" class="hv-input" value="0.0001" placeholder="Pip Size" />
            <input id="t-pm-px" type="number" step="any" class="hv-input" value="1.0850" placeholder="Price" />
            <input id="t-pm-lev" type="number" class="hv-input" value="100" placeholder="Leverage" />
          </div>
          <button type="button" class="btn btn-primary btn-sm" style="margin-top:10px;" onclick="HVDash.calcTool('pm')">Calculate Pip &amp; Margin</button>
          <div id="t-pm-out" class="tabular-nums" style="margin-top:8px; font-size:12.5px;"></div>
        </div>

        <div class="hv-card hv-tool-card" data-cat="risk" data-title="compound interest equity growth">
          <h3>6. Compound Interest Calculator</h3>
          <div class="hv-grid-3" style="gap:8px;">
            <input id="t-ci-p" type="number" class="hv-input" value="50000" placeholder="Principal" />
            <input id="t-ci-r" type="number" step="0.1" class="hv-input" value="5" placeholder="Monthly %" />
            <input id="t-ci-m" type="number" class="hv-input" value="12" placeholder="Months" />
          </div>
          <button type="button" class="btn btn-primary btn-sm" style="margin-top:10px;" onclick="HVDash.calcTool('ci')">Calculate</button>
          <div id="t-ci-out" class="tabular-nums" style="margin-top:8px; font-size:12.5px;"></div>
        </div>

        <div class="hv-card hv-tool-card" data-cat="risk" data-title="drawdown daily risk max loss">
          <h3>7. Drawdown &amp; 8. Daily Risk Calculator</h3>
          <div class="hv-grid-4" style="gap:8px;">
            <input id="t-dd-pk" type="number" class="hv-input" value="100000" placeholder="Peak Equity" />
            <input id="t-dd-cur" type="number" class="hv-input" value="90000" placeholder="Current" />
            <input id="t-dd-max" type="number" step="0.1" class="hv-input" value="3" placeholder="Max Daily %" />
            <input id="t-dd-tr" type="number" step="0.1" class="hv-input" value="1" placeholder="Trade %" />
          </div>
          <button type="button" class="btn btn-primary btn-sm" style="margin-top:10px;" onclick="HVDash.calcTool('dd')">Calculate</button>
          <div id="t-dd-out" class="tabular-nums" style="margin-top:8px; font-size:12.5px;"></div>
        </div>

        <div class="hv-card hv-tool-card" data-cat="technical" data-title="fibonacci retracement ote zone">
          <h3>9. Fibonacci Retracement &amp; OTE</h3>
          <div class="hv-grid-3" style="gap:8px;">
            <input id="t-fib-h" type="number" step="any" class="hv-input" value="2520" placeholder="Swing High" />
            <input id="t-fib-l" type="number" step="any" class="hv-input" value="2460" placeholder="Swing Low" />
            <select id="t-fib-tr" class="hv-select"><option value="UP">Bullish (Retrace Down)</option><option value="DOWN">Bearish (Retrace Up)</option></select>
          </div>
          <button type="button" class="btn btn-primary btn-sm" style="margin-top:10px;" onclick="HVDash.calcTool('fib')">Compute Levels</button>
          <div id="t-fib-out" class="tabular-nums" style="margin-top:8px; font-size:12px;"></div>
        </div>

        <div class="hv-card hv-tool-card" data-cat="technical" data-title="pivot point support resistance">
          <h3>10. Standard Pivot Points</h3>
          <div class="hv-grid-3" style="gap:8px;">
            <input id="t-piv-h" type="number" step="any" class="hv-input" value="2495" placeholder="Prev High" />
            <input id="t-piv-l" type="number" step="any" class="hv-input" value="2465" placeholder="Prev Low" />
            <input id="t-piv-c" type="number" step="any" class="hv-input" value="2482" placeholder="Prev Close" />
          </div>
          <button type="button" class="btn btn-primary btn-sm" style="margin-top:10px;" onclick="HVDash.calcTool('piv')">Compute Pivots</button>
          <div id="t-piv-out" class="tabular-nums" style="margin-top:8px; font-size:12px;"></div>
        </div>

        <div class="hv-card hv-tool-card" data-cat="technical" data-title="moving average sma ema rsi momentum">
          <h3>11. Moving Average &amp; RSI Reference</h3>
          <div style="display:flex; flex-direction:column; gap:8px;">
            <input id="t-ma-vals" class="hv-input" value="2450, 2462, 2458, 2475, 2481, 2490" placeholder="Comma-separated closing prices" />
          </div>
          <button type="button" class="btn btn-primary btn-sm" style="margin-top:10px;" onclick="HVDash.calcTool('ma_rsi')">Compute SMA / EMA / RSI</button>
          <div id="t-ma-out" class="tabular-nums" style="margin-top:8px; font-size:12.5px;"></div>
        </div>

        <div class="hv-card hv-tool-card" data-cat="market" data-title="atr volatility stop trading sessions market clock">
          <h3>12. ATR Stop Guide &amp; Trading Sessions</h3>
          <div class="hv-grid-4" style="gap:8px; margin-bottom:10px;">
            <select id="t-atr-dir" class="hv-select"><option>LONG</option><option>SHORT</option></select>
            <input id="t-atr-e" type="number" step="any" class="hv-input" value="1.0850" placeholder="Entry" />
            <input id="t-atr-v" type="number" step="any" class="hv-input" value="0.0022" placeholder="ATR" />
            <input id="t-atr-m" type="number" step="0.1" class="hv-input" value="1.5" placeholder="Mult" />
          </div>
          <button type="button" class="btn btn-primary btn-sm" onclick="HVDash.calcTool('atr')">Compute ATR Stop</button>
          <div id="t-atr-out" class="tabular-nums" style="margin:8px 0 10px; font-size:12.5px;"></div>
          <div class="hv-micro-label" style="margin-bottom:6px;">Active Global Session Reference (UTC Clock)</div>
          <div style="display:flex; flex-direction:column; gap:5px; font-size:12px;">
            ${sessionsInfo.sessions.map(s => `
              <div class="hv-flex-between">
                <span>${HVApi.escapeHtml(s.name)} <span style="color:var(--text-muted);">(${HVApi.escapeHtml(s.utc)})</span></span>
                <span class="hv-badge ${s.open ? 'hv-badge-bullish' : ''}">${s.open ? 'Open' : 'Closed'}</span>
              </div>
            `).join('')}
          </div>
        </div>
      </div>
    `;

    const applyToolFilter = () => {
      const q = (document.getElementById('tool-search')?.value || '').trim().toLowerCase();
      const activeCat = document.querySelector('#tool-cats .hv-tab.active')?.dataset.cat || 'all';
      document.querySelectorAll('#tools-grid .hv-tool-card').forEach(card => {
        const catMatch = activeCat === 'all' || card.dataset.cat === activeCat;
        const textMatch = !q || (card.dataset.title || '').includes(q) || card.textContent.toLowerCase().includes(q);
        card.style.display = (catMatch && textMatch) ? '' : 'none';
      });
    };
    document.getElementById('tool-search').addEventListener('input', applyToolFilter);
    document.querySelectorAll('#tool-cats .hv-tab').forEach(tab => {
      tab.addEventListener('click', () => {
        document.querySelectorAll('#tool-cats .hv-tab').forEach(t => t.classList.remove('active'));
        tab.classList.add('active');
        applyToolFilter();
      });
    });
  },

  resetTool(ids, defaults, outId) {
    ids.forEach((id, idx) => {
      const el = document.getElementById(id);
      if (el && defaults[idx] !== undefined) el.value = defaults[idx];
    });
    const out = document.getElementById(outId);
    if (out) out.textContent = '';
  },

  async calcTool(kind) {
    try {
      await HVApi.post('tools/calculator-access', {});
      await this.refreshEntitlements();
      if (kind === 'ps') {
        const r = HVCalculators.positionSize({ accountBalance: document.getElementById('t-ps-bal').value, riskPercent: document.getElementById('t-ps-risk').value, entryPrice: document.getElementById('t-ps-entry').value, stopLoss: document.getElementById('t-ps-sl').value });
        document.getElementById('t-ps-out').textContent = `Risk: ${r.monetaryRisk} | Pips: ${r.stopLossPips} | Lots: ${r.lotSize} | Units: ${r.positionUnits}`;
      } else if (kind === 'rr') {
        const r = HVCalculators.riskReward({ entryPrice: document.getElementById('t-rr-e').value, stopLoss: document.getElementById('t-rr-s').value, takeProfit: document.getElementById('t-rr-t').value });
        document.getElementById('t-rr-out').textContent = `R:R = 1:${r.rrRatio} | Breakeven Win Rate: ${r.breakevenWinRatePct}%`;
      } else if (kind === 'pl') {
        const r = HVCalculators.profitLoss({ direction: document.getElementById('t-pl-dir').value, entryPrice: document.getElementById('t-pl-e').value, exitPrice: document.getElementById('t-pl-x').value, units: document.getElementById('t-pl-u').value });
        document.getElementById('t-pl-out').textContent = `PnL: ${r.pnl} (${r.roiPct}%)`;
      } else if (kind === 'pm') {
        const p = HVCalculators.pipCalculator({ lotSize: document.getElementById('t-pm-lot').value, pipSize: document.getElementById('t-pm-pip').value });
        const m = HVCalculators.marginCalculator({ lotSize: document.getElementById('t-pm-lot').value, assetPrice: document.getElementById('t-pm-px').value, leverage: document.getElementById('t-pm-lev').value });
        document.getElementById('t-pm-out').textContent = `Pip Value: ${p.pipValueAccount} | Required Margin: ${m.requiredMargin} (Notional ${m.notionalValue})`;
      } else if (kind === 'ci') {
        const r = HVCalculators.compoundInterest({ principal: document.getElementById('t-ci-p').value, monthlyReturnPct: document.getElementById('t-ci-r').value, months: document.getElementById('t-ci-m').value });
        document.getElementById('t-ci-out').textContent = `Final Balance: ${r.finalBalance} | Net Profit: ${r.totalProfit}`;
      } else if (kind === 'dd') {
        const d = HVCalculators.drawdownCalculator({ peakEquity: document.getElementById('t-dd-pk').value, currentEquity: document.getElementById('t-dd-cur').value });
        const dr = HVCalculators.dailyRiskCalculator({ accountBalance: document.getElementById('t-dd-cur').value, maxDailyLossPct: document.getElementById('t-dd-max').value, riskPerTradePct: document.getElementById('t-dd-tr').value });
        document.getElementById('t-dd-out').textContent = `DD: ${d.drawdownPct}% (Needs +${d.requiredRecoveryPct}% to recover) | Daily Max Loss: ${dr.maxDailyLossAmount} (${dr.maxConsecutiveLossesAllowed} trades max)`;
      } else if (kind === 'fib') {
        const f = HVCalculators.fibonacciRetracement({ swingHigh: document.getElementById('t-fib-h').value, swingLow: document.getElementById('t-fib-l').value, trend: document.getElementById('t-fib-tr').value });
        document.getElementById('t-fib-out').textContent = `Equilibrium: ${f.equilibrium} | OTE: ${f.oteZone} | ` + f.levels.map(x => `${x.label}: ${x.price}`).join(' | ');
      } else if (kind === 'piv') {
        const p = HVCalculators.pivotPoints({ high: document.getElementById('t-piv-h').value, low: document.getElementById('t-piv-l').value, close: document.getElementById('t-piv-c').value });
        document.getElementById('t-piv-out').textContent = `PP: ${p.pp} | R1: ${p.r1}, R2: ${p.r2}, R3: ${p.r3} | S1: ${p.s1}, S2: ${p.s2}, S3: ${p.s3}`;
      } else if (kind === 'ma_rsi') {
        const ma = HVCalculators.movingAverageSummary({ valuesCsv: document.getElementById('t-ma-vals').value });
        const rsi = HVCalculators.rsiHelper({ closesCsv: document.getElementById('t-ma-vals').value });
        document.getElementById('t-ma-out').textContent = `SMA(${ma.count}): ${ma.sma} | EMA(${ma.count}): ${ma.ema} | RSI: ${rsi.rsi} (${rsi.regime})`;
      } else if (kind === 'atr') {
        const a = HVCalculators.atrRiskGuide({ entryPrice: document.getElementById('t-atr-e').value, atrValue: document.getElementById('t-atr-v').value, multiplier: document.getElementById('t-atr-m').value, direction: document.getElementById('t-atr-dir').value });
        document.getElementById('t-atr-out').textContent = `Stop Distance: ${a.stopDistance} | Suggested SL: ${a.suggestedStopLoss} | 2R Target: ${a.twoRTarget}`;
      }
    } catch (err) {
      HVApi.toast(err.message, 'error');
    }
  },

  // 8. TRADING JOURNAL (Lot Size, Setup Type, Emotional State, Edit/Close, Profit Factor & Monthly Breakdown)
  async renderJournal() {
    const main = document.getElementById('dash-main');
    const res = await HVApi.get('journal');
    const s = res.data.stats || {};
    const entries = res.data.entries || [];
    const stratEntries = Object.entries(s.strategy_breakdown || {});
    const monthEntries = Object.entries(s.monthly_breakdown || {});

    main.innerHTML = `
      <h1 style="margin:0 0 6px; font-size:24px;">Trading Journal &amp; Performance</h1>
      <p style="color:var(--text-secondary); margin:0 0 14px;">Log executions, setup quality, and trading psychology. Historical journal metrics never guarantee future profitability.</p>
      ${this.renderEntitlementBanner('trading_journal')}

      <div class="hv-grid-6" style="margin-bottom:16px;">
        <div class="hv-card hv-card-compact"><div class="hv-micro-label">Total Trades</div><div class="hv-metric-value">${s.total_trades || 0}</div></div>
        <div class="hv-card hv-card-compact"><div class="hv-micro-label">Win Rate</div><div class="hv-metric-value">${s.win_rate || 0}%</div></div>
        <div class="hv-card hv-card-compact"><div class="hv-micro-label">Avg R:R</div><div class="hv-metric-value">${s.avg_rr || 0}</div></div>
        <div class="hv-card hv-card-compact"><div class="hv-micro-label">Profit Factor</div><div class="hv-metric-value">${s.profit_factor ?? 0}</div></div>
        <div class="hv-card hv-card-compact"><div class="hv-micro-label">Net PnL</div><div class="hv-metric-value" style="color:${Number(s.net_pnl) >= 0 ? 'var(--bullish)' : 'var(--bearish)'};">${Number(s.net_pnl) >= 0 ? '+' : ''}${s.net_pnl || 0}</div></div>
        <div class="hv-card hv-card-compact"><div class="hv-micro-label">Max Drawdown</div><div class="hv-metric-value">-${s.max_drawdown || 0}</div></div>
      </div>

      <div class="hv-card" style="margin-bottom:16px;">
        <div class="hv-flex-between" style="margin-bottom:12px;">
          <h3 id="j-form-title" style="margin:0;">Record Trade</h3>
          <button type="button" id="j-cancel-edit" class="btn btn-ghost btn-sm" style="display:none;">Cancel Edit</button>
        </div>
        <form id="j-form" class="hv-grid-4" style="gap:10px;">
          <input type="hidden" id="j-edit-id" value="" />
          <input id="j-inst" class="hv-input" placeholder="Instrument (XAUUSD)" required />
          <select id="j-dir" class="hv-select"><option>LONG</option><option>SHORT</option></select>
          <input id="j-tf" class="hv-input" value="15M" placeholder="Timeframe" />
          <input id="j-strat" class="hv-input" value="SMC Order Block" placeholder="Strategy" />
          <input id="j-setup" class="hv-input" placeholder="Setup Type (BOS + FVG)" />
          <input id="j-lot" type="number" step="any" class="hv-input" placeholder="Lot / Qty (e.g. 0.50)" />
          <input id="j-entry" type="number" step="any" class="hv-input" placeholder="Entry Price" required />
          <input id="j-sl" type="number" step="any" class="hv-input" placeholder="Stop Loss" required />
          <input id="j-exit" type="number" step="any" class="hv-input" placeholder="Exit Price" />
          <input id="j-pnl" type="number" step="any" class="hv-input" placeholder="PnL Amount" />
          <select id="j-res" class="hv-select"><option>WIN</option><option>LOSS</option><option>BREAKEVEN</option><option>OPEN</option></select>
          <select id="j-emo" class="hv-select">
            <option value="">Emotion / Mindset</option>
            <option value="Disciplined">Disciplined</option>
            <option value="Calm / Objective">Calm / Objective</option>
            <option value="FOMO">FOMO</option>
            <option value="Impatient">Impatient</option>
            <option value="Revenge Trade">Revenge Trade</option>
          </select>
          <input id="j-notes" class="hv-input" placeholder="Notes / Confluence" style="grid-column:span 3;" />
          <button type="submit" id="j-submit-btn" class="btn btn-primary">Save Trade</button>
        </form>
      </div>

      <div class="hv-table-wrap" style="margin-bottom:18px;">
        <table class="hv-table">
          <thead><tr><th>Date</th><th>Instrument / Setup</th><th>Side / TF</th><th>Entry / SL / Exit</th><th>Lot</th><th>R:R</th><th>PnL</th><th>Result</th><th>Actions</th></tr></thead>
          <tbody>
            ${entries.map(e => `
              <tr>
                <td class="tabular-nums" style="font-size:12px;">${HVApi.escapeHtml(e.traded_at)}</td>
                <td>
                  <strong>${HVApi.escapeHtml(e.instrument)}</strong>
                  <div style="font-size:11px; color:var(--text-muted);">${HVApi.escapeHtml(e.strategy)}${e.setup_type ? ' &bull; ' + HVApi.escapeHtml(e.setup_type) : ''}${e.emotional_state ? ' &bull; ' + HVApi.escapeHtml(e.emotional_state) : ''}</div>
                </td>
                <td><span class="hv-badge ${e.direction === 'LONG' ? 'hv-badge-bullish' : 'hv-badge-bearish'}">${e.direction}</span> <span class="hv-badge">${HVApi.escapeHtml(e.timeframe)}</span></td>
                <td class="tabular-nums">${e.entry_price} / ${e.stop_loss} / ${e.exit_price ?? '—'}</td>
                <td class="tabular-nums">${e.lot_size ?? '—'}</td>
                <td class="tabular-nums">${e.rr_achieved ?? '—'}</td>
                <td class="tabular-nums" style="color:${Number(e.pnl_amount) > 0 ? 'var(--bullish)' : Number(e.pnl_amount) < 0 ? 'var(--bearish)' : ''};">${e.pnl_amount ?? '—'}</td>
                <td><span class="hv-badge">${e.result}</span></td>
                <td style="display:flex; gap:6px;">
                  <button type="button" class="btn btn-secondary btn-sm j-edit-btn" data-id="${e.id}">Edit</button>
                  <button type="button" class="btn btn-ghost btn-sm" onclick="HVApi.del('journal/${e.id}').then(()=>HVDash.renderJournal())">Delete</button>
                </td>
              </tr>
            `).join('') || '<tr><td colspan="9" style="color:var(--text-muted);">No journal entries recorded yet.</td></tr>'}
          </tbody>
        </table>
      </div>

      ${(stratEntries.length || monthEntries.length) ? `
        <div class="hv-grid-2">
          <div class="hv-card">
            <h3 style="margin:0 0 10px; font-size:15px;">Performance by Strategy</h3>
            <div class="hv-table-wrap"><table class="hv-table">
              <thead><tr><th>Strategy</th><th>Trades</th><th>Win %</th><th>Net PnL</th></tr></thead>
              <tbody>
                ${stratEntries.map(([name, st]) => `
                  <tr><td>${HVApi.escapeHtml(name)}</td><td class="tabular-nums">${st.trades}</td><td class="tabular-nums">${st.trades ? Math.round((st.wins / st.trades) * 100) : 0}%</td><td class="tabular-nums">${Math.round(st.net_pnl * 100) / 100}</td></tr>
                `).join('')}
              </tbody>
            </table></div>
          </div>
          <div class="hv-card">
            <h3 style="margin:0 0 10px; font-size:15px;">Monthly Performance Breakdown</h3>
            <div class="hv-table-wrap"><table class="hv-table">
              <thead><tr><th>Month</th><th>Trades</th><th>Win %</th><th>Net PnL</th></tr></thead>
              <tbody>
                ${monthEntries.map(([mo, st]) => `
                  <tr><td>${HVApi.escapeHtml(mo)}</td><td class="tabular-nums">${st.trades}</td><td class="tabular-nums">${st.trades ? Math.round((st.wins / st.trades) * 100) : 0}%</td><td class="tabular-nums">${Math.round(st.net_pnl * 100) / 100}</td></tr>
                `).join('')}
              </tbody>
            </table></div>
          </div>
        </div>
      ` : ''}
    `;

    const resetEdit = () => {
      document.getElementById('j-edit-id').value = '';
      document.getElementById('j-form-title').textContent = 'Record Trade';
      document.getElementById('j-submit-btn').textContent = 'Save Trade';
      document.getElementById('j-cancel-edit').style.display = 'none';
      document.getElementById('j-form').reset();
      document.getElementById('j-tf').value = '15M';
      document.getElementById('j-strat').value = 'SMC Order Block';
    };
    document.getElementById('j-cancel-edit').addEventListener('click', resetEdit);

    document.querySelectorAll('.j-edit-btn').forEach(btn => {
      btn.addEventListener('click', () => {
        const entry = entries.find(x => String(x.id) === String(btn.dataset.id));
        if (!entry) return;
        document.getElementById('j-edit-id').value = entry.id;
        document.getElementById('j-form-title').textContent = `Edit Trade #${entry.id} (${entry.instrument})`;
        document.getElementById('j-submit-btn').textContent = 'Update Trade';
        document.getElementById('j-cancel-edit').style.display = 'inline-flex';
        document.getElementById('j-inst').value = entry.instrument || '';
        document.getElementById('j-dir').value = entry.direction || 'LONG';
        document.getElementById('j-tf').value = entry.timeframe || '15M';
        document.getElementById('j-strat').value = entry.strategy || '';
        document.getElementById('j-setup').value = entry.setup_type || '';
        document.getElementById('j-lot').value = entry.lot_size ?? '';
        document.getElementById('j-entry').value = entry.entry_price ?? '';
        document.getElementById('j-sl').value = entry.stop_loss ?? '';
        document.getElementById('j-exit').value = entry.exit_price ?? '';
        document.getElementById('j-pnl').value = entry.pnl_amount ?? '';
        document.getElementById('j-res').value = entry.result || 'OPEN';
        document.getElementById('j-emo').value = entry.emotional_state || '';
        document.getElementById('j-notes').value = entry.notes || '';
        document.getElementById('j-form').scrollIntoView({ behavior: 'smooth', block: 'center' });
      });
    });

    document.getElementById('j-form').addEventListener('submit', async (ev) => {
      ev.preventDefault();
      const editId = document.getElementById('j-edit-id').value.trim();
      const payload = {
        instrument: document.getElementById('j-inst').value,
        direction: document.getElementById('j-dir').value,
        timeframe: document.getElementById('j-tf').value,
        strategy: document.getElementById('j-strat').value,
        setup_type: document.getElementById('j-setup').value,
        lot_size: document.getElementById('j-lot').value,
        entry_price: document.getElementById('j-entry').value,
        stop_loss: document.getElementById('j-sl').value,
        exit_price: document.getElementById('j-exit').value,
        pnl_amount: document.getElementById('j-pnl').value,
        result: document.getElementById('j-res').value,
        emotional_state: document.getElementById('j-emo').value,
        notes: document.getElementById('j-notes').value,
      };
      try {
        if (editId) {
          await HVApi.patch(`journal/${editId}`, payload);
          HVApi.toast('Journal entry updated.', 'success');
        } else {
          await HVApi.post('journal', payload);
          HVApi.toast('Trade recorded in journal.', 'success');
        }
        await this.refreshEntitlements();
        this.renderJournal();
      } catch (err) { HVApi.toast(err.message, 'error'); }
    });
  },

  // 9. ANALYSIS HISTORY & BOOKMARKS (Search, Filter, Sort, Pagination & Clickable Reports)
  async renderHistory(onlyBookmarks = false, page = 1) {
    const main = document.getElementById('dash-main');
    if (!Array.isArray(this.state.analyses) || this.state.analyses.length === 0 || page === 1) {
      const res = await HVApi.get('ai/analyses?limit=200');
      this.state.analyses = res.data || [];
    }
    const filterState = this.state.historyFilter || { q: '', market: 'ALL', tf: 'ALL', bias: 'ALL', sort: 'newest' };
    this.state.historyFilter = filterState;

    const allMarkets = [...new Set(this.state.analyses.map(a => a.market_code).filter(Boolean))];
    const allTfs = [...new Set(this.state.analyses.map(a => a.timeframe).filter(Boolean))];

    main.innerHTML = `
      <div class="hv-flex-between" style="margin-bottom:14px; flex-wrap:wrap; gap:10px;">
        <div>
          <h1 style="margin:0; font-size:24px;">${onlyBookmarks ? 'Bookmarked Analyses' : 'Analysis History &amp; Saved Reports'}</h1>
          <div style="font-size:12.5px; color:var(--text-muted); margin-top:2px;">Click any analysis item to inspect the full saved report, original chart screenshot, annotations, and actions.</div>
        </div>
        <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
          <div class="hv-tabs">
            <button type="button" class="hv-tab ${!onlyBookmarks ? 'active' : ''}" onclick="HVDash.renderHistory(false, 1)">All Reports (${this.state.analyses.length})</button>
            <button type="button" class="hv-tab ${onlyBookmarks ? 'active' : ''}" onclick="HVDash.renderHistory(true, 1)">Bookmarked</button>
          </div>
          <button type="button" class="btn btn-primary btn-sm" onclick="HVDash.go('analyzer')">+ New Analysis</button>
        </div>
      </div>

      <div class="hv-card hv-card-compact" style="margin-bottom:14px;">
        <div class="hv-grid-4" style="gap:10px;">
          <input id="hist-search" class="hv-input" value="${HVApi.escapeHtml(filterState.q)}" placeholder="Search instrument or question..." />
          <select id="hist-mkt" class="hv-select">
            <option value="ALL">All Markets</option>
            ${allMarkets.map(m => `<option value="${HVApi.escapeHtml(m)}" ${filterState.market === m ? 'selected' : ''}>${HVApi.escapeHtml(m)}</option>`).join('')}
          </select>
          <select id="hist-tf" class="hv-select">
            <option value="ALL">All Timeframes</option>
            ${allTfs.map(t => `<option value="${HVApi.escapeHtml(t)}" ${filterState.tf === t ? 'selected' : ''}>${HVApi.escapeHtml(t)}</option>`).join('')}
          </select>
          <select id="hist-sort" class="hv-select">
            <option value="newest" ${filterState.sort === 'newest' ? 'selected' : ''}>Newest First</option>
            <option value="oldest" ${filterState.sort === 'oldest' ? 'selected' : ''}>Oldest First</option>
          </select>
        </div>
      </div>

      <div class="hv-table-wrap">
        <table class="hv-table">
          <thead><tr><th>Date</th><th>Market / Instrument</th><th>Type / Timeframe</th><th>Bias</th><th>Actions</th></tr></thead>
          <tbody id="hist-tbody"></tbody>
        </table>
      </div>
      <div id="hist-pager" class="hv-flex-between" style="margin-top:12px; font-size:12.5px; color:var(--text-muted);"></div>
    `;

    let curPage = page;
    const drawRows = () => {
      const q = (document.getElementById('hist-search').value || '').trim().toLowerCase();
      const mkt = document.getElementById('hist-mkt').value;
      const tf = document.getElementById('hist-tf').value;
      const sort = document.getElementById('hist-sort').value;
      this.state.historyFilter = { q, market: mkt, tf, sort };

      let list = onlyBookmarks ? this.state.analyses.filter(a => Number(a.is_bookmarked) === 1) : [...this.state.analyses];
      if (mkt !== 'ALL') list = list.filter(a => a.market_code === mkt);
      if (tf !== 'ALL') list = list.filter(a => a.timeframe === tf);
      if (q) {
        list = list.filter(a => (a.instrument + ' ' + a.market_code + ' ' + (a.user_question || '') + ' ' + (a.market_bias || '')).toLowerCase().includes(q));
      }
      if (sort === 'oldest') list.reverse();

      const perPage = 10;
      const total = list.length;
      const totalPages = Math.max(1, Math.ceil(total / perPage));
      curPage = Math.max(1, Math.min(curPage, totalPages));
      const slice = list.slice((curPage - 1) * perPage, curPage * perPage);

      document.getElementById('hist-tbody').innerHTML = slice.map((a) => {
        const safeUuid = HVApi.escapeHtml(a.uuid);
        const biasStr = String(a.market_bias || a.status || '');
        return `
        <tr class="hv-clickable-row" onclick="if(!event.target.closest('button')) HVDash.openHistoryDetail('${safeUuid}', ${onlyBookmarks}, 'history')">
          <td class="tabular-nums" style="font-size:12px;">${HVApi.escapeHtml(a.created_at)}</td>
          <td>
            <strong>${HVApi.escapeHtml(a.instrument)}</strong>
            <span style="font-size:12px; color:var(--text-muted);"> (${HVApi.escapeHtml(a.market_code)})</span>
            ${a.user_question ? `<div style="font-size:11.5px; color:var(--text-muted); margin-top:2px;">Q: ${HVApi.escapeHtml(a.user_question.slice(0, 64))}</div>` : ''}
          </td>
          <td>${a.analysis_type === 'multi_timeframe' ? 'Multi-TF' : 'Single Chart'} &bull; <span class="hv-badge">${HVApi.escapeHtml(a.timeframe)}</span></td>
          <td><span class="hv-badge ${biasStr.toUpperCase().includes('BULL') ? 'hv-badge-bullish' : biasStr.toUpperCase().includes('BEAR') ? 'hv-badge-bearish' : ''}">${HVApi.escapeHtml(biasStr)}</span></td>
          <td style="display:flex; gap:6px; flex-wrap:wrap;">
            <button type="button" class="btn btn-secondary btn-sm" onclick="HVDash.openHistoryDetail('${safeUuid}', ${onlyBookmarks}, 'history')">Open Report</button>
            <button type="button" class="btn btn-ghost btn-sm" title="Bookmark" onclick="HVApi.post('ai/analyses/${safeUuid}/bookmark').then(()=>HVDash.renderHistory(${onlyBookmarks}, ${curPage}))">${Number(a.is_bookmarked) ? '★' : '☆'}</button>
            <button type="button" class="btn btn-danger btn-sm" onclick="HVDash.deleteAnalysis('${safeUuid}', ${onlyBookmarks}, 'history')">Delete</button>
          </td>
        </tr>`;
      }).join('') || `<tr><td colspan="5" style="color:var(--text-muted); padding:20px;">${onlyBookmarks ? 'No matching bookmarked analyses.' : 'No matching saved analyses.'}</td></tr>`;

      const pager = document.getElementById('hist-pager');
      pager.innerHTML = `
        <span>Showing ${slice.length} of ${total} report(s) (Page ${curPage} / ${totalPages})</span>
        <div style="display:flex; gap:6px;">
          <button type="button" id="hp-prev" class="btn btn-secondary btn-sm" ${curPage <= 1 ? 'disabled' : ''}>Prev</button>
          <button type="button" id="hp-next" class="btn btn-secondary btn-sm" ${curPage >= totalPages ? 'disabled' : ''}>Next</button>
        </div>
      `;
      document.getElementById('hp-prev').addEventListener('click', () => { if (curPage > 1) { curPage--; drawRows(); } });
      document.getElementById('hp-next').addEventListener('click', () => { if (curPage < totalPages) { curPage++; drawRows(); } });
    };

    ['hist-search', 'hist-mkt', 'hist-tf', 'hist-sort'].forEach(id => {
      document.getElementById(id).addEventListener(id === 'hist-search' ? 'input' : 'change', () => {
        curPage = 1;
        drawRows();
      });
    });
    drawRows();
  },

  async openHistoryDetail(uuid, onlyBookmarks = false, returnTo = 'history') {
    const main = document.getElementById('dash-main');
    if (window.location.hash !== '#history/' + uuid) {
      this.state.currentView = 'history';
      window.location.hash = 'history/' + uuid;
    }
    main.innerHTML = '<div class="hv-card"><div class="hv-micro-label">Loading complete saved analysis report...</div></div>';
    try {
      const res = await HVApi.get(`ai/analyses/${uuid}`);
      const a = res.data;
      const backLabel = returnTo === 'overview' ? 'Back to Dashboard Overview' : 'Back to Analysis History';
      const backFn = () => {
        if (returnTo === 'overview') {
          this.go('overview');
        } else {
          this.go(onlyBookmarks ? 'bookmarks' : 'history');
        }
      };

      if (a.analysis_type === 'single_chart' && a.report) {
        this.renderAnalysisReport({
          analysis_uuid: a.uuid,
          instrument: a.instrument,
          market_code: a.market_code,
          timeframe: a.timeframe,
          chart_platform: a.chart_platform || 'TradingView',
          analysis_depth: a.analysis_depth,
          model_used: a.model_used,
          user_question: a.user_question || a.report?.user_question || '',
          created_at: a.created_at,
          image_url: a.image_url,
          report: a.report,
          assistant_thread_uuid: a.assistant_thread_uuid || '',
          follow_up_messages: a.follow_up_messages || [],
        }, main, {
          onBack: backFn,
          backLabel,
          onlyBookmarks,
          returnTo,
          onDelete: () => this.deleteAnalysis(a.uuid, onlyBookmarks, returnTo),
        });
      } else {
        const c = a.report || {};
        const frames = Array.isArray(a.mtf_breakdown) ? a.mtf_breakdown : [];
        main.innerHTML = `
          <div class="hv-card" style="margin-bottom:16px;">
            <div class="hv-flex-between" style="flex-wrap:wrap; gap:10px; margin-bottom:14px;">
              <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                <button type="button" id="mtf-back-btn" class="btn btn-secondary btn-sm">← ${HVApi.escapeHtml(backLabel)}</button>
                <div>
                  <h2 style="margin:0; font-size:20px;">${HVApi.escapeHtml(a.instrument)} (${HVApi.escapeHtml(a.timeframe)}) — Multi-Timeframe Report</h2>
                  <div style="font-size:12px; color:var(--text-muted);">${HVApi.escapeHtml(a.market_code)} • ${HVApi.escapeHtml(a.created_at)}</div>
                </div>
              </div>
              <div style="display:flex; gap:6px; flex-wrap:wrap;">
                ${a.image_url ? `<button type="button" class="btn btn-secondary btn-sm" onclick="HVDash.openImageModal('${HVApi.escapeHtml(a.image_url)}', '${HVApi.escapeHtml(a.instrument)} Primary Chart')">Open Original Chart</button>` : ''}
                <button type="button" class="btn btn-danger btn-sm" onclick="HVDash.deleteAnalysis('${HVApi.escapeHtml(a.uuid)}', ${onlyBookmarks}, '${HVApi.escapeHtml(returnTo)}')">Delete</button>
              </div>
            </div>
            <div class="hv-grid-2" style="gap:12px;">
              <div><div class="hv-micro-label">Higher Timeframe Bias</div><p style="margin:4px 0 0;">${HVApi.escapeHtml(c.higher_timeframe_bias || 'Not Identifiable from the uploaded chart.')}</p></div>
              <div><div class="hv-micro-label">Alignment Status</div><p style="margin:4px 0 0;"><span class="hv-badge hv-badge-info">${HVApi.escapeHtml(c.alignment_status || 'NEUTRAL')}</span></p></div>
              <div><div class="hv-micro-label">Intermediate Structure</div><p style="margin:4px 0 0;">${HVApi.escapeHtml(c.intermediate_market_structure || 'Not Identifiable from the uploaded chart.')}</p></div>
              <div><div class="hv-micro-label">Lower Timeframe Structure</div><p style="margin:4px 0 0;">${HVApi.escapeHtml(c.lower_timeframe_structure || 'Not Identifiable from the uploaded chart.')}</p></div>
              <div><div class="hv-micro-label">Liquidity Alignment</div><p style="margin:4px 0 0;">${HVApi.escapeHtml(c.liquidity_alignment || 'Not Identifiable from the uploaded chart.')}</p></div>
              <div><div class="hv-micro-label">Overall Observation</div><p style="margin:4px 0 0;">${HVApi.escapeHtml(c.overall_market_observation || '')}</p></div>
            </div>
          </div>
          ${frames.length ? `
            <div class="hv-grid-2" style="gap:16px;">
              ${frames.map(f => `
                <div class="hv-card">
                  <div class="hv-flex-between" style="margin-bottom:10px;">
                    <strong>Timeframe: ${HVApi.escapeHtml(f.timeframe)}</strong>
                    ${f.image_url ? `<button type="button" class="btn btn-secondary btn-sm" onclick="HVDash.openImageModal('${HVApi.escapeHtml(f.image_url)}', '${HVApi.escapeHtml(a.instrument)} ${HVApi.escapeHtml(f.timeframe)}')">Open Chart</button>` : ''}
                  </div>
                  ${f.image_url ? `<img src="${HVApi.escapeHtml(f.image_url)}" alt="${HVApi.escapeHtml(f.timeframe)} Chart" style="width:100%; max-height:220px; object-fit:contain; border-radius:6px; cursor:zoom-in; background:#050506; margin-bottom:10px;" onclick="HVDash.openImageModal('${HVApi.escapeHtml(f.image_url)}', '${HVApi.escapeHtml(a.instrument)} ${HVApi.escapeHtml(f.timeframe)}')" />` : ''}
                  <div style="font-size:12.5px; color:var(--text-secondary);">${HVApi.escapeHtml(f.analysis?.market_structure_summary || '')}</div>
                </div>
              `).join('')}
            </div>
          ` : ''}
        `;
        document.getElementById('mtf-back-btn').addEventListener('click', backFn);
      }
      window.scrollTo({ top: 0, behavior: 'smooth' });
    } catch (err) {
      main.innerHTML = `<div class="hv-card hv-banner-error">${HVApi.escapeHtml(err.message)} <button type="button" class="btn btn-secondary btn-sm" style="margin-left:10px;" onclick="HVDash.go('history')">Back to History</button></div>`;
    }
  },

  async deleteAnalysis(uuid, onlyBookmarks = false, returnTo = 'history') {
    if (!window.confirm('Delete this saved chart analysis report permanently?')) {
      return;
    }
    try {
      await HVApi.del(`ai/analyses/${uuid}`);
      HVApi.toast('Analysis report deleted.', 'success');
      if (returnTo === 'overview') {
        await this.go('overview');
      } else {
        await this.go(onlyBookmarks ? 'bookmarks' : 'history');
      }
    } catch (err) {
      HVApi.toast(err.message, 'error');
    }
  },

  // 10. ECONOMIC CALENDAR (Date/Currency/Impact Filters + Timestamp Separation)
  async renderCalendar() {
    const main = document.getElementById('dash-main');
    const res = await HVApi.get('market/economic-calendar');
    const d = res.data;
    const events = Array.isArray(d.events) ? d.events : [];
    const countries = [...new Set(events.map(ev => ev.country).filter(Boolean))];

    main.innerHTML = `
      <div class="hv-flex-between" style="margin-bottom:8px; flex-wrap:wrap; gap:8px;">
        <div>
          <h1 style="margin:0 0 4px; font-size:24px;">Economic Calendar &amp; Macro Events</h1>
          <p style="color:var(--text-secondary); margin:0;">Published macroeconomic schedule clearly separated from AI chart interpretation.</p>
        </div>
        <span class="hv-badge">Refreshed: ${HVApi.escapeHtml(new Date().toISOString().slice(0, 16).replace('T', ' ') + ' UTC')}</span>
      </div>
      ${!d.connected ? `<div class="hv-banner hv-banner-paid" style="margin-bottom:16px;">${HVApi.escapeHtml(d.message)}</div>` : ''}

      <div class="hv-card hv-card-compact" style="margin-bottom:14px;">
        <div class="hv-grid-3" style="gap:10px;">
          <input id="cal-search" class="hv-input" placeholder="Search event name..." />
          <select id="cal-country" class="hv-select">
            <option value="ALL">All Countries / Currencies</option>
            ${countries.map(c => `<option value="${HVApi.escapeHtml(c)}">${HVApi.escapeHtml(c)}</option>`).join('')}
          </select>
          <select id="cal-impact" class="hv-select">
            <option value="ALL">All Impact Levels</option>
            <option value="HIGH">HIGH Impact Only</option>
            <option value="MEDIUM">MEDIUM Impact</option>
            <option value="LOW">LOW Impact</option>
          </select>
        </div>
      </div>

      <div class="hv-table-wrap">
        <table class="hv-table">
          <thead><tr><th>Date/Time (UTC)</th><th>Country</th><th>Event</th><th>Impact</th><th>Previous</th><th>Forecast</th><th>Actual</th></tr></thead>
          <tbody id="cal-tbody"></tbody>
        </table>
      </div>
    `;

    const drawCal = () => {
      const q = (document.getElementById('cal-search').value || '').trim().toLowerCase();
      const country = document.getElementById('cal-country').value;
      const impact = document.getElementById('cal-impact').value;
      const filtered = events.filter(ev => {
        if (country !== 'ALL' && ev.country !== country) return false;
        if (impact !== 'ALL' && String(ev.impact || '').toUpperCase() !== impact) return false;
        if (q && !String(ev.event || '').toLowerCase().includes(q)) return false;
        return true;
      });
      document.getElementById('cal-tbody').innerHTML = filtered.map(ev => `
        <tr>
          <td class="tabular-nums">${HVApi.escapeHtml(ev.datetime_utc)}</td>
          <td>${HVApi.escapeHtml(ev.country)}</td>
          <td><strong>${HVApi.escapeHtml(ev.event)}</strong></td>
          <td><span class="hv-badge ${ev.impact === 'HIGH' ? 'hv-badge-bearish' : ev.impact === 'MEDIUM' ? 'hv-badge-warning' : ''}">${HVApi.escapeHtml(ev.impact)}</span></td>
          <td class="tabular-nums">${HVApi.escapeHtml(ev.previous)}</td>
          <td class="tabular-nums">${HVApi.escapeHtml(ev.forecast)}</td>
          <td class="tabular-nums">${HVApi.escapeHtml(ev.actual)}</td>
        </tr>
      `).join('') || `<tr><td colspan="7" style="color:var(--text-muted);">${d.connected ? 'No events match selected filters.' : 'Connect FINNHUB_API_KEY or TRADING_ECONOMICS_KEY in .env to stream live calendar events.'}</td></tr>`;
    };
    ['cal-search', 'cal-country', 'cal-impact'].forEach(id => {
      document.getElementById(id).addEventListener(id === 'cal-search' ? 'input' : 'change', drawCal);
    });
    drawCal();
  },

  // 11. NOTIFICATIONS & BROWSER WEB PUSH CENTER
  urlBase64ToUint8Array(base64String) {
    const padding = '='.repeat((4 - (base64String.length % 4)) % 4);
    const base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
    const rawData = window.atob(base64);
    const outputArray = new Uint8Array(rawData.length);
    for (let i = 0; i < rawData.length; ++i) {
      outputArray[i] = rawData.charCodeAt(i);
    }
    return outputArray;
  },

  async enableBrowserPush() {
    if (!('Notification' in window) || !('serviceWorker' in navigator) || !('PushManager' in window)) {
      HVApi.toast('Browser push notifications are not supported in this browser.', 'error');
      return;
    }
    const btn = document.getElementById('push-enable-btn');
    if (btn) { btn.disabled = true; btn.textContent = 'Enabling...'; }
    try {
      const vapidRes = await HVApi.get('push/vapid-public-key');
      const vData = vapidRes.data || {};
      if (!vData.configured || !vData.public_key) {
        HVApi.toast('Browser push keys are not configured yet on the server.', 'error');
        return;
      }

      // Request permission strictly inside explicit user click gesture
      const perm = await Notification.requestPermission();
      if (perm !== 'granted') {
        HVApi.toast(perm === 'denied' ? 'Browser notifications were blocked. Allow them in browser site settings.' : 'Notification permission was dismissed.', 'error');
        await this.renderNotifications();
        return;
      }

      const reg = await navigator.serviceWorker.register('/sw.js', { scope: '/' });
      await navigator.serviceWorker.ready;

      let sub = await reg.pushManager.getSubscription();
      const appServerKey = this.urlBase64ToUint8Array(vData.public_key);
      if (sub) {
        // Refresh existing subscription if needed
        const existingKey = sub.options?.applicationServerKey ? new Uint8Array(sub.options.applicationServerKey) : null;
        const sameKey = existingKey && existingKey.length === appServerKey.length && existingKey.every((v, idx) => v === appServerKey[idx]);
        if (!sameKey) {
          await sub.unsubscribe();
          sub = null;
        }
      }
      if (!sub) {
        sub = await reg.pushManager.subscribe({
          userVisibleOnly: true,
          applicationServerKey: appServerKey,
        });
      }

      await HVApi.post('push/subscribe', { subscription: sub.toJSON() });
      HVApi.toast('Browser push notifications enabled for this device.', 'success');
      await this.renderNotifications();
    } catch (err) {
      HVApi.toast(err.message || 'Unable to enable browser push notifications.', 'error');
    } finally {
      if (btn) { btn.disabled = false; btn.textContent = 'Enable Browser Push'; }
    }
  },

  async disableBrowserPush() {
    try {
      let endpoint = '';
      if ('serviceWorker' in navigator) {
        const reg = await navigator.serviceWorker.getRegistration('/');
        const sub = reg ? await reg.pushManager.getSubscription() : null;
        if (sub) {
          endpoint = sub.endpoint || '';
          await sub.unsubscribe();
        }
      }
      await HVApi.post('push/unsubscribe', { endpoint });
      HVApi.toast('Browser push notifications disabled for this device.', 'success');
      await this.renderNotifications();
    } catch (err) {
      HVApi.toast(err.message || 'Unable to unsubscribe browser push.', 'error');
    }
  },

  async renderNotifications() {
    const main = document.getElementById('dash-main');
    const [res, pushRes] = await Promise.all([
      HVApi.get('notifications'),
      HVApi.get('push/status').catch(() => ({ data: { vapid: { configured: false }, active_count: 0, subscriptions: [] } })),
    ]);

    const payload = res.data || {};
    const items = Array.isArray(payload) ? payload : (payload.items || []);
    const unread = Number(payload.unread_count ?? items.filter(x => Number(x.is_read) === 0).length);
    this.setNotifBadge(unread);

    const pushData = pushRes.data || {};
    const vapidCfg = pushData.vapid || {};
    const supported = ('Notification' in window) && ('serviceWorker' in navigator) && ('PushManager' in window);
    const browserPerm = supported && typeof Notification !== 'undefined' ? Notification.permission : 'unsupported';
    let localSubActive = false;
    if (supported && navigator.serviceWorker) {
      try {
        const reg = await navigator.serviceWorker.getRegistration('/');
        localSubActive = Boolean(reg && await reg.pushManager.getSubscription());
      } catch {}
    }

    main.innerHTML = `
      <div class="hv-flex-between" style="margin-bottom:16px; flex-wrap:wrap; gap:10px;">
        <div>
          <h1 style="margin:0 0 4px; font-size:24px;">Notification Center</h1>
          <div style="font-size:13px; color:var(--text-secondary);">In-app trading signal alerts, platform updates &amp; browser push settings.</div>
        </div>
        <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
          <span class="hv-badge ${unread > 0 ? 'hv-badge-info' : ''}">${unread} Unread</span>
          <button type="button" class="btn btn-secondary btn-sm" id="notif-refresh-btn">Refresh</button>
          <button type="button" class="btn btn-secondary btn-sm" id="notif-read-all-btn" ${unread === 0 ? 'disabled' : ''}>Mark All Read</button>
        </div>
      </div>

      <section class="fv-section-card" style="margin-bottom:18px;">
        <div class="hv-flex-between" style="flex-wrap:wrap; gap:12px;">
          <div>
            <div style="display:flex; align-items:center; gap:8px; margin-bottom:4px; flex-wrap:wrap;">
              <strong style="font-size:15px;">Browser Push Notifications</strong>
              <span class="hv-badge ${localSubActive ? 'hv-badge-bullish' : (browserPerm === 'denied' ? 'hv-badge-bearish' : 'hv-badge-warning')}">
                ${!supported ? 'UNSUPPORTED' : (localSubActive ? 'ACTIVE ON THIS DEVICE' : (browserPerm === 'denied' ? 'BLOCKED IN BROWSER' : 'NOT ENABLED'))}
              </span>
              <span class="hv-badge">${Number(pushData.active_count || 0)} Active Subscription(s)</span>
            </div>
            <div style="font-size:12.5px; color:var(--text-muted);">
              ${!supported
                ? 'Your current browser does not support Web Push / Service Workers.'
                : (!vapidCfg.configured
                  ? 'Server Web Push keys are awaiting administrator configuration.'
                  : 'Receive real-time alerts when trading signals are published, updated, closed, or cancelled — even when this tab is in the background.')}
            </div>
          </div>
          <div style="display:flex; gap:8px; flex-wrap:wrap; align-items:center;">
            ${supported && vapidCfg.configured ? `
              <button type="button" id="push-enable-btn" class="btn btn-primary btn-sm">${localSubActive ? 'Refresh Subscription' : 'Enable Browser Push'}</button>
              ${(localSubActive || Number(pushData.active_count || 0) > 0) ? `<button type="button" id="push-disable-btn" class="btn btn-ghost btn-sm" style="color:var(--bearish);">Unsubscribe</button>` : ''}
            ` : ''}
          </div>
        </div>
      </section>

      <div class="hv-card" id="notif-history-card">
        ${items.length ? items.map(n => {
          const isRead = Number(n.is_read) === 1;
          const typeLabel = String(n.notification_type || n.category || 'system').replace(/_/g, ' ').toUpperCase();
          const typeClass = (n.notification_type === 'signal' || n.notification_type === 'alert') ? 'hv-badge-bullish' : (n.notification_type === 'signal_update' ? 'hv-badge-info' : '');
          return `
            <div class="hv-notif-row" style="padding:13px 4px; border-bottom:1px solid var(--border-subtle); opacity:${isRead ? 0.72 : 1};">
              <div class="hv-flex-between" style="gap:8px; flex-wrap:wrap; margin-bottom:4px;">
                <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                  ${!isRead ? '<span style="width:7px; height:7px; border-radius:50%; background:var(--accent); display:inline-block;"></span>' : ''}
                  <strong>${HVApi.escapeHtml(n.title)}</strong>
                  <span class="hv-badge ${typeClass}" style="font-size:10px;">${HVApi.escapeHtml(typeLabel)}</span>
                </div>
                <span class="tabular-nums" style="font-size:11.5px; color:var(--text-muted);">${HVApi.escapeHtml(n.created_at)} UTC</span>
              </div>
              <div style="font-size:13px; color:var(--text-secondary); margin:4px 0 8px; white-space:pre-wrap; line-height:1.5;">${HVApi.escapeHtml(n.message)}</div>
              <div style="display:flex; gap:8px; flex-wrap:wrap; align-items:center;">
                ${n.destination_url ? `<button type="button" class="btn btn-secondary btn-sm notif-open-btn" data-nid="${Number(n.id)}" data-url="${HVApi.escapeHtml(n.destination_url)}" data-read="${isRead ? '1' : '0'}">Open Destination &rarr;</button>` : ''}
                ${!isRead ? `<button type="button" class="btn btn-ghost btn-sm notif-mark-read-btn" data-nid="${Number(n.id)}">Mark Read</button>` : '<span style="font-size:11.5px; color:var(--text-muted);">Read</span>'}
              </div>
            </div>`;
        }).join('') : '<div style="padding:18px 0; color:var(--text-muted);">No notifications yet.</div>'}
      </div>
    `;

    document.getElementById('notif-refresh-btn')?.addEventListener('click', () => this.renderNotifications());
    document.getElementById('notif-read-all-btn')?.addEventListener('click', async () => {
      await HVApi.post('notifications/read-all', {});
      HVApi.toast('All notifications marked as read.', 'success');
      await this.renderNotifications();
    });
    document.getElementById('push-enable-btn')?.addEventListener('click', () => this.enableBrowserPush());
    document.getElementById('push-disable-btn')?.addEventListener('click', () => this.disableBrowserPush());

    document.querySelectorAll('.notif-open-btn').forEach(btn => {
      btn.addEventListener('click', () => {
        this.openNotificationItem(Number(btn.dataset.nid), btn.dataset.url || '', btn.dataset.read === '1');
      });
    });
    document.querySelectorAll('.notif-mark-read-btn').forEach(btn => {
      btn.addEventListener('click', async () => {
        const resRead = await HVApi.post(`notifications/${Number(btn.dataset.nid)}/read`, {});
        this.setNotifBadge(resRead.data?.unread_count ?? 0);
        await this.renderNotifications();
      });
    });
  },

  // TRADING SIGNALS MODULE — Two Clean Independent Sections: All Signals (Unified Feed) & AI Market Signals
  async renderSignals(defaultTab) {
    const main = document.getElementById('dash-main');
    if (defaultTab) this.state.signalsTab = defaultTab;
    let activeTab = this.state.signalsTab || 'all-signals';
    if (activeTab === 'live-feed' || activeTab === 'admin-signals') activeTab = 'all-signals';
    this.state.signalsTab = activeTab;
    this.state.unifiedFeedPage = this.state.unifiedFeedPage || 1;
    if (this.state.signalsPollTimer) {
      clearInterval(this.state.signalsPollTimer);
      this.state.signalsPollTimer = null;
    }
    if (this.state.terminalPollTimer) {
      clearInterval(this.state.terminalPollTimer);
      this.state.terminalPollTimer = null;
    }

    main.innerHTML = `
      <div class="hv-flex-between" style="margin-bottom:12px; flex-wrap:wrap; gap:10px;">
        <div>
          <h1 style="margin:0 0 4px; font-size:24px;">Trading Signals</h1>
          <p style="color:var(--text-secondary); margin:0; font-size:13.5px;">Chronological Trading Signals feed and real-time market-data AI signal evaluation.</p>
        </div>
        <span class="hv-badge" id="sig-sync-indicator" style="font-size:11.5px;">Real-Time Sync Ready</span>
      </div>
      ${this.renderEntitlementBanner('trading_signals')}

      <div class="fv-sig-tabs" role="tablist" aria-label="Trading Signals Sections">
        <button type="button" class="fv-sig-tab ${activeTab === 'all-signals' ? 'active' : ''}" data-sig-tab="all-signals" role="tab">All Signals</button>
        <button type="button" class="fv-sig-tab ${activeTab === 'ai-signals' ? 'active' : ''}" data-sig-tab="ai-signals" role="tab">AI Market Signals</button>
      </div>

      <div id="sig-tab-body">
        <div class="hv-card"><div class="hv-micro-label">Loading section...</div></div>
      </div>
    `;

    document.querySelectorAll('[data-sig-tab]').forEach(btn => {
      btn.addEventListener('click', () => {
        const next = btn.dataset.sigTab || 'all-signals';
        this.state.signalsTab = next;
        document.querySelectorAll('[data-sig-tab]').forEach(b => b.classList.toggle('active', b === btn));
        this.loadActiveSignalsTab(next, true);
      });
    });

    await this.loadActiveSignalsTab(activeTab, true);

    // Reliable real-time polling every 10s while the user remains on the Trading Signals module
    this.state.signalsPollTimer = setInterval(() => {
      if (this.state.currentView === 'signals') {
        this.loadActiveSignalsTab(this.state.signalsTab || 'all-signals', false);
      }
    }, 10000);
  },

  async loadActiveSignalsTab(tab, showLoader = false) {
    if (tab === 'ai-signals') {
      await this.renderAiMarketSignalsTab(showLoader);
    } else {
      await this.renderUnifiedSignalsTab(showLoader);
    }
    const ind = document.getElementById('sig-sync-indicator');
    if (ind) {
      ind.textContent = 'Synced ' + new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' });
    }
  },

  async renderUnifiedSignalsTab(showLoader) {
    const container = document.getElementById('sig-tab-body');
    if (!container) return;

    if (showLoader || !document.getElementById('uf-grid')) {
      container.innerHTML = `
        <section class="fv-section-card" style="margin-bottom:14px;">
          <div class="hv-flex-between" style="flex-wrap:wrap; gap:10px;">
            <div style="display:flex; gap:8px; flex-wrap:wrap; flex:1;">
              <input id="uf-search" class="hv-input" style="min-width:220px; flex:1; max-width:360px;" placeholder="Search symbols, trade levels, or messages..." value="${HVApi.escapeHtml(this.state.unifiedFeedQuery || '')}" />
              <select id="uf-dir-filter" class="hv-select" style="width:120px;"><option value="ALL">All Sides</option><option value="BUY">BUY</option><option value="SELL">SELL</option></select>
              <select id="uf-st-filter" class="hv-select" style="width:135px;"><option value="ALL">All Status</option><option value="LIVE">LIVE</option><option value="CLOSED">CLOSED</option><option value="INVALIDATED">INVALIDATED</option><option value="EXPIRED">EXPIRED</option></select>
            </div>
            <button type="button" id="uf-refresh-btn" class="btn btn-secondary btn-sm">Refresh</button>
          </div>
        </section>
        <div id="uf-grid" style="display:flex; flex-direction:column; gap:12px;">
          <div class="hv-card"><div class="hv-micro-label">Loading All Signals...</div></div>
        </div>
        <div id="uf-pagination" class="hv-flex-between" style="margin-top:14px;"></div>
      `;

      document.getElementById('uf-search')?.addEventListener('input', (ev) => {
        this.state.unifiedFeedQuery = ev.target.value;
        this.state.unifiedFeedPage = 1;
        clearTimeout(this._ufDeb);
        this._ufDeb = setTimeout(() => this.fetchUnifiedFeedRows(), 280);
      });
      ['uf-dir-filter', 'uf-st-filter'].forEach(id => {
        document.getElementById(id)?.addEventListener('change', () => {
          this.state.unifiedFeedPage = 1;
          this.fetchUnifiedFeedRows();
        });
      });
      document.getElementById('uf-refresh-btn')?.addEventListener('click', () => this.fetchUnifiedFeedRows());
    }

    await this.fetchUnifiedFeedRows();
  },

  async fetchUnifiedFeedRows() {
    const grid = document.getElementById('uf-grid');
    const pagEl = document.getElementById('uf-pagination');
    if (!grid) return;

    try {
      const qs = new URLSearchParams({
        q: (this.state.unifiedFeedQuery || '').trim(),
        direction: document.getElementById('uf-dir-filter')?.value || 'ALL',
        trade_status: document.getElementById('uf-st-filter')?.value || 'ALL',
        page: String(this.state.unifiedFeedPage || 1),
        limit: '15',
      });
      const res = await HVApi.get('signals/unified-feed?' + qs.toString());
      const items = res.data?.items || [];
      const pag = res.data?.pagination || { page: 1, total_pages: 1, total: 0 };

      grid.innerHTML = items.map(it => {
        if (it.item_kind === 'structured') {
          const dir = String(it.direction || 'BUY').toUpperCase();
          const life = String(it.lifecycle_status || 'LIVE').toUpperCase();
          const dirBadge = (dir === 'BUY' || dir === 'LONG') ? 'hv-badge-bullish' : 'hv-badge-bearish';
          const lifeBadge = life === 'LIVE' ? 'hv-badge-bullish' : (life === 'INVALIDATED' ? 'hv-badge-bearish' : (life === 'CLOSED' ? 'hv-badge-info' : ''));
          const tps = [it.take_profit_1, it.take_profit_2, it.take_profit_3].filter(Boolean).join(' / ') || '—';

          return `
            <article class="hv-card" data-signal-uuid="${HVApi.escapeHtml(it.uuid)}" style="${it.is_pinned ? 'border-color:rgba(34, 197, 94, 0.45);' : ''}">
              <div class="hv-flex-between" style="margin-bottom:10px; flex-wrap:wrap; gap:8px;">
                <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                  <strong style="font-size:17px;">${HVApi.escapeHtml(it.instrument)}</strong>
                  <span class="hv-badge">${HVApi.escapeHtml(it.timeframe)}</span>
                  <span style="font-size:12px; color:var(--text-muted);">${HVApi.escapeHtml(it.market_code)}</span>
                </div>
                <div style="display:flex; gap:6px; align-items:center;">
                  <span class="hv-badge ${dirBadge}">${HVApi.escapeHtml(dir)}</span>
                  <span class="hv-badge ${lifeBadge}">${HVApi.escapeHtml(life)}</span>
                </div>
              </div>

              <div class="hv-grid-4" style="gap:8px; padding:10px; background:var(--bg-canvas); border:1px solid var(--border-subtle); border-radius:6px; margin-bottom:10px;">
                <div><div class="hv-micro-label">${it.entry_zone ? 'Entry Zone' : 'Entry Price'}</div><div class="tabular-nums" style="font-weight:600; font-size:12.5px;">${HVApi.escapeHtml(it.entry_zone || it.entry_price || '—')}</div></div>
                <div><div class="hv-micro-label">Stop Loss</div><div class="tabular-nums" style="font-weight:600; font-size:12.5px; color:var(--bearish);">${HVApi.escapeHtml(it.stop_loss || '—')}</div></div>
                <div><div class="hv-micro-label">Take Profit</div><div class="tabular-nums" style="font-weight:600; font-size:12.5px; color:var(--bullish);">${HVApi.escapeHtml(tps)}</div></div>
                <div><div class="hv-micro-label">Risk : Reward</div><div class="tabular-nums" style="font-weight:600; font-size:12.5px;">${HVApi.escapeHtml(it.risk_reward_ratio || '—')}</div></div>
              </div>

              ${it.media_url ? `<div style="margin-bottom:10px;"><img src="${HVApi.escapeHtml(it.media_url)}" alt="${HVApi.escapeHtml(it.instrument)} chart" style="max-height:260px; width:100%; object-fit:contain; border-radius:6px; border:1px solid var(--border-subtle); background:#050506; cursor:zoom-in;" onclick="HVDash.openLightbox('${HVApi.escapeHtml(it.media_url)}', '${HVApi.escapeHtml(it.instrument)} (${HVApi.escapeHtml(it.timeframe)})')" /></div>` : ''}
              ${it.analysis_text ? `<div style="font-size:13.5px; color:var(--text-primary); margin:0 0 8px; white-space:pre-wrap; line-height:1.58;">${HVApi.escapeHtml(it.analysis_text)}</div>` : ''}
              ${it.risk_note ? `<div style="font-size:11.5px; color:var(--text-muted); margin-bottom:8px;">Risk Warning: ${HVApi.escapeHtml(it.risk_note)}</div>` : ''}

              <div class="hv-flex-between" style="font-size:11.5px; color:var(--text-muted); padding-top:8px; border-top:1px solid var(--border-subtle); flex-wrap:wrap; gap:6px;">
                <span class="tabular-nums">${HVApi.escapeHtml(it.timestamp_utc)} UTC</span>
                <button type="button" class="btn btn-secondary btn-sm" onclick="HVDash.go('tools')">Position Calculator</button>
              </div>
            </article>`;
        }

        // Plain / media message card — strictly zero origin/source/sender labels displayed
        const bodyText = [it.message_text, it.caption_text].filter(Boolean).join('\n\n');
        let mediaHtml = '';
        if (it.media_url && it.media_type === 'image') {
          mediaHtml = `<div style="margin-top:10px;"><img src="${HVApi.escapeHtml(it.media_url)}" alt="Signal attachment" style="max-height:280px; border-radius:6px; border:1px solid var(--border-subtle); cursor:zoom-in;" onclick="HVDash.openLightbox('${HVApi.escapeHtml(it.media_url)}', 'Signal Chart Attachment')" /></div>`;
        } else if (it.media_url && it.media_type === 'document') {
          mediaHtml = `<div style="margin-top:10px;"><a href="${HVApi.escapeHtml(it.media_url)}" target="_blank" rel="noopener" class="btn btn-secondary btn-sm">Open ${HVApi.escapeHtml(it.media_filename || 'Document')}</a></div>`;
        } else if (it.media_type && it.media_type !== 'none') {
          mediaHtml = `<div style="margin-top:8px; font-size:12px; color:var(--text-muted);">[${HVApi.escapeHtml(String(it.media_type).toUpperCase())} attachment${it.media_filename ? ': ' + HVApi.escapeHtml(it.media_filename) : ''}]</div>`;
        }

        return `
          <article class="hv-card">
            ${bodyText ? `<div style="font-size:13.5px; color:var(--text-primary); white-space:pre-wrap; line-height:1.58;">${HVApi.escapeHtml(bodyText)}</div>` : '<div style="font-size:12.5px; color:var(--text-muted);">(Media attachment)</div>'}
            ${mediaHtml}
            <div class="hv-flex-between" style="font-size:11.5px; color:var(--text-muted); margin-top:10px; padding-top:8px; border-top:1px solid var(--border-subtle);">
              <span class="tabular-nums">${HVApi.escapeHtml(it.timestamp_utc)} UTC</span>
            </div>
          </article>`;
      }).join('') || `
        <div class="hv-card" style="color:var(--text-muted);">
          <strong style="display:block; color:var(--text-primary); margin-bottom:6px;">No Signals Published Yet</strong>
          <span style="font-size:13px;">Updates and signals will appear here in chronological order as soon as they arrive.</span>
        </div>`;

      if (this.state.focusSignalUuid) {
        const focusEl = grid.querySelector(`[data-signal-uuid="${CSS.escape ? CSS.escape(this.state.focusSignalUuid) : this.state.focusSignalUuid}"]`);
        if (focusEl) {
          focusEl.style.borderColor = 'var(--accent)';
          focusEl.style.boxShadow = '0 0 0 2px rgba(34, 197, 94, 0.25)';
          focusEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
          this.state.focusSignalUuid = '';
        }
      }

      if (pagEl) {
        pagEl.innerHTML = `
          <span style="font-size:12px; color:var(--text-muted);">Page ${pag.page} of ${pag.total_pages} (${pag.total} total)</span>
          <div style="display:flex; gap:8px;">
            <button type="button" class="btn btn-secondary btn-sm" id="uf-prev-btn" ${pag.page <= 1 ? 'disabled' : ''}>Previous</button>
            <button type="button" class="btn btn-secondary btn-sm" id="uf-next-btn" ${pag.page >= pag.total_pages ? 'disabled' : ''}>Next</button>
          </div>`;
        document.getElementById('uf-prev-btn')?.addEventListener('click', () => {
          if (this.state.unifiedFeedPage > 1) { this.state.unifiedFeedPage--; this.fetchUnifiedFeedRows(); }
        });
        document.getElementById('uf-next-btn')?.addEventListener('click', () => {
          if (this.state.unifiedFeedPage < pag.total_pages) { this.state.unifiedFeedPage++; this.fetchUnifiedFeedRows(); }
        });
      }
    } catch (err) {
      grid.innerHTML = `<div class="hv-card hv-banner-error">${HVApi.escapeHtml(err.message)}</div>`;
    }
  },

  renderSignalCardItem(s, originBadgeHtml, extraFooterNote = '') {
    const cls = String(s.signal_classification || s.direction || 'BUY').toUpperCase();
    const life = String(s.lifecycle_status || 'LIVE').toUpperCase();
    const conds = Array.isArray(s.technical_conditions) ? s.technical_conditions : [];
    const clsBadge = (cls === 'BUY' || cls === 'LONG') ? 'hv-badge-bullish' : (cls === 'SELL' || cls === 'SHORT') ? 'hv-badge-bearish' : 'hv-badge-warning';
    const lifeBadge = life === 'LIVE' ? 'hv-badge-bullish' : (life === 'INVALIDATED' ? 'hv-badge-bearish' : (life === 'CLOSED' ? 'hv-badge-info' : ''));
    const tps = [s.take_profit_1, s.take_profit_2, s.take_profit_3].filter(Boolean).join(' / ') || '—';

    return `
      <div class="hv-card">
        <div class="hv-flex-between" style="margin-bottom:10px; flex-wrap:wrap; gap:6px;">
          <div style="display:flex; align-items:center; gap:6px; flex-wrap:wrap;">
            ${originBadgeHtml}
            <strong style="font-size:17px;">${HVApi.escapeHtml(s.instrument)}</strong>
            <span class="hv-badge">${HVApi.escapeHtml(s.timeframe)}</span>
            <span style="font-size:12px; color:var(--text-muted);">${HVApi.escapeHtml(s.market_code)}</span>
          </div>
          <div style="display:flex; gap:6px; align-items:center;">
            <span class="hv-badge ${clsBadge}">${HVApi.escapeHtml(cls === 'WAIT' ? 'WAIT / NO TRADE' : cls)}</span>
            <span class="hv-badge ${lifeBadge}">${HVApi.escapeHtml(life)}</span>
          </div>
        </div>

        <div class="hv-grid-4" style="gap:8px; padding:10px; background:var(--bg-canvas); border:1px solid var(--border-subtle); border-radius:6px; margin-bottom:10px;">
          <div><div class="hv-micro-label">${s.entry_zone ? 'Entry Zone' : 'Entry Price'}</div><div class="tabular-nums" style="font-weight:600; font-size:12.5px;">${HVApi.escapeHtml(s.entry_zone || s.entry_price || '—')}</div></div>
          <div><div class="hv-micro-label">Stop Loss</div><div class="tabular-nums" style="font-weight:600; font-size:12.5px; color:var(--bearish);">${HVApi.escapeHtml(s.stop_loss || '—')}</div></div>
          <div><div class="hv-micro-label">Take Profit</div><div class="tabular-nums" style="font-weight:600; font-size:12.5px; color:var(--bullish);">${HVApi.escapeHtml(tps)}</div></div>
          <div><div class="hv-micro-label">Risk : Reward</div><div class="tabular-nums" style="font-weight:600; font-size:12.5px;">${HVApi.escapeHtml(s.risk_reward_ratio || '—')}</div></div>
        </div>

        ${s.rationale || s.formatted_message ? `<div style="font-size:12.5px; color:var(--text-secondary); margin:0 0 8px; white-space:pre-wrap; line-height:1.55;">${HVApi.escapeHtml(s.rationale || s.formatted_message)}</div>` : ''}
        ${conds.length ? `<ul style="margin:0 0 8px; padding-left:18px; font-size:12px; color:var(--text-secondary);">${conds.map(c => `<li>${HVApi.escapeHtml(c)}</li>`).join('')}</ul>` : ''}
        ${s.risk_note ? `<div style="font-size:11.5px; color:var(--text-muted); margin-bottom:8px;">Risk Warning: ${HVApi.escapeHtml(s.risk_note)}</div>` : ''}

        <div class="hv-flex-between" style="font-size:11.5px; color:var(--text-muted); padding-top:8px; border-top:1px solid var(--border-subtle); flex-wrap:wrap; gap:6px;">
          <span>${extraFooterNote || (HVApi.escapeHtml(s.published_at || s.created_at) + ' UTC')}</span>
          <button type="button" class="btn btn-secondary btn-sm" onclick="HVDash.go('tools')">Position Calculator</button>
        </div>
      </div>`;
  },

  async renderAiMarketSignalsTab(showLoader) {
    const container = document.getElementById('sig-tab-body');
    if (!container) return;

    if (showLoader || !document.getElementById('aisig-cards-grid')) {
      const [sigRes, snapRes] = await Promise.all([
        HVApi.get('signals/ai-market'),
        HVApi.get('signals/market-snapshot').catch(() => ({ data: null })),
      ]);
      this.state.aiSignalsCache = sigRes.data || [];
      const snap = snapRes?.data || {};
      const quotes = snap.quotes?.quotes || [];
      const quotesConnected = Boolean(snap.quotes?.connected && quotes.length);
      const supported = snap.supported_instruments || [
        { symbol: 'XAUUSD', label: 'Gold (XAU/USD)' },
        { symbol: 'BTCUSD', label: 'Bitcoin (BTC/USD)' },
        { symbol: 'ETHUSD', label: 'Ethereum (ETH/USD)' },
        { symbol: 'EURUSD', label: 'EUR/USD' },
        { symbol: 'GBPUSD', label: 'GBP/USD' },
        { symbol: 'USDJPY', label: 'USD/JPY' },
        { symbol: 'NIFTY 50', label: 'NIFTY 50 (NSE)' },
        { symbol: 'NAS100', label: 'NASDAQ 100' },
      ];

      container.innerHTML = `
        <!-- Preserved AI Market Signals Feature: Generate Signal From Verified Market Data -->
        <section class="fv-section-card" style="margin-bottom:16px;">
          <div class="fv-card-header" style="margin-bottom:12px;">
            <div>
              <h2 class="fv-card-title">Generate Signal From Verified Market Data</h2>
              <div style="font-size:12px; color:var(--text-muted); margin-top:2px;">Evaluates live OHLCV candles (EMA 20/50, RSI 14, ATR 14, BOS/Liquidity) and separates Market Data from AI interpretation. Never fabricates prices.</div>
            </div>
            <div style="display:flex; gap:6px; align-items:center;">
              <span class="hv-badge hv-origin-ai">AI GENERATED</span>
              <span class="hv-badge ${quotesConnected ? 'hv-badge-bullish' : 'hv-badge-warning'}">${quotesConnected ? 'LIVE FEED ACTIVE' : 'FEED UNAVAILABLE'}</span>
            </div>
          </div>
          <form id="sig-gen-form" style="display:flex; gap:10px; flex-wrap:wrap; align-items:end; margin-bottom:12px;">
            <div class="hv-field" style="flex:1; min-width:180px;">
              <label class="hv-micro-label" for="sig-gen-inst">Market / Instrument</label>
              <select id="sig-gen-inst" class="hv-select">
                ${supported.map(x => `<option value="${HVApi.escapeHtml(x.symbol)}">${HVApi.escapeHtml(x.symbol)} — ${HVApi.escapeHtml(x.label)}</option>`).join('')}
              </select>
            </div>
            <div class="hv-field" style="width:200px;">
              <div class="hv-flex-between" style="gap:6px;">
                <label class="hv-micro-label" for="sig-gen-tf">Timeframe</label>
                <button type="button" id="sig-set-def-tf" class="btn btn-ghost btn-sm" style="padding:1px 6px; font-size:11px;">Set Default</button>
              </div>
              <select id="sig-gen-tf" class="hv-select">
                ${this.buildTimeframeOptionsHtml(this.getPreferredDefaultTimeframe('1H'))}
              </select>
            </div>
            <button type="submit" id="sig-gen-btn" class="btn btn-primary">Evaluate Live Signal</button>
          </form>
          ${quotesConnected ? `
            <div style="display:flex; gap:8px; flex-wrap:wrap; padding-top:10px; border-top:1px solid var(--border-subtle);">
              ${quotes.map(q => {
                const pct = Number(q.percent_change || 0);
                return `<div class="hv-card hv-card-compact" style="padding:7px 10px; min-width:128px; background:var(--bg-canvas);">
                  <div class="hv-micro-label">${HVApi.escapeHtml(q.symbol)}</div>
                  <div class="tabular-nums" style="font-weight:700; font-size:13.5px;">${HVApi.escapeHtml(q.price)}</div>
                  <div class="tabular-nums" style="font-size:11px; color:${pct >= 0 ? 'var(--bullish)' : 'var(--bearish)'};">${pct >= 0 ? '+' : ''}${pct}% &bull; ${HVApi.escapeHtml((q.timestamp || '').slice(11, 16))} UTC</div>
                </div>`;
              }).join('')}
            </div>
          ` : `<div class="hv-banner hv-banner-error" style="font-size:12px;">${HVApi.escapeHtml(snap.quotes?.message || 'Market data integration is currently unavailable; live AI signal generation is paused rather than fabricating prices.')}</div>`}
        </section>

        <div class="hv-flex-between" style="margin-bottom:12px; flex-wrap:wrap; gap:8px;">
          <h3 style="margin:0; font-size:16px;">AI Market Signal History</h3>
          <div style="display:flex; gap:8px; flex-wrap:wrap;">
            <select id="aisig-mkt-filter" class="hv-select" style="width:140px;"><option value="ALL">All Markets</option><option>COMMODITIES</option><option>CRYPTO</option><option>FOREX</option><option>INDIAN</option><option>US_EQUITIES</option></select>
            <select id="aisig-dir-filter" class="hv-select" style="width:130px;"><option value="ALL">All Signals</option><option value="BUY">BUY</option><option value="SELL">SELL</option><option value="WAIT">WAIT / NO TRADE</option></select>
            <select id="aisig-st-filter" class="hv-select" style="width:135px;"><option value="ALL">All Lifecycle</option><option value="LIVE">LIVE</option><option value="CLOSED">CLOSED</option><option value="INVALIDATED">INVALIDATED</option><option value="EXPIRED">EXPIRED</option></select>
          </div>
        </div>
        <div id="aisig-cards-grid" class="hv-grid-2" style="gap:16px;"></div>
      `;

      document.getElementById('sig-set-def-tf')?.addEventListener('click', () => {
        const tfEl = document.getElementById('sig-gen-tf');
        if (tfEl) this.setPreferredDefaultTimeframe(tfEl.value);
      });

      document.getElementById('sig-gen-form').addEventListener('submit', async (ev) => {
        ev.preventDefault();
        const btn = document.getElementById('sig-gen-btn');
        btn.disabled = true;
        btn.textContent = 'Analyzing Live Feed...';
        try {
          const gen = await HVApi.post('signals/generate', {
            instrument: document.getElementById('sig-gen-inst').value,
            timeframe: document.getElementById('sig-gen-tf').value,
            with_ai_rationale: true,
          });
          HVApi.toast(gen.message || 'AI Market Signal generated.', 'success');
          const refreshed = await HVApi.get('signals/ai-market');
          this.state.aiSignalsCache = refreshed.data || [];
          this.drawAiSignalCards();
        } catch (err) {
          HVApi.toast(err.message, 'error');
        } finally {
          btn.disabled = false;
          btn.textContent = 'Evaluate Live Signal';
        }
      });

      ['aisig-mkt-filter', 'aisig-dir-filter', 'aisig-st-filter'].forEach(id => {
        document.getElementById(id)?.addEventListener('change', () => this.drawAiSignalCards());
      });
    } else {
      const refreshed = await HVApi.get('signals/ai-market').catch(() => null);
      if (refreshed?.data) this.state.aiSignalsCache = refreshed.data;
    }

    this.drawAiSignalCards();
  },

  drawAiSignalCards() {
    const grid = document.getElementById('aisig-cards-grid');
    if (!grid) return;
    const mkt = document.getElementById('aisig-mkt-filter')?.value || 'ALL';
    const dir = document.getElementById('aisig-dir-filter')?.value || 'ALL';
    const st = document.getElementById('aisig-st-filter')?.value || 'ALL';
    const list = (this.state.aiSignalsCache || []).filter(s => {
      const cls = String(s.signal_classification || s.direction || '').toUpperCase();
      const life = String(s.lifecycle_status || 'LIVE').toUpperCase();
      if (mkt !== 'ALL' && s.market_code !== mkt) return false;
      if (dir !== 'ALL' && cls !== dir) return false;
      if (st !== 'ALL' && life !== st) return false;
      return true;
    });
    grid.innerHTML = list.map(s =>
      this.renderSignalCardItem(
        s,
        '<span class="hv-badge hv-origin-ai">AI GENERATED</span>',
        'Source: ' + HVApi.escapeHtml(s.data_source || 'Market Engine') + ' &bull; ' + HVApi.escapeHtml(s.data_timestamp ? (s.data_timestamp + ' UTC') : (s.published_at || s.created_at))
      )
    ).join('') || '<div class="hv-card" style="grid-column:1/-1; color:var(--text-muted);">No AI Market Signals match the selected filters yet. Select an instrument above and click <strong>Evaluate Live Signal</strong>.</div>';
  },

  // 12. PORTFOLIO TRACKER
  async renderPortfolio() {
    const main = document.getElementById('dash-main');
    main.innerHTML = '<div class="hv-card"><div class="hv-micro-label">Loading Portfolio Tracker...</div></div>';
    try {
      const res = await HVApi.get('portfolio');
      const d = res.data;
      const sum = d.summary || {};
      const holdings = d.holdings || [];
      const txs = d.transactions || [];
      const alloc = d.allocation || [];

      main.innerHTML = `
        <h1 style="margin:0 0 6px; font-size:24px;">Portfolio Tracker</h1>
        <p style="color:var(--text-secondary); margin:0 0 16px;">Track holdings, buy/sell execution logs, cost basis, and manual valuation across asset classes.</p>

        <div class="hv-grid-4" style="margin-bottom:18px;">
          <div class="hv-card hv-card-compact"><div class="hv-micro-label">Open Positions</div><div class="hv-metric-value">${sum.positions_count || 0}</div></div>
          <div class="hv-card hv-card-compact"><div class="hv-micro-label">Total Cost Basis</div><div class="hv-metric-value">${sum.total_cost_basis ?? 0}</div></div>
          <div class="hv-card hv-card-compact"><div class="hv-micro-label">Tracked Value</div><div class="hv-metric-value">${sum.total_market_value ?? 0}</div></div>
          <div class="hv-card hv-card-compact"><div class="hv-micro-label">Unrealized P&amp;L</div><div class="hv-metric-value" style="color:${Number(sum.unrealized_pnl) >= 0 ? 'var(--bullish)' : 'var(--bearish)'};">${Number(sum.unrealized_pnl) >= 0 ? '+' : ''}${sum.unrealized_pnl ?? 0}</div></div>
        </div>

        <div class="hv-grid-2" style="gap:18px; margin-bottom:18px; align-items:start;">
          <div class="hv-card">
            <h3 style="margin:0 0 12px;">Record Buy / Sell Transaction</h3>
            <form id="pf-tx-form" class="hv-grid-2" style="gap:10px;">
              <select id="ptx-type" class="hv-select"><option value="BUY">BUY</option><option value="SELL">SELL</option></select>
              <select id="ptx-mkt" class="hv-select"><option>INDIAN</option><option>US_EQUITIES</option><option>CRYPTO</option><option>COMMODITIES</option><option>FOREX</option></select>
              <input id="ptx-inst" class="hv-input" placeholder="Symbol (e.g. RELIANCE, BTCUSDT)" required />
              <input id="ptx-qty" type="number" step="any" class="hv-input" placeholder="Quantity" required />
              <input id="ptx-px" type="number" step="any" class="hv-input" placeholder="Execution Price" required />
              <input id="ptx-note" class="hv-input" placeholder="Notes (optional)" />
              <button type="submit" class="btn btn-primary" style="grid-column:span 2;">Save Transaction</button>
            </form>
          </div>

          <div class="hv-card">
            <h3 style="margin:0 0 12px;">Allocation Breakdown</h3>
            ${alloc.length ? alloc.map(a => `
              <div style="margin-bottom:10px;">
                <div class="hv-flex-between" style="font-size:12.5px; margin-bottom:4px;">
                  <span><strong>${HVApi.escapeHtml(a.market_code)}</strong></span>
                  <span class="tabular-nums">${a.value} (${a.share_pct}%)</span>
                </div>
                <div class="hv-bar-track"><div class="hv-bar-fill bullish" style="width:${a.share_pct}%;"></div></div>
              </div>
            `).join('') : '<div style="color:var(--text-muted); font-size:13px;">Add your first holding transaction to see asset allocation breakdown.</div>'}
          </div>
        </div>

        <div class="hv-card" style="margin-bottom:18px;">
          <h3 style="margin:0 0 12px;">Holdings (${holdings.length})</h3>
          <div class="hv-table-wrap">
            <table class="hv-table">
              <thead><tr><th>Instrument</th><th>Market</th><th>Qty</th><th>Avg Cost</th><th>Current Price</th><th>Unrealized P&amp;L</th><th>Actions</th></tr></thead>
              <tbody>
                ${holdings.map(h => `
                  <tr>
                    <td><strong>${HVApi.escapeHtml(h.instrument)}</strong></td>
                    <td>${HVApi.escapeHtml(h.market_code)}</td>
                    <td class="tabular-nums">${h.quantity}</td>
                    <td class="tabular-nums">${h.avg_buy_price}</td>
                    <td class="tabular-nums">${h.current_price ?? h.avg_buy_price}</td>
                    <td class="tabular-nums" style="color:${Number(h.unrealized_pnl) >= 0 ? 'var(--bullish)' : 'var(--bearish)'};">${Number(h.unrealized_pnl) >= 0 ? '+' : ''}${h.unrealized_pnl}</td>
                    <td style="display:flex; gap:6px;">
                      <button type="button" class="btn btn-secondary btn-sm" onclick="HVDash.updateHoldingPrice(${h.id}, ${h.current_price ?? h.avg_buy_price})">Update Price</button>
                      <button type="button" class="btn btn-ghost btn-sm" onclick="HVApi.del('portfolio/holdings/${h.id}').then(()=>HVDash.renderPortfolio())">Delete</button>
                    </td>
                  </tr>
                `).join('') || '<tr><td colspan="7" style="color:var(--text-muted);">No holdings recorded yet.</td></tr>'}
              </tbody>
            </table>
          </div>
        </div>

        <div class="hv-card">
          <h3 style="margin:0 0 12px;">Transaction History</h3>
          <div class="hv-table-wrap">
            <table class="hv-table">
              <thead><tr><th>Date</th><th>Side</th><th>Instrument</th><th>Market</th><th>Qty</th><th>Price</th><th>Notes</th></tr></thead>
              <tbody>
                ${txs.map(t => `
                  <tr>
                    <td class="tabular-nums" style="font-size:12px;">${HVApi.escapeHtml(t.executed_at)}</td>
                    <td><span class="hv-badge ${t.tx_type === 'BUY' ? 'hv-badge-bullish' : 'hv-badge-bearish'}">${t.tx_type}</span></td>
                    <td><strong>${HVApi.escapeHtml(t.instrument)}</strong></td>
                    <td>${HVApi.escapeHtml(t.market_code)}</td>
                    <td class="tabular-nums">${t.quantity}</td>
                    <td class="tabular-nums">${t.price}</td>
                    <td style="font-size:12px; color:var(--text-muted);">${HVApi.escapeHtml(t.notes || '—')}</td>
                  </tr>
                `).join('') || '<tr><td colspan="7" style="color:var(--text-muted);">No portfolio transactions recorded yet.</td></tr>'}
              </tbody>
            </table>
          </div>
        </div>
      `;

      document.getElementById('pf-tx-form').addEventListener('submit', async (ev) => {
        ev.preventDefault();
        try {
          await HVApi.post('portfolio/transaction', {
            tx_type: document.getElementById('ptx-type').value,
            market_code: document.getElementById('ptx-mkt').value,
            instrument: document.getElementById('ptx-inst').value,
            quantity: document.getElementById('ptx-qty').value,
            price: document.getElementById('ptx-px').value,
            notes: document.getElementById('ptx-note').value,
          });
          HVApi.toast('Transaction recorded.', 'success');
          this.renderPortfolio();
        } catch (err) { HVApi.toast(err.message, 'error'); }
      });
    } catch (err) {
      main.innerHTML = `<div class="hv-card hv-banner-error">${HVApi.escapeHtml(err.message)}</div>`;
    }
  },

  async updateHoldingPrice(holdingId, curPrice) {
    const val = window.prompt('Enter updated market price for valuation:', String(curPrice ?? ''));
    if (val === null) return;
    try {
      await HVApi.patch(`portfolio/holdings/${holdingId}`, { current_price: Number(val) });
      HVApi.toast('Valuation updated.', 'success');
      this.renderPortfolio();
    } catch (err) { HVApi.toast(err.message, 'error'); }
  },

  // 13. STRATEGY BACKTESTING SIMULATOR
  async renderBacktesting() {
    const main = document.getElementById('dash-main');
    main.innerHTML = '<div class="hv-card"><div class="hv-micro-label">Loading Strategy Backtester...</div></div>';
    try {
      const res = await HVApi.get('backtesting');
      const runs = res.data || [];
      main.innerHTML = `
        <div class="hv-flex-between" style="margin-bottom:10px; flex-wrap:wrap; gap:8px;">
          <div>
            <h1 style="margin:0 0 4px; font-size:24px;">Strategy Backtesting Simulator</h1>
            <p style="color:var(--text-secondary); margin:0; font-size:13.5px;">Evaluate fixed-fractional compounding, drawdown exposure, and profit factor across a sequence of simulated setups.</p>
          </div>
          <span class="hv-badge hv-badge-info">Expectancy Simulation Mode</span>
        </div>

        <div class="hv-card" style="margin-bottom:18px;">
          <h3 style="margin:0 0 12px;">Simulation Parameters</h3>
          <form id="bt-form" class="hv-grid-4" style="gap:10px;">
            <div class="hv-field"><label class="hv-micro-label">Strategy Name</label><input id="bt-name" class="hv-input" value="SMC Order Block + FVG" required /></div>
            <div class="hv-field"><label class="hv-micro-label">Market</label><select id="bt-mkt" class="hv-select"><option>FOREX</option><option>COMMODITIES</option><option>INDIAN</option><option>CRYPTO</option></select></div>
            <div class="hv-field"><label class="hv-micro-label">Instrument</label><input id="bt-inst" class="hv-input" value="XAUUSD" required /></div>
            <div class="hv-field"><label class="hv-micro-label">Timeframe</label><select id="bt-tf" class="hv-select">${this.buildTimeframeOptionsHtml(this.getPreferredDefaultTimeframe('1H'))}</select></div>
            <div class="hv-field"><label class="hv-micro-label">Initial Capital</label><input id="bt-cap" type="number" class="hv-input" value="10000" required /></div>
            <div class="hv-field"><label class="hv-micro-label">Risk % / Trade</label><input id="bt-risk" type="number" step="0.1" class="hv-input" value="1.0" required /></div>
            <div class="hv-field"><label class="hv-micro-label">Win Rate %</label><input id="bt-wr" type="number" step="1" class="hv-input" value="48" required /></div>
            <div class="hv-field"><label class="hv-micro-label">Reward : Risk (R)</label><input id="bt-rr" type="number" step="0.1" class="hv-input" value="2.5" required /></div>
            <div class="hv-field"><label class="hv-micro-label">Sample Trades (10-200)</label><input id="bt-n" type="number" min="10" max="200" class="hv-input" value="60" required /></div>
            <div class="hv-field" style="grid-column:span 2;"><label class="hv-micro-label">Notes</label><input id="bt-notes" class="hv-input" placeholder="e.g. London session sweeps only" /></div>
            <div style="display:flex; align-items:flex-end;"><button type="submit" class="btn btn-primary" style="width:100%;">Run Simulation</button></div>
          </form>
        </div>

        <div id="bt-active-result" style="margin-bottom:18px;"></div>

        <div class="hv-card">
          <h3 style="margin:0 0 12px;">Saved Simulation History (${runs.length})</h3>
          <div class="hv-table-wrap">
            <table class="hv-table">
              <thead><tr><th>Strategy</th><th>Market / Symbol</th><th>Win % / R:R</th><th>Trades</th><th>Net Profit</th><th>Max DD %</th><th>Profit Factor</th><th>Actions</th></tr></thead>
              <tbody>
                ${runs.map(r => `
                  <tr>
                    <td><strong>${HVApi.escapeHtml(r.strategy_name)}</strong><div style="font-size:11px; color:var(--text-muted);">${HVApi.escapeHtml(r.created_at)}</div></td>
                    <td>${HVApi.escapeHtml(r.instrument)} (${HVApi.escapeHtml(r.timeframe)})</td>
                    <td class="tabular-nums">${r.win_rate_assumption}% / 1:${r.rr_assumption}</td>
                    <td class="tabular-nums">${r.total_trades}</td>
                    <td class="tabular-nums" style="color:${Number(r.net_profit) >= 0 ? 'var(--bullish)' : 'var(--bearish)'};">${Number(r.net_profit) >= 0 ? '+' : ''}${r.net_profit}</td>
                    <td class="tabular-nums">${r.max_drawdown_pct}%</td>
                    <td class="tabular-nums">${r.profit_factor}</td>
                    <td style="display:flex; gap:6px;">
                      <button type="button" class="btn btn-secondary btn-sm bt-view-btn" data-uuid="${HVApi.escapeHtml(r.uuid)}">Chart</button>
                      <button type="button" class="btn btn-ghost btn-sm" onclick="HVApi.del('backtesting/${HVApi.escapeHtml(r.uuid)}').then(()=>HVDash.renderBacktesting())">Delete</button>
                    </td>
                  </tr>
                `).join('') || '<tr><td colspan="8" style="color:var(--text-muted);">Run a simulation above to plot an equity curve.</td></tr>'}
              </tbody>
            </table>
          </div>
        </div>
      `;

      const showCurve = (run) => {
        const pts = Array.isArray(run.equity_curve) ? run.equity_curve : [];
        if (!pts.length) return;
        const vals = pts.map(p => Number(p.equity));
        const minV = Math.min(...vals);
        const maxV = Math.max(...vals);
        const span = Math.max(1, maxV - minV);
        const poly = pts.map((p, idx) => {
          const x = pts.length > 1 ? (idx / (pts.length - 1)) * 680 + 10 : 350;
          const y = 170 - (((Number(p.equity) - minV) / span) * 145);
          return `${x.toFixed(1)},${y.toFixed(1)}`;
        }).join(' ');
        document.getElementById('bt-active-result').innerHTML = `
          <div class="hv-card">
            <div class="hv-flex-between" style="margin-bottom:10px; flex-wrap:wrap;">
              <div>
                <h3 style="margin:0;">${HVApi.escapeHtml(run.strategy_name)} &mdash; Equity Curve</h3>
                <div style="font-size:12px; color:var(--text-muted);">Simulation notice: Deterministic compounding model (Start: ${run.initial_capital} &rarr; End: ${run.final_capital})</div>
              </div>
              <div style="display:flex; gap:8px;">
                <span class="hv-badge hv-badge-bullish">Profit Factor: ${run.profit_factor}</span>
                <span class="hv-badge hv-badge-warning">Max DD: ${run.max_drawdown_pct}%</span>
              </div>
            </div>
            <svg viewBox="0 0 700 185" style="width:100%; height:190px; background:var(--bg-canvas); border:1px solid var(--border-subtle); border-radius:6px;">
              <polyline fill="none" stroke="${Number(run.net_profit) >= 0 ? '#22c55e' : '#ef4444'}" stroke-width="2.5" points="${poly}" />
            </svg>
          </div>
        `;
      };

      if (runs.length) showCurve(runs[0]);
      document.querySelectorAll('.bt-view-btn').forEach(btn => {
        btn.addEventListener('click', () => {
          const found = runs.find(r => r.uuid === btn.dataset.uuid);
          if (found) showCurve(found);
        });
      });

      document.getElementById('bt-form').addEventListener('submit', async (ev) => {
        ev.preventDefault();
        try {
          await HVApi.post('backtesting/run', {
            strategy_name: document.getElementById('bt-name').value,
            market_code: document.getElementById('bt-mkt').value,
            instrument: document.getElementById('bt-inst').value,
            timeframe: document.getElementById('bt-tf').value,
            initial_capital: document.getElementById('bt-cap').value,
            risk_per_trade_pct: document.getElementById('bt-risk').value,
            win_rate_assumption: document.getElementById('bt-wr').value,
            rr_assumption: document.getElementById('bt-rr').value,
            total_trades: document.getElementById('bt-n').value,
            notes: document.getElementById('bt-notes').value,
          });
          HVApi.toast('Simulation completed and saved.', 'success');
          this.renderBacktesting();
        } catch (err) { HVApi.toast(err.message, 'error'); }
      });
    } catch (err) {
      main.innerHTML = `<div class="hv-card hv-banner-error">${HVApi.escapeHtml(err.message)}</div>`;
    }
  },

  // 14. TRADING ACADEMY & LEARNING PROGRESS
  async renderAcademy() {
    const main = document.getElementById('dash-main');
    main.innerHTML = '<div class="hv-card"><div class="hv-micro-label">Loading Trading Academy...</div></div>';
    try {
      const res = await HVApi.get('academy');
      const lessons = res.data.lessons || [];
      const sum = res.data.summary || { completed_lessons: 0, total_lessons: lessons.length, pct: 0 };
      const categories = [...new Set(lessons.map(l => l.category))];

      main.innerHTML = `
        <div class="hv-flex-between" style="margin-bottom:14px; flex-wrap:wrap; gap:10px;">
          <div>
            <h1 style="margin:0 0 4px; font-size:24px;">Trading Academy</h1>
            <p style="color:var(--text-secondary); margin:0; font-size:13.5px;">8 SMC, ICT, Price Action &amp; Risk modules (${sum.completed_lessons} / ${sum.total_lessons} completed).</p>
          </div>
          <button type="button" class="btn btn-secondary btn-sm" onclick="HVDash.go('progress')">Learning Progress (${sum.pct}%)</button>
        </div>

        <div class="hv-tabs" id="acad-cats" style="margin-bottom:16px;">
          <button type="button" class="hv-tab active" data-cat="ALL">All (${lessons.length})</button>
          ${categories.map(c => `<button type="button" class="hv-tab" data-cat="${HVApi.escapeHtml(c)}">${HVApi.escapeHtml(c)}</button>`).join('')}
        </div>

        <div id="acad-lessons" style="display:flex; flex-direction:column; gap:12px;">
          ${lessons.map(l => `
            <div class="hv-card acad-card" data-cat="${HVApi.escapeHtml(l.category)}">
              <div class="hv-flex-between" style="margin-bottom:8px;">
                <div>
                  <span class="hv-badge" style="margin-right:6px;">${HVApi.escapeHtml(l.category)}</span>
                  <strong style="font-size:16px;">${HVApi.escapeHtml(l.title)}</strong>
                </div>
                <span class="hv-badge ${l.is_completed ? 'hv-badge-bullish' : ''}">${l.is_completed ? 'Completed' : 'Pending'}</span>
              </div>
              <p style="margin:0 0 12px; color:var(--text-secondary); font-size:13.5px; line-height:1.6;">${HVApi.escapeHtml(l.summary)}</p>
              <div style="padding:10px 12px; border:1px solid var(--border-subtle); border-radius:6px; background:var(--bg-canvas); margin-bottom:10px;">
                <div class="hv-micro-label" style="margin-bottom:6px;">Quick Comprehension Check</div>
                <div style="font-size:13px; margin-bottom:8px;">${HVApi.escapeHtml(l.quiz_q)}</div>
                <div style="display:flex; gap:8px; flex-wrap:wrap;">
                  ${(l.quiz_options || []).map((opt, idx) => `
                    <button type="button" class="btn btn-secondary btn-sm acad-quiz-btn" data-slug="${HVApi.escapeHtml(l.slug)}" data-correct="${idx === l.answer_idx ? '1' : '0'}">${HVApi.escapeHtml(opt)}</button>
                  `).join('')}
                </div>
              </div>
              <div class="hv-flex-between">
                <span style="font-size:12px; color:var(--text-muted);">${l.completed_at ? 'Completed: ' + HVApi.escapeHtml(l.completed_at) : 'Answer the check or mark complete below.'}</span>
                <button type="button" class="btn ${l.is_completed ? 'btn-secondary' : 'btn-primary'} btn-sm" onclick="HVDash.toggleAcademyLesson('${HVApi.escapeHtml(l.slug)}', ${l.is_completed ? 'false' : 'true'})">
                  ${l.is_completed ? 'Completed (Undo)' : 'Mark Completed'}
                </button>
              </div>
            </div>
          `).join('')}
        </div>
      `;

      document.querySelectorAll('#acad-cats .hv-tab').forEach(tab => {
        tab.addEventListener('click', () => {
          document.querySelectorAll('#acad-cats .hv-tab').forEach(t => t.classList.remove('active'));
          tab.classList.add('active');
          const c = tab.dataset.cat;
          document.querySelectorAll('#acad-lessons .acad-card').forEach(card => {
            card.style.display = (c === 'ALL' || card.dataset.cat === c) ? '' : 'none';
          });
        });
      });

      document.querySelectorAll('.acad-quiz-btn').forEach(btn => {
        btn.addEventListener('click', async () => {
          if (btn.dataset.correct === '1') {
            HVApi.toast('Correct! Marking lesson completed.', 'success');
            await this.toggleAcademyLesson(btn.dataset.slug, true, 100);
          } else {
            HVApi.toast('Not quite — review the lesson summary and retry.', 'error');
          }
        });
      });
    } catch (err) {
      main.innerHTML = `<div class="hv-card hv-banner-error">${HVApi.escapeHtml(err.message)}</div>`;
    }
  },

  async toggleAcademyLesson(slug, isCompleted, quizScore = 100) {
    try {
      await HVApi.post('academy/complete', { lesson_slug: slug, is_completed: isCompleted, quiz_score: quizScore });
      this.renderAcademy();
    } catch (err) { HVApi.toast(err.message, 'error'); }
  },

  async renderLearningProgress() {
    const main = document.getElementById('dash-main');
    main.innerHTML = '<div class="hv-card"><div class="hv-micro-label">Loading Learning Progress...</div></div>';
    try {
      const res = await HVApi.get('academy');
      const lessons = res.data.lessons || [];
      const sum = res.data.summary || { completed_lessons: 0, total_lessons: lessons.length, pct: 0 };
      const byCat = {};
      lessons.forEach(l => {
        if (!byCat[l.category]) byCat[l.category] = { total: 0, done: 0 };
        byCat[l.category].total++;
        if (l.is_completed) byCat[l.category].done++;
      });

      main.innerHTML = `
        <div class="hv-flex-between" style="margin-bottom:16px; flex-wrap:wrap; gap:10px;">
          <div>
            <h1 style="margin:0 0 4px; font-size:24px;">Learning Progress</h1>
            <p style="color:var(--text-secondary); margin:0;">Overall Academy mastery across all 8 SMC, ICT &amp; Risk tracks.</p>
          </div>
          <button type="button" class="btn btn-primary btn-sm" onclick="HVDash.go('academy')">Continue Learning &rarr;</button>
        </div>

        <div class="hv-card" style="margin-bottom:18px;">
          <div class="hv-flex-between" style="margin-bottom:8px;">
            <span class="hv-micro-label">Overall Curriculum Completion</span>
            <strong class="tabular-nums">${sum.completed_lessons} / ${sum.total_lessons} Lessons (${sum.pct}%)</strong>
          </div>
          <div class="hv-bar-track" style="height:10px;"><div class="hv-bar-fill bullish" style="width:${sum.pct}%;"></div></div>
        </div>

        <div class="hv-grid-2" style="gap:14px;">
          ${Object.entries(byCat).map(([cat, st]) => {
            const p = st.total ? Math.round((st.done / st.total) * 100) : 0;
            return `
              <div class="hv-card hv-card-compact">
                <div class="hv-flex-between" style="margin-bottom:6px;">
                  <strong>${HVApi.escapeHtml(cat)}</strong>
                  <span class="tabular-nums" style="font-size:12px;">${st.done} / ${st.total} (${p}%)</span>
                </div>
                <div class="hv-bar-track"><div class="hv-bar-fill bullish" style="width:${p}%;"></div></div>
              </div>
            `;
          }).join('')}
        </div>
      `;
    } catch (err) {
      main.innerHTML = `<div class="hv-card hv-banner-error">${HVApi.escapeHtml(err.message)}</div>`;
    }
  },

  // ACCOUNT SETTINGS, SECURITY & SUPPORT
  renderSettings() {
    this.renderProfile(true);
  },

  renderSecurity() {
    const u = this.state.user || {};
    const main = document.getElementById('dash-main');
    main.innerHTML = `
      <h1 style="margin:0 0 8px; font-size:24px;">Account Security</h1>
      <p style="color:var(--text-secondary); margin:0 0 18px;">Authentication methods, verified identifiers, and active workspace session controls.</p>
      <div class="hv-grid-2">
        <div class="hv-card">
          <div class="hv-micro-label" style="margin-bottom:10px;">Verified Identity Methods</div>
          <div style="display:flex; flex-direction:column; gap:12px;">
            <div class="hv-flex-between" style="padding:10px 12px; border:1px solid var(--border-subtle); border-radius:6px; background:var(--bg-canvas);">
              <div>
                <div style="font-weight:600; font-size:13px;">Phone Number OTP</div>
                <div style="font-size:12px; color:var(--text-muted);">${HVApi.escapeHtml(u.phone_e164 || 'Not linked')}</div>
              </div>
              <span class="hv-badge ${u.phone_e164 ? 'hv-badge-bullish' : ''}">${u.phone_e164 ? 'Verified' : 'Unlinked'}</span>
            </div>
            <div class="hv-flex-between" style="padding:10px 12px; border:1px solid var(--border-subtle); border-radius:6px; background:var(--bg-canvas);">
              <div>
                <div style="font-weight:600; font-size:13px;">Google OAuth 2.0</div>
                <div style="font-size:12px; color:var(--text-muted);">${HVApi.escapeHtml(u.email || 'Not linked')}</div>
              </div>
              <span class="hv-badge ${u.email ? 'hv-badge-bullish' : ''}">${u.email ? 'Linked' : 'Unlinked'}</span>
            </div>
          </div>
        </div>
        <div class="hv-card">
          <div class="hv-micro-label" style="margin-bottom:10px;">Session &amp; CSRF Protection</div>
          <p style="font-size:13px; color:var(--text-secondary); margin:0 0 14px;">
            Your workspace session uses HttpOnly secure cookies, CSRF token validation, and automatic idle expiry protection.
          </p>
          <div style="display:flex; gap:10px; flex-wrap:wrap;">
            <button type="button" class="btn btn-danger btn-sm" onclick="HVDash.logout()">Sign Out This Session</button>
          </div>
        </div>
      </div>
    `;
  },

  renderSupport() {
    const u = this.state.user || {};
    const main = document.getElementById('dash-main');
    main.innerHTML = `
      <div class="fv-page-head">
        <div>
          <h1 class="fv-page-title">Help &amp; Support</h1>
          <p class="fv-page-sub">Send a question to the HARSHVIK GROUP team or review platform documentation.</p>
        </div>
      </div>
      <div class="hv-grid-2">
        <div class="hv-card">
          <h3 style="margin:0 0 12px;">Submit Support Request</h3>
          <form id="dash-support-form" style="display:flex; flex-direction:column; gap:12px;">
            <div class="hv-field"><label class="hv-micro-label">Subject</label><input id="sup-subject" class="hv-input" placeholder="Chart Analysis / Account / Feedback" required /></div>
            <div class="hv-field"><label class="hv-micro-label">Message</label><textarea id="sup-msg" class="hv-textarea" placeholder="Describe how our team can help..." required></textarea></div>
            <button type="submit" class="btn btn-primary">Send Request</button>
            <div id="sup-status" style="font-size:12.5px;"></div>
          </form>
        </div>
        <div class="hv-card">
          <div class="hv-micro-label" style="margin-bottom:10px;">Quick References</div>
          <ul style="margin:0; padding-left:18px; color:var(--text-secondary); font-size:13px; line-height:1.85;">
            <li><strong>Chart Screenshots:</strong> Include visible price and time axes in PNG/JPG/JPEG/WEBP format for optimal SMC/ICT detection.</li>
            <li><strong>Accuracy Guarantee:</strong> Structures not clearly visible return "Not Identifiable from the uploaded chart."</li>
            <li><strong>Educational Use:</strong> All reports and signals are informational only and never constitute financial advice.</li>
          </ul>
          <div style="margin-top:16px; display:flex; gap:8px; flex-wrap:wrap;">
            <a href="/faq.html" target="_blank" class="btn btn-secondary btn-sm">Open FAQ</a>
            <a href="/risk-disclaimer.html" target="_blank" class="btn btn-secondary btn-sm">Risk Disclaimer</a>
          </div>
        </div>
      </div>
    `;
    document.getElementById('dash-support-form').addEventListener('submit', async (ev) => {
      ev.preventDefault();
      const st = document.getElementById('sup-status');
      try {
        const res = await HVApi.post('contact', {
          name: u.full_name || 'HARSHVIK Member',
          email: u.email || 'member@harshvik.group',
          phone: u.phone_e164 || '',
          subject: document.getElementById('sup-subject').value,
          message: document.getElementById('sup-msg').value,
        });
        st.style.color = 'var(--bullish)';
        st.textContent = res.message || 'Support request submitted.';
        ev.target.reset();
      } catch (err) {
        st.style.color = 'var(--bearish)';
        st.textContent = err.message || 'Unable to submit support request.';
      }
    });
  },

  // PROFILE & PREFERENCES
  renderProfile(isSettingsTab = false) {
    const u = this.state.user;
    const main = document.getElementById('dash-main');
    main.innerHTML = `
      <div class="fv-page-head">
        <div>
          <h1 class="fv-page-title">${isSettingsTab ? 'Account Settings' : 'Profile &amp; Preferences'}</h1>
          <p class="fv-page-sub">Manage your display identity, preferred market presets, and alert delivery.</p>
        </div>
      </div>
      <div class="hv-card" style="max-width:600px;">
        <form id="prof-form" style="display:flex; flex-direction:column; gap:14px;">
          <div class="hv-field"><label class="hv-micro-label">Full Name</label><input id="pf-name" class="hv-input" value="${HVApi.escapeHtml(u.full_name)}" required /></div>
          <div class="hv-grid-2">
            <div class="hv-field"><label class="hv-micro-label">Phone</label><input class="hv-input" value="${HVApi.escapeHtml(u.phone_e164 || 'Not linked')}" disabled /></div>
            <div class="hv-field"><label class="hv-micro-label">Email</label><input class="hv-input" value="${HVApi.escapeHtml(u.email || 'Not linked')}" disabled /></div>
          </div>
          <div class="hv-grid-2">
            <div class="hv-field"><label class="hv-micro-label">Preferred Market</label><select id="pf-mkt" class="hv-select"><option ${u.preferred_market === 'FOREX' ? 'selected' : ''}>FOREX</option><option ${u.preferred_market === 'INDIAN' ? 'selected' : ''}>INDIAN</option><option ${u.preferred_market === 'COMMODITIES' ? 'selected' : ''}>COMMODITIES</option><option ${u.preferred_market === 'CRYPTO' ? 'selected' : ''}>CRYPTO</option></select></div>
            <div class="hv-field"><label class="hv-micro-label">Preferred Timeframe</label><select id="pf-tf" class="hv-select"><option>15M</option><option ${u.preferred_timeframe === '1H' ? 'selected' : ''}>1H</option><option ${u.preferred_timeframe === '4H' ? 'selected' : ''}>4H</option><option>D1</option></select></div>
          </div>
          <label><input type="checkbox" id="pf-ne" ${u.notification_email ? 'checked' : ''} /> Enable Email Notifications</label>
          <label><input type="checkbox" id="pf-nw" ${u.notification_whatsapp ? 'checked' : ''} /> Enable WhatsApp Alert Notifications (when connected)</label>
          <button type="submit" class="btn btn-primary">Save Settings</button>
        </form>
      </div>
    `;
    document.getElementById('prof-form').addEventListener('submit', async (e) => {
      e.preventDefault();
      try {
        const newName = document.getElementById('pf-name').value.trim();
        await HVApi.patch('profile', {
          full_name: newName,
          preferred_market: document.getElementById('pf-mkt').value,
          preferred_timeframe: document.getElementById('pf-tf').value,
          notification_email: document.getElementById('pf-ne').checked,
          notification_whatsapp: document.getElementById('pf-nw').checked,
        });
        if (newName) {
          this.state.user.full_name = newName;
          document.getElementById('dd-user-name').textContent = newName;
          this.renderUserAvatar(newName, this.state.user.email);
        }
        HVApi.toast('Profile updated.', 'success');
      } catch (err) {
        HVApi.toast(err.message || 'Unable to update profile.', 'error');
      }
    });
  },

  // 14. PRO WEB TERMINAL (DEMO TRADING + HARSHVIK AI COPILOT)
  async renderTerminal() {
    const main = document.getElementById('dash-main');
    main.innerHTML = this.renderSkeleton(4);

    if (this.state.terminalPollTimer) {
      clearInterval(this.state.terminalPollTimer);
      this.state.terminalPollTimer = null;
    }

    const qs = this.state.activeDemoAccountUuid ? ('?account_uuid=' + encodeURIComponent(this.state.activeDemoAccountUuid)) : '';
    let snap;
    try {
      const res = await HVApi.get('terminal/workspace' + qs);
      snap = res.data || {};
    } catch (err) {
      main.innerHTML = `<div class="hv-card hv-banner-error">${HVApi.escapeHtml(err.message || 'Unable to load Web Terminal')}</div>`;
      return;
    }

    this.state.terminalSnap = snap;
    const acc = snap.active_account || {};
    this.state.activeDemoAccountUuid = acc.uuid || '';
    const accounts = snap.accounts || [];
    const symbols = ['EURUSD', 'GBPUSD', 'USDJPY', 'XAUUSD', 'BTCUSD', 'ETHUSD', 'NAS100'];
    const curSym = this.state.tvSelections?.['term-tv']?.symbol || 'EURUSD';
    const curTf = this.state.tvSelections?.['term-tv']?.tf || this.getPreferredDefaultTimeframe('15M');

    main.innerHTML = `
      <div class="hv-flex-between" style="margin-bottom:10px; flex-wrap:wrap; gap:10px;">
        <div>
          <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
            <h1 style="margin:0; font-size:22px;">Web Terminal</h1>
            <span class="hv-badge hv-badge-info">DEMO ACCOUNT (VIRTUAL USD)</span>
            <span id="term-feed-badge" class="hv-badge">${snap.quotes?.connected ? 'LIVE QUOTES' : 'FEED CHECKING'}</span>
          </div>
          <div style="font-size:12px; color:var(--text-muted); margin-top:2px;">Practice zero-risk execution with margin &amp; SL/TP checks, plus inline HARSHVIK AI chart intelligence.</div>
        </div>
        <div style="display:flex; gap:8px; flex-wrap:wrap; align-items:center;">
          <select id="term-acc-sel" class="hv-select" style="width:210px; font-size:12.5px;">
            ${accounts.map(a => `<option value="${HVApi.escapeHtml(a.uuid)}" ${a.uuid === acc.uuid ? 'selected' : ''}>${HVApi.escapeHtml(a.account_number)} &bull; ${HVApi.escapeHtml(a.account_name)} (1:${a.leverage})</option>`).join('')}
          </select>
          <button type="button" class="btn btn-secondary btn-sm" onclick="HVDash.go('demo-accounts')">Manage Accounts</button>
        </div>
      </div>

      <div class="fv-term-metrics" id="term-metrics-bar"></div>

      <div class="fv-term-grid">
        <div style="min-width:0;">
          ${this.renderTradingViewSection({
            prefix: 'term-tv',
            subtitle: 'Live multi-asset chart. Syncs automatically with your order ticket &amp; AI Copilot below.',
            defaultSymbol: curSym,
            defaultTf: curTf,
            footerNote: 'Official TradingView widget &bull; Quotes priced from live server feed for Demo execution.',
          })}

          <section class="fv-section-card" style="margin-top:14px;">
            <div class="hv-flex-between" style="margin-bottom:10px; flex-wrap:wrap; gap:8px;">
              <div class="hv-tabs" id="term-dock-tabs">
                <button type="button" class="hv-tab active" data-tdock="open">Open Positions (<span id="td-cnt-open">0</span>)</button>
                <button type="button" class="hv-tab" data-tdock="pending">Pending Orders (<span id="td-cnt-pend">0</span>)</button>
                <button type="button" class="hv-tab" data-tdock="closed">Closed History (<span id="td-cnt-closed">0</span>)</button>
              </div>
              <span id="term-last-sync" class="tabular-nums" style="font-size:11px; color:var(--text-muted);">Sync ready</span>
            </div>
            <div id="term-dock-body" class="hv-table-wrap"></div>
          </section>
        </div>

        <aside class="fv-term-side">
          <div class="hv-tabs" style="margin-bottom:12px;" id="term-side-tabs">
            <button type="button" class="hv-tab active" data-tside="ticket" style="flex:1;">Order Ticket</button>
            <button type="button" class="hv-tab" data-tside="ai" style="flex:1;">HARSHVIK AI</button>
          </div>

          <div id="term-panel-ticket">
            <form id="term-order-form" style="display:flex; flex-direction:column; gap:10px;">
              <div class="hv-field">
                <label class="hv-micro-label" for="to-symbol">Instrument</label>
                <input id="to-symbol" list="to-symbol-list" class="hv-input" value="${HVApi.escapeHtml(curSym)}" required />
                <datalist id="to-symbol-list">
                  ${symbols.map(s => `<option value="${s}"></option>`).join('')}
                  <option value="AUDUSD"></option><option value="USDCAD"></option><option value="USDCHF"></option><option value="XAGUSD"></option><option value="USOIL"></option><option value="US30"></option><option value="SPX500"></option><option value="NIFTY 50"></option>
                </datalist>
              </div>

              <div class="hv-grid-2" style="gap:8px; padding:8px; background:var(--bg-canvas); border:1px solid var(--border-subtle); border-radius:6px;">
                <div><div class="hv-micro-label">Bid (Sell)</div><div id="to-bid-px" class="tabular-nums" style="font-weight:700; color:var(--bearish); font-size:14px;">&mdash;</div></div>
                <div><div class="hv-micro-label">Ask (Buy)</div><div id="to-ask-px" class="tabular-nums" style="font-weight:700; color:var(--bullish); font-size:14px;">&mdash;</div></div>
              </div>

              <div class="hv-field">
                <label class="hv-micro-label" for="to-type">Order Type</label>
                <select id="to-type" class="hv-select">
                  <option value="MARKET">Market Execution (Instant)</option>
                  <option value="BUY_LIMIT">Buy Limit</option>
                  <option value="SELL_LIMIT">Sell Limit</option>
                  <option value="BUY_STOP">Buy Stop</option>
                  <option value="SELL_STOP">Sell Stop</option>
                </select>
              </div>

              <div class="hv-field" id="to-req-wrap" style="display:none;">
                <label class="hv-micro-label" for="to-req-px">Trigger Entry Price</label>
                <input id="to-req-px" type="number" step="any" class="hv-input" placeholder="Target entry price" />
              </div>

              <div class="hv-field">
                <div class="hv-flex-between"><label class="hv-micro-label" for="to-lots">Volume (Lots)</label><span id="to-margin-est" class="tabular-nums" style="font-size:11px; color:var(--text-muted);">Est. Margin: —</span></div>
                <input id="to-lots" type="number" step="0.01" min="0.01" max="100" class="hv-input" value="0.10" required />
                <div style="display:flex; gap:5px; margin-top:4px; flex-wrap:wrap;">
                  ${['0.01', '0.10', '0.50', '1.00'].map(v => `<button type="button" class="fv-tv-chip to-lot-chip" data-lot="${v}">${v}</button>`).join('')}
                </div>
              </div>

              <div class="hv-grid-2" style="gap:8px;">
                <div class="hv-field"><label class="hv-micro-label" for="to-sl">Stop Loss</label><input id="to-sl" type="number" step="any" class="hv-input" placeholder="Optional" /></div>
                <div class="hv-field"><label class="hv-micro-label" for="to-tp">Take Profit</label><input id="to-tp" type="number" step="any" class="hv-input" placeholder="Optional" /></div>
              </div>

              <div id="to-market-btns" class="fv-term-quote-split" style="margin-top:4px;">
                <button type="button" id="to-sell-btn" class="fv-term-btn-sell">SELL<div id="to-sell-sub" class="tabular-nums" style="font-size:11px; font-weight:500;">@ Bid</div></button>
                <button type="button" id="to-buy-btn" class="fv-term-btn-buy">BUY<div id="to-buy-sub" class="tabular-nums" style="font-size:11px; font-weight:500;">@ Ask</div></button>
              </div>
              <button type="submit" id="to-pend-btn" class="btn btn-primary" style="display:none; width:100%;">Place Pending Order</button>

              <div style="font-size:11px; color:var(--text-muted); padding-top:6px; border-top:1px solid var(--border-subtle);">
                Demo Execution Mode &bull; Simulated funds only &bull; Closed trades auto-log to Trading Journal.
              </div>
            </form>
          </div>

          <div id="term-panel-ai" style="display:none;">
            <div style="font-size:12.5px; color:var(--text-secondary); margin-bottom:10px;">
              Run HARSHVIK AI structural scan on the active chart symbol &amp; timeframe to evaluate directional bias and optional levels.
            </div>
            <button type="button" id="term-ai-run-btn" class="btn btn-primary" style="width:100%; margin-bottom:10px;">Analyze Active Chart</button>
            <div id="term-ai-out" style="font-size:12.5px;"></div>
            <button type="button" class="btn btn-secondary btn-sm" style="width:100%; margin-top:10px;" onclick="HVDash.go('analyzer')">Open Full Screenshot Vision Analyzer &rarr;</button>
          </div>
        </aside>
      </div>
    `;

    const symInput = document.getElementById('to-symbol');
    const tvCtrl = this.bindTradingViewSection({
      prefix: 'term-tv',
      instrumentInput: symInput,
      defaultSymbol: curSym,
      defaultTf: curTf,
    });

    let activeDockTab = 'open';
    const paintMetricsAndDock = (s) => {
      this.state.terminalSnap = s;
      const m = s.metrics || {};
      const activeA = s.active_account || {};
      const openPos = s.open_positions || [];
      const pendOrd = s.pending_orders || [];
      const closedPos = s.closed_positions || [];
      const quotes = s.quotes?.quotes || {};

      const curSymNorm = (symInput.value || 'EURUSD').trim().toUpperCase().replace(/[\/\-_]/g, '').replace('NIFTY50', 'NIFTY 50');
      const curQ = quotes[curSymNorm] || null;
      const feedBadge = document.getElementById('term-feed-badge');
      if (feedBadge) {
        feedBadge.className = 'hv-badge ' + (s.quotes?.connected ? 'hv-badge-bullish' : 'hv-badge-warning');
        feedBadge.textContent = s.quotes?.connected ? 'LIVE QUOTES' : 'FEED UNAVAILABLE';
      }

      document.getElementById('to-bid-px').textContent = curQ ? curQ.bid : 'Unavailable';
      document.getElementById('to-ask-px').textContent = curQ ? curQ.ask : 'Unavailable';
      document.getElementById('to-sell-sub').textContent = curQ ? `@ ${curQ.bid}` : '@ Bid';
      document.getElementById('to-buy-sub').textContent = curQ ? `@ ${curQ.ask}` : '@ Ask';

      const lots = Math.max(0.01, Number(document.getElementById('to-lots')?.value || 0.1));
      const spec = (s.specs || {})[curSymNorm] || { contract: 1 };
      const pxEst = curQ ? curQ.ask : 0;
      const estMargin = pxEst > 0 ? ((lots * Number(spec.contract || 1) * pxEst) / Math.max(1, Number(activeA.leverage || 100))).toFixed(2) : '—';
      document.getElementById('to-margin-est').textContent = `Est. Margin: $${estMargin}`;

      const pnl = Number(m.unrealized_pnl || 0);
      document.getElementById('term-metrics-bar').innerHTML = `
        <div><div class="fv-term-stat-label">Balance</div><div class="fv-term-stat-val">$${Number(m.balance || 0).toFixed(2)}</div></div>
        <div><div class="fv-term-stat-label">Equity</div><div class="fv-term-stat-val">$${Number(m.equity || 0).toFixed(2)}</div></div>
        <div><div class="fv-term-stat-label">Floating P&amp;L</div><div class="fv-term-stat-val" style="color:${pnl >= 0 ? 'var(--bullish)' : 'var(--bearish)'};">${pnl >= 0 ? '+' : ''}$${pnl.toFixed(2)}</div></div>
        <div><div class="fv-term-stat-label">Used Margin</div><div class="fv-term-stat-val">$${Number(m.used_margin || 0).toFixed(2)}</div></div>
        <div><div class="fv-term-stat-label">Free Margin</div><div class="fv-term-stat-val">$${Number(m.free_margin || 0).toFixed(2)}</div></div>
        <div><div class="fv-term-stat-label">Margin Level</div><div class="fv-term-stat-val">${m.margin_level_pct != null ? (m.margin_level_pct + '%') : '—'}</div></div>
      `;

      document.getElementById('td-cnt-open').textContent = openPos.length;
      document.getElementById('td-cnt-pend').textContent = pendOrd.length;
      document.getElementById('td-cnt-closed').textContent = closedPos.length;
      const syncEl = document.getElementById('term-last-sync');
      if (syncEl) syncEl.textContent = 'Synced ' + new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' });

      const dock = document.getElementById('term-dock-body');
      if (!dock) return;
      if (activeDockTab === 'open') {
        dock.innerHTML = `<table class="hv-table">
          <thead><tr><th>Symbol</th><th>Side / Lots</th><th>Open</th><th>Current</th><th>SL / TP</th><th>P&amp;L (USD)</th><th>Actions</th></tr></thead>
          <tbody>
            ${openPos.map(p => {
              const uPnl = Number(p.unrealized_pnl || 0);
              return `<tr>
                <td><strong>${HVApi.escapeHtml(p.symbol)}</strong></td>
                <td><span class="hv-badge ${p.side === 'BUY' ? 'hv-badge-bullish' : 'hv-badge-bearish'}">${p.side}</span> ${p.volume_lots}</td>
                <td class="tabular-nums">${p.open_price}</td>
                <td class="tabular-nums">${p.current_price ?? '—'}</td>
                <td class="tabular-nums" style="font-size:11.5px;">${p.stop_loss ?? '—'} / ${p.take_profit ?? '—'}</td>
                <td class="tabular-nums" style="font-weight:700; color:${uPnl >= 0 ? 'var(--bullish)' : 'var(--bearish)'};">${uPnl >= 0 ? '+' : ''}$${uPnl.toFixed(2)}</td>
                <td style="display:flex; gap:6px;">
                  <button type="button" class="btn btn-secondary btn-sm term-edit-pos" data-uuid="${HVApi.escapeHtml(p.uuid)}" data-sl="${p.stop_loss ?? ''}" data-tp="${p.take_profit ?? ''}">SL/TP</button>
                  <button type="button" class="btn btn-danger btn-sm term-close-pos" data-uuid="${HVApi.escapeHtml(p.uuid)}">Close</button>
                </td>
              </tr>`;
            }).join('') || '<tr><td colspan="7" style="color:var(--text-muted);">No open positions. Use the Order Ticket on the right to place a Demo trade.</td></tr>'}
          </tbody>
        </table>`;
      } else if (activeDockTab === 'pending') {
        dock.innerHTML = `<table class="hv-table">
          <thead><tr><th>Symbol</th><th>Type / Side</th><th>Lots</th><th>Trigger Price</th><th>SL / TP</th><th>Created</th><th>Action</th></tr></thead>
          <tbody>
            ${pendOrd.map(o => `<tr>
              <td><strong>${HVApi.escapeHtml(o.symbol)}</strong></td>
              <td>${HVApi.escapeHtml(o.order_type)}</td>
              <td class="tabular-nums">${o.volume_lots}</td>
              <td class="tabular-nums">${o.requested_price}</td>
              <td class="tabular-nums">${o.stop_loss ?? '—'} / ${o.take_profit ?? '—'}</td>
              <td class="tabular-nums" style="font-size:11.5px;">${HVApi.escapeHtml(o.created_at)}</td>
              <td><button type="button" class="btn btn-ghost btn-sm term-cancel-ord" data-uuid="${HVApi.escapeHtml(o.uuid)}">Cancel</button></td>
            </tr>`).join('') || '<tr><td colspan="7" style="color:var(--text-muted);">No pending limit or stop orders.</td></tr>'}
          </tbody>
        </table>`;
      } else {
        dock.innerHTML = `<table class="hv-table">
          <thead><tr><th>Symbol</th><th>Side / Lots</th><th>Open &rarr; Close</th><th>Reason</th><th>Realized P&amp;L</th><th>Closed At</th></tr></thead>
          <tbody>
            ${closedPos.map(c => {
              const rp = Number(c.realized_pnl || 0);
              return `<tr>
                <td><strong>${HVApi.escapeHtml(c.symbol)}</strong></td>
                <td><span class="hv-badge ${c.side === 'BUY' ? 'hv-badge-bullish' : 'hv-badge-bearish'}">${c.side}</span> ${c.volume_lots}</td>
                <td class="tabular-nums">${c.open_price} &rarr; ${c.close_price}</td>
                <td><span class="hv-badge">${HVApi.escapeHtml(c.close_reason || 'MANUAL')}</span></td>
                <td class="tabular-nums" style="font-weight:700; color:${rp >= 0 ? 'var(--bullish)' : 'var(--bearish)'};">${rp >= 0 ? '+' : ''}$${rp.toFixed(2)}</td>
                <td class="tabular-nums" style="font-size:11.5px;">${HVApi.escapeHtml(c.closed_at || '')}</td>
              </tr>`;
            }).join('') || '<tr><td colspan="6" style="color:var(--text-muted);">No closed demo trades yet.</td></tr>'}
          </tbody>
        </table>`;
      }

      dock.querySelectorAll('.term-close-pos').forEach(b => b.addEventListener('click', async () => {
        try {
          const r = await HVApi.post(`terminal/positions/${b.dataset.uuid}/close`, {});
          HVApi.toast(r.message || 'Position closed.', 'success');
          await refreshWorkspace();
        } catch (e) { HVApi.toast(e.message, 'error'); }
      }));
      dock.querySelectorAll('.term-edit-pos').forEach(b => b.addEventListener('click', async () => {
        const sl = window.prompt('Stop Loss price (leave blank to clear):', b.dataset.sl || '');
        if (sl === null) return;
        const tp = window.prompt('Take Profit price (leave blank to clear):', b.dataset.tp || '');
        if (tp === null) return;
        try {
          await HVApi.patch(`terminal/positions/${b.dataset.uuid}`, { stop_loss: sl.trim() || null, take_profit: tp.trim() || null });
          HVApi.toast('Position SL/TP updated.', 'success');
          await refreshWorkspace();
        } catch (e) { HVApi.toast(e.message, 'error'); }
      }));
      dock.querySelectorAll('.term-cancel-ord').forEach(b => b.addEventListener('click', async () => {
        try {
          await HVApi.del(`terminal/orders/${b.dataset.uuid}`);
          HVApi.toast('Pending order cancelled.', 'success');
          await refreshWorkspace();
        } catch (e) { HVApi.toast(e.message, 'error'); }
      }));
    };

    const refreshWorkspace = async () => {
      try {
        const q = this.state.activeDemoAccountUuid ? ('?account_uuid=' + encodeURIComponent(this.state.activeDemoAccountUuid)) : '';
        const r = await HVApi.get('terminal/workspace' + q);
        if (r.data) {
          if (Array.isArray(r.data.triggered_events) && r.data.triggered_events.length) {
            HVApi.toast(`Terminal event: ${r.data.triggered_events[0].symbol} updated`, 'info');
          }
          paintMetricsAndDock(r.data);
        }
      } catch {}
    };

    paintMetricsAndDock(snap);

    document.getElementById('term-acc-sel')?.addEventListener('change', (ev) => {
      this.state.activeDemoAccountUuid = ev.target.value;
      refreshWorkspace();
    });

    document.querySelectorAll('#term-dock-tabs [data-tdock]').forEach(btn => {
      btn.addEventListener('click', () => {
        activeDockTab = btn.dataset.tdock || 'open';
        document.querySelectorAll('#term-dock-tabs [data-tdock]').forEach(b => b.classList.toggle('active', b === btn));
        paintMetricsAndDock(this.state.terminalSnap || snap);
      });
    });

    document.querySelectorAll('#term-side-tabs [data-tside]').forEach(btn => {
      btn.addEventListener('click', () => {
        const sTab = btn.dataset.tside || 'ticket';
        document.querySelectorAll('#term-side-tabs [data-tside]').forEach(b => b.classList.toggle('active', b === btn));
        document.getElementById('term-panel-ticket').style.display = sTab === 'ticket' ? 'block' : 'none';
        document.getElementById('term-panel-ai').style.display = sTab === 'ai' ? 'block' : 'none';
      });
    });

    document.getElementById('to-type')?.addEventListener('change', (ev) => {
      const isMkt = ev.target.value === 'MARKET';
      document.getElementById('to-req-wrap').style.display = isMkt ? 'none' : 'flex';
      document.getElementById('to-market-btns').style.display = isMkt ? 'grid' : 'none';
      document.getElementById('to-pend-btn').style.display = isMkt ? 'none' : 'block';
    });

    document.querySelectorAll('.to-lot-chip').forEach(c => {
      c.addEventListener('click', () => {
        document.getElementById('to-lots').value = c.dataset.lot || '0.10';
        paintMetricsAndDock(this.state.terminalSnap || snap);
      });
    });
    document.getElementById('to-lots')?.addEventListener('input', () => paintMetricsAndDock(this.state.terminalSnap || snap));
    symInput?.addEventListener('change', () => paintMetricsAndDock(this.state.terminalSnap || snap));

    const submitOrder = async (side) => {
      const orderType = document.getElementById('to-type').value;
      const effSide = orderType === 'MARKET' ? side : (orderType.startsWith('SELL') ? 'SELL' : 'BUY');
      try {
        const r = await HVApi.post('terminal/orders', {
          account_uuid: this.state.activeDemoAccountUuid,
          symbol: symInput.value.trim(),
          order_type: orderType,
          side: effSide,
          volume_lots: Number(document.getElementById('to-lots').value),
          requested_price: orderType === 'MARKET' ? null : (document.getElementById('to-req-px').value || null),
          stop_loss: document.getElementById('to-sl').value || null,
          take_profit: document.getElementById('to-tp').value || null,
        });
        HVApi.toast(r.message || 'Order submitted.', 'success');
        await refreshWorkspace();
      } catch (err) {
        HVApi.toast(err.message || 'Order rejected.', 'error');
      }
    };

    document.getElementById('to-sell-btn')?.addEventListener('click', () => submitOrder('SELL'));
    document.getElementById('to-buy-btn')?.addEventListener('click', () => submitOrder('BUY'));
    document.getElementById('term-order-form')?.addEventListener('submit', (e) => {
      e.preventDefault();
      submitOrder('BUY');
    });

    document.getElementById('term-ai-run-btn')?.addEventListener('click', async () => {
      const btn = document.getElementById('term-ai-run-btn');
      const out = document.getElementById('term-ai-out');
      const tf = document.getElementById('term-tv-tf-select')?.value || '1H';
      btn.disabled = true; btn.textContent = 'Analyzing...';
      out.innerHTML = '<div style="color:var(--text-muted);">Evaluating live market structure...</div>';
      try {
        const r = await HVApi.post('terminal/ai-copilot', { symbol: symInput.value.trim(), timeframe: tf });
        const d = r.data || {};
        const badgeCls = d.bias === 'BUY' ? 'hv-badge-bullish' : (d.bias === 'SELL' ? 'hv-badge-bearish' : 'hv-badge-warning');
        out.innerHTML = `
          <div style="padding:10px; background:var(--bg-canvas); border:1px solid var(--border-subtle); border-radius:6px;">
            <div class="hv-flex-between" style="margin-bottom:6px;">
              <strong>${HVApi.escapeHtml(d.symbol)} (${HVApi.escapeHtml(d.timeframe)})</strong>
              <span class="hv-badge ${badgeCls}">${HVApi.escapeHtml(d.bias)}</span>
            </div>
            <div style="font-size:12px; color:var(--text-muted); margin-bottom:6px;">Trend: <strong>${HVApi.escapeHtml(d.trend)}</strong> &bull; R:R ${HVApi.escapeHtml(d.risk_reward || '—')}</div>
            <div class="tabular-nums" style="font-size:12px; margin-bottom:8px;">Entry: ${HVApi.escapeHtml(d.entry_price ?? d.current_price ?? '—')} | SL: ${HVApi.escapeHtml(d.stop_loss ?? '—')} | TP: ${HVApi.escapeHtml(d.take_profit ?? '—')}</div>
            <div style="font-size:12px; color:var(--text-secondary); line-height:1.45; margin-bottom:8px;">${HVApi.escapeHtml(d.rationale || '')}</div>
            ${(d.stop_loss || d.take_profit) ? `<button type="button" id="term-ai-fill-btn" class="btn btn-secondary btn-sm" style="width:100%;">Fill Order Ticket SL / TP</button>` : ''}
          </div>`;
        document.getElementById('term-ai-fill-btn')?.addEventListener('click', () => {
          if (d.stop_loss) document.getElementById('to-sl').value = d.stop_loss;
          if (d.take_profit) document.getElementById('to-tp').value = d.take_profit;
          document.querySelector('#term-side-tabs [data-tside="ticket"]')?.click();
          HVApi.toast('SL & TP copied to Order Ticket. Review and click BUY/SELL manually.', 'info');
        });
      } catch (err) {
        out.innerHTML = `<div class="hv-banner hv-banner-error">${HVApi.escapeHtml(err.message)}</div>`;
      } finally {
        btn.disabled = false; btn.textContent = 'Analyze Active Chart';
      }
    });

    this.state.terminalPollTimer = setInterval(() => {
      if (this.state.currentView === 'terminal') refreshWorkspace();
    }, 6000);
  },

  // 15. DEMO ACCOUNTS & FUTURE BROKER CONNECTIONS
  async renderDemoAccounts() {
    const main = document.getElementById('dash-main');
    main.innerHTML = this.renderSkeleton(4);
    try {
      const [accRes, brkRes] = await Promise.all([
        HVApi.get('demo-accounts'),
        HVApi.get('broker-connections'),
      ]);
      const accounts = accRes.data?.accounts || [];
      const ledger = accRes.data?.ledger || [];
      const providers = brkRes.data?.supported_providers || [];
      const connections = brkRes.data?.connections || [];

      main.innerHTML = `
        <div class="hv-flex-between" style="margin-bottom:16px; flex-wrap:wrap; gap:10px;">
          <div>
            <h1 style="margin:0 0 4px; font-size:24px;">Demo Accounts &amp; Broker Connections</h1>
            <p style="margin:0; font-size:13px; color:var(--text-secondary);">Create/reset risk-free USD Demo accounts and store encrypted external broker API profiles for future live routing.</p>
          </div>
          <button type="button" class="btn btn-primary" onclick="HVDash.go('terminal')">Open Web Terminal &rarr;</button>
        </div>

        <div class="hv-grid-2" style="gap:18px; margin-bottom:18px; align-items:start;">
          <div class="hv-card">
            <h3 style="margin:0 0 12px;">Your Virtual Demo Accounts (${accounts.length}/5)</h3>
            <div style="display:flex; flex-direction:column; gap:10px;">
              ${accounts.map(a => `
                <div style="padding:12px; background:var(--bg-canvas); border:1px solid ${Number(a.is_default) ? 'var(--accent)' : 'var(--border-subtle)'}; border-radius:8px;">
                  <div class="hv-flex-between" style="margin-bottom:6px;">
                    <div><strong>${HVApi.escapeHtml(a.account_name)}</strong> <span class="tabular-nums" style="font-size:11.5px; color:var(--text-muted);">(${HVApi.escapeHtml(a.account_number)})</span></div>
                    <span class="hv-badge hv-badge-info">DEMO 1:${a.leverage}</span>
                  </div>
                  <div class="tabular-nums" style="font-size:20px; font-weight:700; margin-bottom:8px;">$${Number(a.balance).toFixed(2)} <span style="font-size:11px; color:var(--text-muted); font-weight:400;">USD</span></div>
                  <div style="display:flex; gap:6px; flex-wrap:wrap;">
                    <button type="button" class="btn btn-primary btn-sm" onclick="HVDash.state.activeDemoAccountUuid='${HVApi.escapeHtml(a.uuid)}'; HVDash.go('terminal')">Trade</button>
                    <button type="button" class="btn btn-secondary btn-sm da-act-btn" data-uuid="${HVApi.escapeHtml(a.uuid)}" data-act="topup">+ $5,000</button>
                    <button type="button" class="btn btn-ghost btn-sm da-act-btn" data-uuid="${HVApi.escapeHtml(a.uuid)}" data-act="reset">Reset</button>
                    ${!Number(a.is_default) ? `<button type="button" class="btn btn-ghost btn-sm da-act-btn" data-uuid="${HVApi.escapeHtml(a.uuid)}" data-act="set_default">Set Default</button>` : '<span class="hv-badge hv-badge-bullish">Default</span>'}
                  </div>
                </div>
              `).join('')}
            </div>
          </div>

          <div class="hv-card">
            <h3 style="margin:0 0 12px;">Create New Demo Account</h3>
            <form id="da-create-form" style="display:flex; flex-direction:column; gap:10px;">
              <div class="hv-field"><label class="hv-micro-label">Account Label</label><input id="da-name" class="hv-input" value="SMC Swing Demo" required /></div>
              <div class="hv-grid-2">
                <div class="hv-field"><label class="hv-micro-label">Initial Virtual Balance (USD)</label><input id="da-bal" type="number" min="100" max="1000000" class="hv-input" value="25000" required /></div>
                <div class="hv-field"><label class="hv-micro-label">Leverage</label><select id="da-lev" class="hv-select"><option value="20">1:20</option><option value="50">1:50</option><option value="100" selected>1:100</option><option value="200">1:200</option><option value="500">1:500</option></select></div>
              </div>
              <button type="submit" class="btn btn-primary">Create Demo Account</button>
            </form>
          </div>
        </div>

        <div class="hv-grid-2" style="gap:18px; align-items:start;">
          <div class="hv-card">
            <h3 style="margin:0 0 8px;">Future Broker Integration Vault</h3>
            <p style="font-size:12.5px; color:var(--text-muted); margin:0 0 12px;">Pre-store encrypted API credentials for external brokers (MT5, cTrader, OANDA, Indian brokers). Live external execution unlocks only when bridge adapters are activated.</p>
            <form id="brk-conn-form" style="display:flex; flex-direction:column; gap:10px; margin-bottom:14px;">
              <div class="hv-grid-2">
                <div class="hv-field"><label class="hv-micro-label">Broker Provider</label><select id="brk-prov" class="hv-select">${providers.map(p => `<option value="${HVApi.escapeHtml(p.code)}">${HVApi.escapeHtml(p.name)}</option>`).join('')}</select></div>
                <div class="hv-field"><label class="hv-micro-label">Mode</label><select id="brk-type" class="hv-select"><option value="demo">External Demo</option><option value="live">External Live</option></select></div>
              </div>
              <div class="hv-grid-2">
                <div class="hv-field"><label class="hv-micro-label">Account Label</label><input id="brk-lbl" class="hv-input" placeholder="e.g. MT5 Main" required /></div>
                <div class="hv-field"><label class="hv-micro-label">Account Number / Login</label><input id="brk-id" class="hv-input" placeholder="Broker Account ID" required /></div>
              </div>
              <div class="hv-grid-2">
                <div class="hv-field"><label class="hv-micro-label">Server Name</label><input id="brk-srv" class="hv-input" placeholder="Optional server" /></div>
                <div class="hv-field"><label class="hv-micro-label">API Token / Key</label><input id="brk-key" type="password" class="hv-input" placeholder="Encrypted at rest" required /></div>
              </div>
              <button type="submit" class="btn btn-secondary">Save Encrypted Connection Profile</button>
            </form>
            ${connections.map(c => `
              <div class="hv-flex-between" style="padding:8px 0; border-top:1px solid var(--border-subtle); font-size:12.5px;">
                <div><strong>${HVApi.escapeHtml(c.label)}</strong> (${HVApi.escapeHtml(c.provider_code.toUpperCase())} &bull; #${HVApi.escapeHtml(c.external_account_id)})</div>
                <div style="display:flex; gap:6px; align-items:center;">
                  <span class="hv-badge hv-badge-info">${HVApi.escapeHtml(c.connection_status)}</span>
                  <button type="button" class="btn btn-ghost btn-sm brk-del-btn" data-uuid="${HVApi.escapeHtml(c.uuid)}">Remove</button>
                </div>
              </div>
            `).join('') || '<div style="font-size:12px; color:var(--text-muted);">No external broker profiles saved yet.</div>'}
          </div>

          <div class="hv-card">
            <h3 style="margin:0 0 12px;">Demo Account Ledger</h3>
            <div class="hv-table-wrap">
              <table class="hv-table">
                <thead><tr><th>Account</th><th>Event</th><th>Amount</th><th>Balance</th><th>Note</th></tr></thead>
                <tbody>
                  ${ledger.map(l => `
                    <tr>
                      <td class="tabular-nums" style="font-size:11.5px;">${HVApi.escapeHtml(l.account_number)}</td>
                      <td><span class="hv-badge">${HVApi.escapeHtml(l.entry_type)}</span></td>
                      <td class="tabular-nums" style="color:${Number(l.amount) >= 0 ? 'var(--bullish)' : 'var(--bearish)'};">${Number(l.amount) >= 0 ? '+' : ''}$${l.amount}</td>
                      <td class="tabular-nums">$${l.balance_after}</td>
                      <td style="font-size:11.5px; color:var(--text-muted);">${HVApi.escapeHtml(l.note || '—')}</td>
                    </tr>
                  `).join('') || '<tr><td colspan="5" style="color:var(--text-muted);">No ledger entries yet.</td></tr>'}
                </tbody>
              </table>
            </div>
          </div>
        </div>
      `;

      document.getElementById('da-create-form')?.addEventListener('submit', async (ev) => {
        ev.preventDefault();
        try {
          await HVApi.post('demo-accounts', {
            account_name: document.getElementById('da-name').value.trim(),
            balance: Number(document.getElementById('da-bal').value),
            leverage: Number(document.getElementById('da-lev').value),
          });
          HVApi.toast('Demo account created.', 'success');
          this.renderDemoAccounts();
        } catch (err) { HVApi.toast(err.message, 'error'); }
      });

      document.querySelectorAll('.da-act-btn').forEach(btn => {
        btn.addEventListener('click', async () => {
          const act = btn.dataset.act;
          try {
            await HVApi.post(`demo-accounts/${btn.dataset.uuid}/action`, {
              action: act,
              amount: act === 'topup' ? 5000 : 10000,
            });
            HVApi.toast('Demo account updated.', 'success');
            this.renderDemoAccounts();
          } catch (err) { HVApi.toast(err.message, 'error'); }
        });
      });

      document.getElementById('brk-conn-form')?.addEventListener('submit', async (ev) => {
        ev.preventDefault();
        try {
          const r = await HVApi.post('broker-connections', {
            provider_code: document.getElementById('brk-prov').value,
            account_type: document.getElementById('brk-type').value,
            label: document.getElementById('brk-lbl').value.trim(),
            external_account_id: document.getElementById('brk-id').value.trim(),
            server_name: document.getElementById('brk-srv').value.trim(),
            api_key: document.getElementById('brk-key').value,
          });
          HVApi.toast(r.message || 'Broker profile saved.', 'success');
          this.renderDemoAccounts();
        } catch (err) { HVApi.toast(err.message, 'error'); }
      });

      document.querySelectorAll('.brk-del-btn').forEach(btn => {
        btn.addEventListener('click', async () => {
          await HVApi.del(`broker-connections/${btn.dataset.uuid}`);
          HVApi.toast('Broker connection removed.', 'success');
          this.renderDemoAccounts();
        });
      });
    } catch (err) {
      main.innerHTML = `<div class="hv-card hv-banner-error">${HVApi.escapeHtml(err.message)}</div>`;
    }
  },
};

document.addEventListener('DOMContentLoaded', () => HVDash.init());
