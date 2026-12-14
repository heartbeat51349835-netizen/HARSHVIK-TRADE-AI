/**
 * HARSHVIK GROUP - Customer Dashboard Controller (All 13 Modules)
 */

const HVDash = {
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
  },

  async init() {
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
        ? 'Administrator (Unlimited Free)'
        : this.state.accessPolicy.is_free_window_active
          ? 'Temporarily Free Access'
          : (this.state.subscription ? this.state.subscription.name : 'Free Trial Member');
      document.getElementById('user-initials').textContent = (this.state.user.full_name || 'TR').slice(0, 2).toUpperCase();
      if (this.state.isAdmin) {
        document.getElementById('admin-link-item').style.display = 'flex';
      }

      try {
        const cfg = await HVApi.get('config/trading');
        this.state.tradingConfig = cfg.data;
      } catch {}

      document.addEventListener('click', (ev) => {
        const wrap = document.querySelector('.hv-dropdown-wrap');
        const dd = document.getElementById('user-dropdown');
        if (dd && wrap && !wrap.contains(ev.target)) {
          dd.classList.remove('open');
        }
      });

      window.addEventListener('hashchange', () => {
        const hv = window.location.hash.replace('#', '') || 'overview';
        if (hv !== this.state.currentView) {
          this.go(hv);
        }
      });

      const hashView = window.location.hash.replace('#', '');
      await this.go(hashView || 'overview');
    } catch (err) {
      document.getElementById('dash-main').innerHTML = `<div class="hv-card hv-banner-error">Session error: ${HVApi.escapeHtml(err.message)}. <a href="/login.html" class="btn btn-primary btn-sm">Sign In</a></div>`;
    }
  },

  async logout() {
    try { await HVApi.post('auth/logout', {}); } catch {}
    window.location.href = '/login.html';
  },

  getEntitlement(featureKey) {
    return this.state.entitlements.find(f => f.feature_key === featureKey) || { status: 'FREE', allowed: true, banner: 'Your first use of this feature is FREE.' };
  },

  renderEntitlementBanner(featureKey) {
    const ent = this.getEntitlement(featureKey);
    const cls = (ent.status === 'FREE' || ent.status === 'SUBSCRIBED' || ent.status === 'ADMIN_UNLIMITED' || ent.status === 'TEMPORARILY_FREE' || ent.status === 'FREE_OVERRIDE' || ent.status === 'TRIAL_ACCESS')
      ? 'hv-banner-free'
      : (ent.status === 'MAINTENANCE' || ent.status === 'SUSPENDED' || ent.status === 'DISABLED')
        ? 'hv-banner-error'
        : (ent.status === 'USED' ? 'hv-banner-paid' : '');
    const badgeLabel = ent.status === 'TEMPORARILY_FREE' ? 'TEMPORARILY FREE ACCESS' : ent.status;
    const upgradeBtn = (!ent.allowed && !['MAINTENANCE', 'SUSPENDED', 'DISABLED', 'LOCKED', 'QUOTA_EXCEEDED'].includes(ent.status))
      ? `<div style="display:flex; gap:8px;">
           <button class="btn btn-secondary btn-sm" onclick="HVDash.buyFeature('${featureKey}')">Unlock Once (₹${ent.effective_price_inr ?? ent.single_use_price_inr})</button>
           <button class="btn btn-primary btn-sm" onclick="HVDash.go('subscription')">Upgrade Plan</button>
         </div>`
      : '';
    return `
      <div class="hv-banner ${cls}" style="margin-bottom:16px;">
        <div>
          <span class="hv-badge ${ent.allowed ? 'hv-badge-bullish' : 'hv-badge-warning'}" style="margin-right:8px;">${HVApi.escapeHtml(badgeLabel)}</span>
          <span style="font-size:13px;">${HVApi.escapeHtml(ent.banner)}</span>
        </div>
        ${upgradeBtn}
      </div>`;
  },

  async refreshEntitlements() {
    const res = await HVApi.get('billing/entitlements');
    this.state.entitlements = res.data.features || [];
  },

  async go(view) {
    this.state.currentView = view;
    if (window.location.hash !== '#' + view) {
      window.location.hash = view;
    }
    document.querySelectorAll('.hv-sidebar-item').forEach(el => {
      el.classList.toggle('active', el.dataset.view === view);
    });
    const sidebar = document.getElementById('dash-sidebar');
    if (sidebar) sidebar.classList.remove('open');

    const map = {
      overview: () => this.renderOverview(),
      analyzer: () => this.renderAnalyzer(),
      mtf: () => this.renderMtf(),
      assistant: () => this.renderAssistant(),
      scanner: () => this.renderScanner(),
      watchlist: () => this.renderWatchlist(),
      tools: () => this.renderTools(),
      journal: () => this.renderJournal(),
      history: () => this.renderHistory(false),
      bookmarks: () => this.renderHistory(true),
      calendar: () => this.renderCalendar(),
      notifications: () => this.renderNotifications(),
      subscription: () => this.renderSubscription(),
      profile: () => this.renderProfile(),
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

  // 1. DASHBOARD OVERVIEW (Matches Reference Layout & Radar Stats)
  async renderOverview() {
    const main = document.getElementById('dash-main');
    main.innerHTML = '<div class="hv-card"><div class="hv-micro-label">Loading Overview...</div></div>';
    try {
      const res = await HVApi.get('dashboard/overview');
      const d = res.data;
      this.state.entitlements = d.entitlements || this.state.entitlements;
      if (d.unread_notifications > 0) {
        const b = document.getElementById('notif-badge');
        b.style.display = 'inline-flex';
        b.textContent = d.unread_notifications;
      }

      const js = d.journal_stats;
      const chartEnt = this.getEntitlement('ai_chart_analysis');
      const freeActive = Boolean(this.state.accessPolicy?.is_free_window_active);
      const tierLabel = this.state.isAdmin
        ? 'Admin Unlimited'
        : freeActive
          ? 'Temporarily Free Access'
          : (this.state.subscription ? HVApi.escapeHtml(this.state.subscription.name) : 'Free First-Use Tier');

      main.innerHTML = `
        <div class="hv-flex-between" style="margin-bottom:20px;">
          <div>
            <h1 style="margin:0; font-size:24px;">Welcome, ${HVApi.escapeHtml(this.state.user.full_name)}</h1>
            <div style="color:var(--text-muted); font-size:13px;">Access Status: <strong style="color:${freeActive ? 'var(--bullish)' : 'var(--text-primary)'};">${tierLabel}</strong></div>
          </div>
          <div style="display:flex; gap:8px;">
            <button class="btn btn-secondary" onclick="HVDash.go('mtf')">Multi-Timeframe</button>
            <button class="btn btn-primary" onclick="HVDash.go('analyzer')">+ New Chart Analysis</button>
          </div>
        </div>
        ${freeActive ? `<div class="hv-banner hv-banner-free" style="margin-bottom:18px;"><span><strong>Temporarily Free Access Active</strong> — All platform modules are unlocked with zero payment or credit deductions.</span></div>` : ''}

        <div class="hv-grid-4" style="margin-bottom:20px;">
          <div class="hv-card hv-card-compact">
            <div class="hv-micro-label">Chart Analysis Access</div>
            <div class="hv-metric-value" style="margin:6px 0; font-size:18px;">${HVApi.escapeHtml(chartEnt.status)}</div>
            <div style="font-size:12px; color:var(--text-muted);">${chartEnt.allowed ? 'Ready to run' : 'Upgrade required'}</div>
          </div>
          <div class="hv-card hv-card-compact">
            <div class="hv-micro-label">Journal Win Rate</div>
            <div class="hv-metric-value" style="margin:6px 0;">${js.win_rate}%</div>
            <div class="hv-bar-track"><div class="hv-bar-fill bullish" style="width:${Math.min(100, js.win_rate)}%"></div></div>
          </div>
          <div class="hv-card hv-card-compact">
            <div class="hv-micro-label">Total Trades Logged</div>
            <div class="hv-metric-value" style="margin:6px 0;">${js.total_trades}</div>
            <div style="font-size:12px; color:var(--text-muted);">Avg R:R ${js.avg_rr}</div>
          </div>
          <div class="hv-card hv-card-compact">
            <div class="hv-micro-label">Net Journal PnL</div>
            <div class="hv-metric-value" style="margin:6px 0; color:${js.net_pnl >= 0 ? 'var(--bullish)' : 'var(--bearish)'};">${js.net_pnl >= 0 ? '+' : ''}${js.net_pnl}</div>
            <div style="font-size:12px; color:var(--text-muted);">Max DD: ${js.max_drawdown}</div>
          </div>
        </div>

        <div class="hv-grid-asymmetric">
          <div style="display:flex; flex-direction:column; gap:16px;">
            <div class="hv-card">
              <div class="hv-flex-between" style="margin-bottom:14px;">
                <h3 style="margin:0; font-size:16px;">Recent AI Chart Analyses</h3>
                <button class="btn btn-ghost btn-sm" onclick="HVDash.go('history')">View All →</button>
              </div>
              ${d.recent_analyses.length ? d.recent_analyses.map(a => `
                <div style="padding:12px 0; border-bottom:1px solid var(--border-subtle); display:flex; justify-content:space-between; align-items:center; gap:10px;">
                  <div>
                    <strong>${HVApi.escapeHtml(a.instrument)}</strong> <span class="hv-badge">${HVApi.escapeHtml(a.timeframe)}</span>
                    <div style="font-size:12px; color:var(--text-muted);">${HVApi.escapeHtml(a.market_code)} • ${HVApi.escapeHtml(a.created_at)}</div>
                  </div>
                  <span class="hv-badge ${String(a.market_bias).includes('BULL') ? 'hv-badge-bullish' : String(a.market_bias).includes('BEAR') ? 'hv-badge-bearish' : ''}">${HVApi.escapeHtml(a.market_bias || a.status)}</span>
                </div>
              `).join('') : '<div style="color:var(--text-muted); font-size:13px;">No chart analyses yet. Upload your first TradingView or MT4/MT5 screenshot!</div>'}
            </div>

            <div class="hv-card">
              <div class="hv-flex-between" style="margin-bottom:12px;">
                <h3 style="margin:0; font-size:16px;">Watchlist Summary</h3>
                <button class="btn btn-ghost btn-sm" onclick="HVDash.go('watchlist')">Manage →</button>
              </div>
              <div style="display:flex; gap:8px; flex-wrap:wrap;">
                ${d.watchlist.length ? d.watchlist.map(w => `<span class="hv-badge">${HVApi.escapeHtml(w.instrument)} (${HVApi.escapeHtml(w.market_code)})</span>`).join('') : '<span style="color:var(--text-muted); font-size:13px;">No instruments added to watchlist yet.</span>'}
              </div>
            </div>
          </div>

          <div class="hv-card">
            <div class="hv-flex-between" style="margin-bottom:10px;">
              <span class="hv-micro-label">Trader Performance Radar</span>
              <span class="hv-badge">Journal Metrics</span>
            </div>
            ${this.renderRadarSvg(js)}
            <div class="hv-grid-2" style="margin-top:14px; gap:10px;">
              <div class="hv-card hv-card-compact"><div class="hv-micro-label">Winning</div><div class="tabular-nums" style="font-size:18px; font-weight:700;">${js.winning_trades}</div></div>
              <div class="hv-card hv-card-compact"><div class="hv-micro-label">Losing</div><div class="tabular-nums" style="font-size:18px; font-weight:700;">${js.losing_trades}</div></div>
            </div>
          </div>
        </div>
      `;
    } catch (e) {
      main.innerHTML = `<div class="hv-card hv-banner-error">${HVApi.escapeHtml(e.message)}</div>`;
    }
  },

  renderRadarSvg(stats) {
    const total = Number(stats.total_trades || 0);
    const wr = total > 0 ? Math.min(1, Math.max(0.08, (stats.win_rate || 0) / 100)) : 0.1;
    const rr = total > 0 ? Math.min(1, Math.max(0.08, ((stats.avg_rr || 0) * 25) / 100)) : 0.1;
    const tr = total > 0 ? Math.min(1, Math.max(0.08, (total * 5) / 100)) : 0.1;
    const ddRatio = total > 0 ? Math.max(0.1, 1 - Math.min(0.9, (stats.max_drawdown || 0) / Math.max(1000, Math.abs(stats.net_pnl || 0) + 1000))) : 0.1;
    const closed = Number(stats.winning_trades || 0) + Number(stats.losing_trades || 0);
    const consistency = closed > 0 ? Math.min(1, Math.max(0.1, (Number(stats.winning_trades || 0) / closed) * 0.8 + (rr * 0.2))) : 0.1;
    const vals = [tr, rr, ddRatio, wr, consistency];
    const pts = vals.map((v, i) => {
      const ang = (Math.PI * 2 * i / 5) - Math.PI / 2;
      const r = 18 + v * 58;
      return `${(100 + r * Math.cos(ang)).toFixed(1)},${(95 + r * Math.sin(ang)).toFixed(1)}`;
    }).join(' ');
    return `
      <svg viewBox="0 0 200 185" style="width:100%; max-height:210px; display:block; margin:auto;">
        <polygon points="100,20 171,72 144,155 56,155 29,72" fill="none" stroke="#262930" stroke-width="1"/>
        <polygon points="100,45 147,79 129,134 71,134 53,79" fill="none" stroke="#202227" stroke-width="1"/>
        <polygon points="${pts}" fill="rgba(255,255,255,0.14)" stroke="#ffffff" stroke-width="1.5"/>
        <text x="100" y="13" fill="#717580" font-size="8" text-anchor="middle">TOTAL TRADES</text>
        <text x="176" y="72" fill="#717580" font-size="8" text-anchor="start">R:R</text>
        <text x="148" y="172" fill="#717580" font-size="8" text-anchor="middle">DRAWDOWN</text>
        <text x="52" y="172" fill="#717580" font-size="8" text-anchor="middle">WIN RATE</text>
        <text x="24" y="72" fill="#717580" font-size="8" text-anchor="end">CONSISTENCY</text>
      </svg>`;
  },

  // 2. CHART INTELLIGENCE + ANNOTATION ENGINE
  renderAnalyzer() {
    const main = document.getElementById('dash-main');
    const markets = this.state.tradingConfig.markets || [];
    const tfs = this.state.tradingConfig.timeframes || [];

    main.innerHTML = `
      <h1 style="margin:0 0 6px; font-size:24px;">Chart Intelligence</h1>
      <p style="color:var(--text-secondary); margin:0 0 16px;">Upload PNG, JPG, JPEG, or WEBP chart screenshots for rule-based SMC/ICT market structure, Order Block, FVG, liquidity, and chart-supported zone analysis.</p>
      ${this.renderEntitlementBanner('ai_chart_analysis')}

      <div class="hv-grid-asymmetric">
        <div class="hv-card">
          <form id="chart-analyze-form" style="display:flex; flex-direction:column; gap:14px;">
            <div class="hv-grid-2">
              <div class="hv-field">
                <label class="hv-micro-label">Market</label>
                <select id="an-market" class="hv-select">
                  ${markets.map(m => `<option value="${HVApi.escapeHtml(m.market_code)}">${HVApi.escapeHtml(m.market_name)}</option>`).join('')}
                </select>
              </div>
              <div class="hv-field">
                <label class="hv-micro-label">Instrument</label>
                <select id="an-instrument" class="hv-select"></select>
              </div>
            </div>

            <div class="hv-grid-3">
              <div class="hv-field">
                <label class="hv-micro-label">Timeframe</label>
                <select id="an-tf" class="hv-select">
                  ${tfs.map(t => `<option value="${HVApi.escapeHtml(t.tf_code)}">${HVApi.escapeHtml(t.tf_code)} (${HVApi.escapeHtml(t.tf_label)})</option>`).join('')}
                </select>
              </div>
              <div class="hv-field">
                <label class="hv-micro-label">Chart Platform</label>
                <select id="an-platform" class="hv-select">
                  <option>TradingView</option><option>MetaTrader 4</option><option>MetaTrader 5</option><option>Other Broker Chart</option>
                </select>
              </div>
              <div class="hv-field">
                <label class="hv-micro-label">Analysis Depth</label>
                <select id="an-depth" class="hv-select">
                  <option value="institutional">Institutional</option><option value="deep">Deep</option><option value="standard">Standard</option>
                </select>
              </div>
            </div>

            <div id="an-dropzone" class="hv-dropzone" onclick="document.getElementById('an-file').click()">
              <input id="an-file" type="file" accept="image/png,image/jpeg,image/webp" style="display:none;" required />
              <div id="an-file-label" style="font-weight:600;">Click or Drop Chart Screenshot (PNG, JPG, JPEG, WEBP • Max 8MB)</div>
              <div id="an-file-meta" style="font-size:12px; color:var(--text-muted); margin-top:4px;">Ensure candles, price scale, and swing structures are crisp and clearly visible</div>
            </div>
            <img id="an-preview" style="display:none; max-height:240px; object-fit:contain; border-radius:8px; border:1px solid var(--border-subtle);" />

            <button type="submit" id="an-submit" class="btn btn-primary btn-lg">Analyze Chart</button>
          </form>
        </div>

        <div id="an-result-panel" class="hv-card">
          <div class="hv-micro-label" style="margin-bottom:8px;">Structured Analysis Output</div>
          <p style="color:var(--text-muted); font-size:13px;">Upload a chart and click Analyze Chart to inspect trend, market structure (HH/HL/LH/LL, BOS, CHoCH), Order Blocks, FVGs, Liquidity, key zones, interactive annotations, and follow-up Q&amp;A.</p>
        </div>
      </div>
    `;

    const mSel = document.getElementById('an-market');
    const iSel = document.getElementById('an-instrument');
    const syncInstruments = () => {
      const m = markets.find(x => x.market_code === mSel.value);
      iSel.innerHTML = (m ? m.instruments : ['EURUSD']).map(inst => `<option>${HVApi.escapeHtml(inst)}</option>`).join('');
    };
    mSel.addEventListener('change', syncInstruments);
    syncInstruments();

    const fileInput = document.getElementById('an-file');
    const setSelectedPreview = (file) => {
      if (!file) return;
      document.getElementById('an-file-label').textContent = file.name;
      document.getElementById('an-file-meta').textContent = `${(file.size / 1024).toFixed(1)} KB • Ready for vision inspection`;
      const prev = document.getElementById('an-preview');
      prev.src = URL.createObjectURL(file);
      prev.style.display = 'block';
    };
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
      const file = fileInput.files[0];
      if (!file) { HVApi.toast('Please select a chart image.', 'error'); return; }

      btn.disabled = true;
      btn.textContent = 'Analyzing Chart Structure...';
      try {
        const fd = new FormData();
        fd.append('chart_image', file);
        fd.append('market_code', mSel.value);
        fd.append('instrument', iSel.value);
        fd.append('timeframe', document.getElementById('an-tf').value);
        fd.append('chart_platform', document.getElementById('an-platform').value);
        fd.append('analysis_depth', document.getElementById('an-depth').value);

        const res = await HVApi.post('ai/analyze-chart', fd);
        this.state.activeReport = res.data;
        await this.refreshEntitlements();
        this.renderAnalysisReport(res.data, document.getElementById('an-result-panel'));
        HVApi.toast(res.message, 'success');
      } catch (err) {
        HVApi.toast(err.message, 'error');
        document.getElementById('an-result-panel').innerHTML = `<div class="hv-banner hv-banner-error">${HVApi.escapeHtml(err.message)}</div>`;
      } finally {
        btn.disabled = false;
        btn.textContent = 'Analyze Chart';
      }
    });
  },

  renderAnalysisReport(data, container, opts = {}) {
    const rep = data.report || {};
    const activeKeys = new Set((rep.annotations || []).map(a => a.concept_key));
    const conceptRows = Object.values(rep.concepts || {});
    const keyZones = Array.isArray(rep.key_zones) ? rep.key_zones : [];
    const fallback = 'Not Identifiable from the uploaded chart.';
    const bias = String(rep.market_bias || fallback);
    const trend = String(rep.market_trend || '');
    const showTrend = trend && trend.toUpperCase() !== bias.toUpperCase() && !trend.toLowerCase().includes('not identifiable');
    let threadUuid = data.assistant_thread_uuid || '';
    const existingFollowUps = Array.isArray(data.follow_up_messages) ? data.follow_up_messages : [];

    container.innerHTML = `
      <div class="hv-flex-between" style="margin-bottom:14px; flex-wrap:wrap; gap:8px;">
        <div style="display:flex; gap:6px; flex-wrap:wrap; align-items:center;">
          <span class="hv-badge ${bias.toUpperCase().includes('BULL') ? 'hv-badge-bullish' : bias.toUpperCase().includes('BEAR') ? 'hv-badge-bearish' : ''}">${HVApi.escapeHtml(bias)}</span>
          ${showTrend ? `<span class="hv-badge hv-badge-info">${HVApi.escapeHtml(trend)}</span>` : ''}
          <span class="hv-badge">Quality: ${HVApi.escapeHtml(rep.image_quality || 'clear')}</span>
        </div>
        <div style="display:flex; gap:6px; flex-wrap:wrap;">
          <button class="btn btn-secondary btn-sm" id="dl-report-btn">Download JSON</button>
          <button class="btn btn-primary btn-sm" onclick="HVDash.askAssistantAbout('${HVApi.escapeHtml(data.analysis_uuid)}')">Full Assistant</button>
          ${opts.onDelete ? `<button class="btn btn-danger btn-sm" id="del-report-btn">Delete</button>` : ''}
        </div>
      </div>

      ${rep.quality_note ? `<div class="hv-banner" style="margin-bottom:12px; font-size:12px;">${HVApi.escapeHtml(rep.quality_note)}</div>` : ''}

      <div id="ann-stage-wrap" style="margin-bottom:12px;"></div>
      <div id="ann-layer-toggles" style="display:flex; gap:6px; flex-wrap:wrap; margin-bottom:14px;"></div>

      <div class="hv-card hv-card-compact" style="margin-bottom:12px; background:var(--bg-canvas);">
        <div class="hv-micro-label">Chart-Supported Setup Levels</div>
        <div class="hv-grid-3" style="margin-top:8px; gap:10px;">
          <div><div class="hv-micro-label">Possible Entry</div><div style="font-size:12.5px; margin-top:3px;">${HVApi.escapeHtml(rep.possible_entry || fallback)}</div></div>
          <div><div class="hv-micro-label">Stop Loss</div><div style="font-size:12.5px; margin-top:3px;">${HVApi.escapeHtml(rep.stop_loss || fallback)}</div></div>
          <div><div class="hv-micro-label">Take Profit</div><div style="font-size:12.5px; margin-top:3px;">${HVApi.escapeHtml(rep.take_profit || fallback)}</div></div>
        </div>
        ${rep.setup_notes ? `<div style="font-size:12px; color:var(--text-secondary); margin-top:8px;">${HVApi.escapeHtml(rep.setup_notes)}</div>` : ''}
      </div>

      ${keyZones.length ? `
        <div class="hv-card hv-card-compact" style="margin-bottom:12px; background:var(--bg-canvas);">
          <div class="hv-micro-label" style="margin-bottom:6px;">Key Zones Identified</div>
          <div style="display:flex; flex-direction:column; gap:6px;">
            ${keyZones.map(z => `
              <div style="font-size:12.5px; border-left:2px solid var(--border-strong); padding-left:8px;">
                <strong>${HVApi.escapeHtml(z.zone_type || 'Zone')}:</strong> ${HVApi.escapeHtml(z.price_or_region || fallback)}
                ${z.rationale ? `<span style="color:var(--text-secondary);"> — ${HVApi.escapeHtml(z.rationale)}</span>` : ''}
              </div>
            `).join('')}
          </div>
        </div>
      ` : ''}

      <div class="hv-card hv-card-compact" style="margin-bottom:12px; background:var(--bg-canvas);">
        <div class="hv-micro-label">Market Structure &amp; Candlesticks</div>
        <p style="margin:6px 0 6px; font-size:13px;">${HVApi.escapeHtml(rep.market_structure_summary || fallback)}</p>
        <div style="font-size:12px; color:var(--text-secondary);"><strong>Candlesticks:</strong> ${HVApi.escapeHtml(rep.candlestick_observations || fallback)}</div>
      </div>

      <div class="hv-micro-label" style="margin-bottom:8px;">Enabled SMC / ICT Concepts</div>
      <div style="display:flex; flex-direction:column; gap:8px; max-height:280px; overflow-y:auto; margin-bottom:14px;">
        ${conceptRows.map(c => `
          <div style="padding:10px; border:1px solid var(--border-subtle); border-radius:8px; background:var(--bg-canvas);">
            <div style="font-weight:600; font-size:12.5px;">${HVApi.escapeHtml(c.name)} <span class="hv-badge">${HVApi.escapeHtml(c.short_code)}</span></div>
            <div style="font-size:12.5px; color:var(--text-secondary); margin-top:4px;">${HVApi.escapeHtml(c.finding)}</div>
          </div>
        `).join('')}
      </div>

      <div class="hv-card hv-card-compact" style="background:var(--bg-canvas); margin-bottom:10px;">
        <div class="hv-micro-label" style="margin-bottom:8px;">Follow-Up Questions About This Chart</div>
        <div id="rep-followup-msgs" style="display:flex; flex-direction:column; gap:8px; max-height:220px; overflow-y:auto; margin-bottom:10px;">
          ${existingFollowUps.length ? existingFollowUps.map(m => `
            <div style="align-self:${m.role === 'user' ? 'flex-end' : 'flex-start'}; background:${m.role === 'user' ? 'var(--bg-elevated)' : 'var(--bg-surface)'}; border:1px solid var(--border-subtle); padding:8px 12px; border-radius:8px; font-size:12.5px; max-width:90%; white-space:pre-wrap;">${HVApi.escapeHtml(m.content)}</div>
          `).join('') : '<div id="rep-followup-empty" style="color:var(--text-muted); font-size:12px;">Ask about any Order Block, BOS/CHoCH, key zone, or invalidation level from this report.</div>'}
        </div>
        <form id="rep-followup-form" style="display:flex; gap:8px;">
          <input id="rep-followup-input" class="hv-input" placeholder="e.g. Why is this BOS confirmed or where is the nearest liquidity pool?" required />
          <button type="submit" id="rep-followup-btn" class="btn btn-secondary btn-sm">Ask</button>
        </form>
      </div>

      <div style="font-size:11.5px; color:var(--text-muted);">${HVApi.escapeHtml(rep.risk_note || '')}</div>
    `;

    const stage = document.getElementById('ann-stage-wrap');
    if (data.image_url) {
      HVAnnotator.render(stage, data.image_url, rep.annotations || [], activeKeys);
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
          HVAnnotator.render(stage, data.image_url, rep.annotations, activeKeys);
        });
      });
    } else {
      togglesWrap.style.display = 'none';
    }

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
        box.innerHTML += `<div style="align-self:flex-start; background:var(--bg-surface); border:1px solid var(--border-subtle); padding:8px 12px; border-radius:8px; font-size:12.5px; max-width:92%; white-space:pre-wrap;">${HVApi.escapeHtml(res.data.reply)}</div>`;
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
    const tfs = (this.state.tradingConfig.timeframes || []).map(t => t.tf_code);

    main.innerHTML = `
      <h1 style="margin:0 0 6px; font-size:24px;">Multi-Timeframe Analysis (MTF)</h1>
      <p style="color:var(--text-secondary); margin:0 0 16px;">Upload 2 to 5 screenshots across different timeframes. Each timeframe is analyzed independently before synthesizing combined alignment.</p>
      ${this.renderEntitlementBanner('multi_timeframe_analysis')}

      <div class="hv-card" style="margin-bottom:20px;">
        <form id="mtf-form" style="display:flex; flex-direction:column; gap:14px;">
          <div class="hv-grid-2">
            <div class="hv-field"><label class="hv-micro-label">Market</label><select id="mtf-market" class="hv-select">${markets.map(m => `<option value="${m.market_code}">${m.market_name}</option>`).join('')}</select></div>
            <div class="hv-field"><label class="hv-micro-label">Instrument</label><input id="mtf-inst" class="hv-input" value="EURUSD" required /></div>
          </div>
          <div id="mtf-rows" class="hv-grid-3">
            ${['D1', '4H', '1H', '15M'].map((defTf, idx) => `
              <div class="hv-card hv-card-compact" style="background:var(--bg-canvas);">
                <label class="hv-micro-label">Chart #${idx + 1} Timeframe</label>
                <select class="hv-select mtf-tf" style="margin:6px 0;">
                  ${tfs.map(t => `<option ${t === defTf ? 'selected' : ''}>${t}</option>`).join('')}
                </select>
                <input type="file" accept="image/png,image/jpeg,image/webp" class="mtf-file" style="font-size:12px; width:100%;" />
              </div>
            `).join('')}
          </div>
          <button type="submit" id="mtf-submit" class="btn btn-primary">Run Multi-Timeframe Synthesis</button>
        </form>
      </div>
      <div id="mtf-output"></div>
    `;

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
        const c = res.data.combined;
        document.getElementById('mtf-output').innerHTML = `
          <div class="hv-card">
            <div class="hv-flex-between" style="margin-bottom:12px;">
              <h3 style="margin:0;">Combined MTF Synthesis</h3>
              <span class="hv-badge hv-badge-info">${HVApi.escapeHtml(c.alignment_status)}</span>
            </div>
            <div class="hv-grid-2">
              <div><div class="hv-micro-label">Higher Timeframe Bias</div><p>${HVApi.escapeHtml(c.higher_timeframe_bias)}</p></div>
              <div><div class="hv-micro-label">Intermediate Structure</div><p>${HVApi.escapeHtml(c.intermediate_market_structure)}</p></div>
              <div><div class="hv-micro-label">Lower Timeframe Structure</div><p>${HVApi.escapeHtml(c.lower_timeframe_structure)}</p></div>
              <div><div class="hv-micro-label">Liquidity Alignment</div><p>${HVApi.escapeHtml(c.liquidity_alignment)}</p></div>
              <div><div class="hv-micro-label">LTF Confirmation</div><p>${HVApi.escapeHtml(c.lower_timeframe_confirmation)}</p></div>
              <div><div class="hv-micro-label">Overall Observation</div><p>${HVApi.escapeHtml(c.overall_market_observation)}</p></div>
            </div>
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
  async renderAssistant() {
    const main = document.getElementById('dash-main');
    main.innerHTML = `
      <h1 style="margin:0 0 6px; font-size:24px;">HARSHVIK GROUP ASSISTANT</h1>
      <p style="color:var(--text-secondary); margin:0 0 14px;">Context-aware SMC/ICT conversational assistant linked to your uploaded chart analyses.</p>
      ${this.renderEntitlementBanner('ai_trading_assistant')}

      <div class="hv-grid-asymmetric">
        <div class="hv-card" style="display:flex; flex-direction:column; height:540px;">
          <div class="hv-flex-between" style="padding-bottom:12px; border-bottom:1px solid var(--border-subtle);">
            <select id="asst-link-analysis" class="hv-select" style="max-width:340px;">
              <option value="">No Linked Chart Analysis (General SMC/ICT)</option>
            </select>
            <button class="btn btn-secondary btn-sm" onclick="HVDash.state.activeThreadUuid=''; HVDash.renderAssistant();">New Chat</button>
          </div>
          <div id="asst-messages" style="flex:1; overflow-y:auto; padding:14px 0; display:flex; flex-direction:column; gap:10px;">
            <div style="color:var(--text-muted); font-size:13px;">Ask about Order Blocks, Liquidity Sweeps, BOS/CHoCH rules, or select a past chart analysis above to inspect it.</div>
          </div>
          <form id="asst-form" style="display:flex; gap:8px; padding-top:10px; border-top:1px solid var(--border-subtle);">
            <input id="asst-input" class="hv-input" placeholder="e.g. Explain this Order Block or why this is a liquidity sweep..." required />
            <button type="submit" class="btn btn-primary">Send</button>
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
        opt.textContent = `${a.instrument} (${a.timeframe}) — ${a.market_bias || a.status}`;
        if (this.state.pendingLinkedUuid === a.uuid) opt.selected = true;
        sel.appendChild(opt);
      });

      document.getElementById('asst-threads').innerHTML = (threadsRes.data || []).map(t => `
        <button class="hv-sidebar-item" onclick="HVDash.loadThread('${t.uuid}')">${HVApi.escapeHtml(t.title)}</button>
      `).join('') || '<div style="color:var(--text-muted); font-size:12px;">No past sessions yet.</div>';
    } catch {}

    document.getElementById('asst-form').addEventListener('submit', async (e) => {
      e.preventDefault();
      const input = document.getElementById('asst-input');
      const text = input.value.trim();
      if (!text) return;
      input.value = '';

      const box = document.getElementById('asst-messages');
      box.innerHTML += `<div style="align-self:flex-end; background:var(--bg-elevated); padding:10px 14px; border-radius:10px; max-width:80%;">${HVApi.escapeHtml(text)}</div>`;
      box.scrollTop = box.scrollHeight;

      try {
        const res = await HVApi.post('ai/assistant/chat', {
          message: text,
          thread_uuid: this.state.activeThreadUuid,
          linked_analysis_uuid: document.getElementById('asst-link-analysis').value,
        });
        this.state.activeThreadUuid = res.data.thread_uuid;
        box.innerHTML += `<div style="align-self:flex-start; background:var(--bg-canvas); border:1px solid var(--border-subtle); padding:10px 14px; border-radius:10px; max-width:88%; white-space:pre-wrap;">${HVApi.escapeHtml(res.data.reply)}</div>`;
        box.scrollTop = box.scrollHeight;
        await this.refreshEntitlements();
      } catch (err) {
        HVApi.toast(err.message, 'error');
      }
    });
  },

  async loadThread(uuid) {
    this.state.activeThreadUuid = uuid;
    const res = await HVApi.get(`ai/assistant/threads/${uuid}`);
    const box = document.getElementById('asst-messages');
    box.innerHTML = (res.data.messages || []).map(m => `
      <div style="align-self:${m.role === 'user' ? 'flex-end' : 'flex-start'}; background:${m.role === 'user' ? 'var(--bg-elevated)' : 'var(--bg-canvas)'}; border:1px solid var(--border-subtle); padding:10px 14px; border-radius:10px; max-width:84%; white-space:pre-wrap;">${HVApi.escapeHtml(m.content)}</div>
    `).join('');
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
          <div class="hv-field"><label class="hv-micro-label">Timeframe</label><select id="sc-tf" class="hv-select"><option value="ALL">All</option><option>15M</option><option>1H</option><option>4H</option></select></div>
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

    main.innerHTML = `
      <h1 style="margin:0 0 14px; font-size:24px;">Market Watchlist & Alerts</h1>
      ${this.renderEntitlementBanner('watchlist_alerts')}
      ${!quotes.data.connected ? `<div class="hv-banner hv-banner-paid" style="margin-bottom:16px;">${HVApi.escapeHtml(quotes.data.message)}</div>` : ''}

      <div class="hv-grid-2">
        <div class="hv-card">
          <h3 style="margin:0 0 12px;">Add Instrument to Watchlist</h3>
          <form id="wl-form" style="display:flex; gap:8px; flex-wrap:wrap; margin-bottom:16px;">
            <select id="wl-mkt" class="hv-select" style="width:140px;"><option>FOREX</option><option>COMMODITIES</option><option>CRYPTO</option><option>INDIAN</option><option>US_EQUITIES</option></select>
            <input id="wl-inst" class="hv-input" style="flex:1;" placeholder="e.g. XAUUSD or NIFTY 50" required />
            <button type="submit" class="btn btn-primary btn-sm">Add</button>
          </form>
          <div>
            ${(res.data.watchlist || []).map(w => `
              <div class="hv-flex-between" style="padding:9px 0; border-bottom:1px solid var(--border-subtle);">
                <span><strong>${HVApi.escapeHtml(w.instrument)}</strong> <span class="hv-badge">${HVApi.escapeHtml(w.market_code)}</span></span>
                <button class="btn btn-ghost btn-sm" onclick="HVApi.del('watchlist/${w.id}').then(()=>HVDash.renderWatchlist())">Remove</button>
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
          ${(res.data.alerts || []).map(a => `
            <div class="hv-flex-between" style="padding:8px 0; border-bottom:1px solid var(--border-subtle); font-size:13px;">
              <span><strong>${HVApi.escapeHtml(a.instrument)}</strong> • ${HVApi.escapeHtml(a.alert_type)} ${a.threshold_value ? '@ ' + a.threshold_value : ''}</span>
              <button class="btn btn-ghost btn-sm" onclick="HVApi.del('alerts/${a.id}').then(()=>HVDash.renderWatchlist())">Delete</button>
            </div>
          `).join('') || '<div style="color:var(--text-muted); font-size:13px;">No alerts configured.</div>'}
        </div>
      </div>
    `;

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

  // 7. TRADING TOOLS (All 8 Calculators)
  renderTools() {
    const main = document.getElementById('dash-main');
    main.innerHTML = `
      <h1 style="margin:0 0 6px; font-size:24px;">Trading Tools & Calculators (8)</h1>
      <p style="color:var(--text-secondary); margin:0 0 14px;">Validated institutional risk and sizing formulas.</p>
      ${this.renderEntitlementBanner('risk_calculator')}
      <div class="hv-grid-2">
        <div class="hv-card">
          <h3>1. Position Size Calculator</h3>
          <div class="hv-grid-2" style="gap:8px;">
            <input id="t-ps-bal" type="number" class="hv-input" value="100000" placeholder="Balance" />
            <input id="t-ps-risk" type="number" step="0.1" class="hv-input" value="1" placeholder="Risk %" />
            <input id="t-ps-entry" type="number" step="any" class="hv-input" value="1.0850" placeholder="Entry" />
            <input id="t-ps-sl" type="number" step="any" class="hv-input" value="1.0825" placeholder="Stop Loss" />
          </div>
          <button class="btn btn-primary btn-sm" style="margin-top:10px;" onclick="HVDash.calcTool('ps')">Calculate</button>
          <div id="t-ps-out" class="tabular-nums" style="margin-top:8px; font-size:12.5px;"></div>
        </div>

        <div class="hv-card">
          <h3>2. Risk / Reward Calculator</h3>
          <div class="hv-grid-3" style="gap:8px;">
            <input id="t-rr-e" type="number" step="any" class="hv-input" value="2400" placeholder="Entry" />
            <input id="t-rr-s" type="number" step="any" class="hv-input" value="2390" placeholder="SL" />
            <input id="t-rr-t" type="number" step="any" class="hv-input" value="2430" placeholder="TP" />
          </div>
          <button class="btn btn-primary btn-sm" style="margin-top:10px;" onclick="HVDash.calcTool('rr')">Calculate</button>
          <div id="t-rr-out" class="tabular-nums" style="margin-top:8px; font-size:12.5px;"></div>
        </div>

        <div class="hv-card">
          <h3>3. Profit / Loss Calculator</h3>
          <div class="hv-grid-4" style="gap:8px;">
            <select id="t-pl-dir" class="hv-select"><option>LONG</option><option>SHORT</option></select>
            <input id="t-pl-e" type="number" step="any" class="hv-input" value="22500" placeholder="Entry" />
            <input id="t-pl-x" type="number" step="any" class="hv-input" value="22750" placeholder="Exit" />
            <input id="t-pl-u" type="number" step="any" class="hv-input" value="50" placeholder="Qty" />
          </div>
          <button class="btn btn-primary btn-sm" style="margin-top:10px;" onclick="HVDash.calcTool('pl')">Calculate</button>
          <div id="t-pl-out" class="tabular-nums" style="margin-top:8px; font-size:12.5px;"></div>
        </div>

        <div class="hv-card">
          <h3>4. Pip Value & 5. Margin Calculator</h3>
          <div class="hv-grid-4" style="gap:8px;">
            <input id="t-pm-lot" type="number" step="0.01" class="hv-input" value="1.0" placeholder="Lots" />
            <input id="t-pm-pip" type="number" step="any" class="hv-input" value="0.0001" placeholder="Pip Size" />
            <input id="t-pm-px" type="number" step="any" class="hv-input" value="1.0850" placeholder="Price" />
            <input id="t-pm-lev" type="number" class="hv-input" value="100" placeholder="Leverage" />
          </div>
          <button class="btn btn-primary btn-sm" style="margin-top:10px;" onclick="HVDash.calcTool('pm')">Calculate Pip & Margin</button>
          <div id="t-pm-out" class="tabular-nums" style="margin-top:8px; font-size:12.5px;"></div>
        </div>

        <div class="hv-card">
          <h3>6. Compound Interest Calculator</h3>
          <div class="hv-grid-3" style="gap:8px;">
            <input id="t-ci-p" type="number" class="hv-input" value="50000" placeholder="Principal" />
            <input id="t-ci-r" type="number" step="0.1" class="hv-input" value="5" placeholder="Monthly %" />
            <input id="t-ci-m" type="number" class="hv-input" value="12" placeholder="Months" />
          </div>
          <button class="btn btn-primary btn-sm" style="margin-top:10px;" onclick="HVDash.calcTool('ci')">Calculate</button>
          <div id="t-ci-out" class="tabular-nums" style="margin-top:8px; font-size:12.5px;"></div>
        </div>

        <div class="hv-card">
          <h3>7. Drawdown & 8. Daily Risk Calculator</h3>
          <div class="hv-grid-4" style="gap:8px;">
            <input id="t-dd-pk" type="number" class="hv-input" value="100000" placeholder="Peak Equity" />
            <input id="t-dd-cur" type="number" class="hv-input" value="90000" placeholder="Current" />
            <input id="t-dd-max" type="number" step="0.1" class="hv-input" value="3" placeholder="Max Daily %" />
            <input id="t-dd-tr" type="number" step="0.1" class="hv-input" value="1" placeholder="Trade %" />
          </div>
          <button class="btn btn-primary btn-sm" style="margin-top:10px;" onclick="HVDash.calcTool('dd')">Calculate</button>
          <div id="t-dd-out" class="tabular-nums" style="margin-top:8px; font-size:12.5px;"></div>
        </div>
      </div>
    `;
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
      }
    } catch (err) {
      HVApi.toast(err.message, 'error');
    }
  },

  // 8. TRADING JOURNAL
  async renderJournal() {
    const main = document.getElementById('dash-main');
    const res = await HVApi.get('journal');
    const s = res.data.stats;
    main.innerHTML = `
      <h1 style="margin:0 0 6px; font-size:24px;">Trading Journal & Performance</h1>
      <p style="color:var(--text-secondary); margin:0 0 14px;">Historical journal metrics track execution discipline and are not a guarantee of future profitability.</p>
      ${this.renderEntitlementBanner('trading_journal')}

      <div class="hv-grid-4" style="margin-bottom:16px;">
        <div class="hv-card hv-card-compact"><div class="hv-micro-label">Total Trades</div><div class="hv-metric-value">${s.total_trades}</div></div>
        <div class="hv-card hv-card-compact"><div class="hv-micro-label">Win Rate</div><div class="hv-metric-value">${s.win_rate}%</div></div>
        <div class="hv-card hv-card-compact"><div class="hv-micro-label">Avg R:R</div><div class="hv-metric-value">${s.avg_rr}</div></div>
        <div class="hv-card hv-card-compact"><div class="hv-micro-label">Net PnL / Max DD</div><div class="hv-metric-value">${s.net_pnl} <span style="font-size:13px; color:var(--text-muted);">/ -${s.max_drawdown}</span></div></div>
      </div>

      <div class="hv-card" style="margin-bottom:16px;">
        <h3 style="margin:0 0 12px;">Record Trade</h3>
        <form id="j-form" class="hv-grid-4" style="gap:10px;">
          <input id="j-inst" class="hv-input" placeholder="Instrument (XAUUSD)" required />
          <select id="j-dir" class="hv-select"><option>LONG</option><option>SHORT</option></select>
          <input id="j-tf" class="hv-input" value="15M" placeholder="Timeframe" />
          <input id="j-strat" class="hv-input" value="SMC Order Block" placeholder="Strategy" />
          <input id="j-entry" type="number" step="any" class="hv-input" placeholder="Entry Price" required />
          <input id="j-sl" type="number" step="any" class="hv-input" placeholder="Stop Loss" required />
          <input id="j-exit" type="number" step="any" class="hv-input" placeholder="Exit Price" />
          <input id="j-pnl" type="number" step="any" class="hv-input" placeholder="PnL Amount" />
          <select id="j-res" class="hv-select"><option>WIN</option><option>LOSS</option><option>BREAKEVEN</option><option>OPEN</option></select>
          <input id="j-notes" class="hv-input" placeholder="Notes / Confluence" style="grid-column:span 2;" />
          <button type="submit" class="btn btn-primary">Save Trade</button>
        </form>
      </div>

      <div class="hv-table-wrap">
        <table class="hv-table">
          <thead><tr><th>Date</th><th>Instrument</th><th>Side</th><th>TF</th><th>Entry / SL / Exit</th><th>R:R</th><th>PnL</th><th>Result</th><th></th></tr></thead>
          <tbody>
            ${(res.data.entries || []).map(e => `
              <tr>
                <td>${HVApi.escapeHtml(e.traded_at)}</td>
                <td><strong>${HVApi.escapeHtml(e.instrument)}</strong><div style="font-size:11px; color:var(--text-muted);">${HVApi.escapeHtml(e.strategy)}</div></td>
                <td><span class="hv-badge ${e.direction === 'LONG' ? 'hv-badge-bullish' : 'hv-badge-bearish'}">${e.direction}</span></td>
                <td>${HVApi.escapeHtml(e.timeframe)}</td>
                <td class="tabular-nums">${e.entry_price} / ${e.stop_loss} / ${e.exit_price ?? '—'}</td>
                <td class="tabular-nums">${e.rr_achieved ?? '—'}</td>
                <td class="tabular-nums">${e.pnl_amount ?? '—'}</td>
                <td><span class="hv-badge">${e.result}</span></td>
                <td><button class="btn btn-ghost btn-sm" onclick="HVApi.del('journal/${e.id}').then(()=>HVDash.renderJournal())">Delete</button></td>
              </tr>
            `).join('') || '<tr><td colspan="9" style="color:var(--text-muted);">No journal entries recorded yet.</td></tr>'}
          </tbody>
        </table>
      </div>
    `;

    document.getElementById('j-form').addEventListener('submit', async (ev) => {
      ev.preventDefault();
      try {
        await HVApi.post('journal', {
          instrument: document.getElementById('j-inst').value,
          direction: document.getElementById('j-dir').value,
          timeframe: document.getElementById('j-tf').value,
          strategy: document.getElementById('j-strat').value,
          entry_price: document.getElementById('j-entry').value,
          stop_loss: document.getElementById('j-sl').value,
          exit_price: document.getElementById('j-exit').value,
          pnl_amount: document.getElementById('j-pnl').value,
          result: document.getElementById('j-res').value,
          notes: document.getElementById('j-notes').value,
        });
        await this.refreshEntitlements();
        this.renderJournal();
      } catch (err) { HVApi.toast(err.message, 'error'); }
    });
  },

  // 9. ANALYSIS HISTORY & BOOKMARKS
  async renderHistory(onlyBookmarks = false) {
    const main = document.getElementById('dash-main');
    const res = await HVApi.get('ai/analyses');
    this.state.analyses = res.data || [];
    const list = onlyBookmarks ? this.state.analyses.filter(a => Number(a.is_bookmarked) === 1) : this.state.analyses;
    main.innerHTML = `
      <div class="hv-flex-between" style="margin-bottom:16px;">
        <h1 style="margin:0; font-size:24px;">${onlyBookmarks ? 'Bookmarked Analyses' : 'Analysis History & Bookmarks'}</h1>
        <div class="hv-tabs">
          <button class="hv-tab ${!onlyBookmarks ? 'active' : ''}" onclick="HVDash.renderHistory(false)">All Reports</button>
          <button class="hv-tab ${onlyBookmarks ? 'active' : ''}" onclick="HVDash.renderHistory(true)">Bookmarked</button>
        </div>
      </div>
      <div class="hv-table-wrap">
        <table class="hv-table">
          <thead><tr><th>Date</th><th>Market / Instrument</th><th>Type / TF</th><th>Bias</th><th>Billing</th><th>Actions</th></tr></thead>
          <tbody>
            ${list.map((a) => {
              const safeUuid = HVApi.escapeHtml(a.uuid);
              return `
              <tr>
                <td>${HVApi.escapeHtml(a.created_at)}</td>
                <td><strong>${HVApi.escapeHtml(a.instrument)}</strong> (${HVApi.escapeHtml(a.market_code)})</td>
                <td>${HVApi.escapeHtml(a.analysis_type)} • ${HVApi.escapeHtml(a.timeframe)}</td>
                <td><span class="hv-badge">${HVApi.escapeHtml(a.market_bias || a.status)}</span></td>
                <td><span class="hv-badge">${HVApi.escapeHtml(a.billing_mode)}</span></td>
                <td style="display:flex; gap:6px; flex-wrap:wrap;">
                  <button class="btn btn-secondary btn-sm" onclick="HVDash.openHistoryDetail('${safeUuid}', ${onlyBookmarks})">Inspect</button>
                  <button class="btn btn-ghost btn-sm" onclick="HVApi.post('ai/analyses/${safeUuid}/bookmark').then(()=>HVDash.renderHistory(${onlyBookmarks}))">${a.is_bookmarked ? '★' : '☆'}</button>
                  <button class="btn btn-danger btn-sm" onclick="HVDash.deleteAnalysis('${safeUuid}', ${onlyBookmarks})">Delete</button>
                </td>
              </tr>`;
            }).join('') || `<tr><td colspan="6" style="color:var(--text-muted);">${onlyBookmarks ? 'No bookmarked analyses yet.' : 'No analyses stored yet.'}</td></tr>`}
          </tbody>
        </table>
      </div>
      <div id="hist-detail" style="margin-top:18px;"></div>
    `;
  },

  async openHistoryDetail(uuid, onlyBookmarks = false) {
    const target = document.getElementById('hist-detail');
    target.innerHTML = '<div class="hv-card"><div class="hv-micro-label">Loading saved report...</div></div>';
    try {
      const res = await HVApi.get(`ai/analyses/${uuid}`);
      const a = res.data;
      target.innerHTML = '<div class="hv-card" id="hist-card-inner"></div>';
      const inner = document.getElementById('hist-card-inner');
      if (a.analysis_type === 'single_chart' && a.report) {
        this.renderAnalysisReport({
          analysis_uuid: a.uuid,
          image_url: a.image_url,
          report: a.report,
          assistant_thread_uuid: a.assistant_thread_uuid || '',
          follow_up_messages: a.follow_up_messages || [],
        }, inner, {
          onDelete: () => this.deleteAnalysis(a.uuid, onlyBookmarks),
        });
      } else {
        inner.innerHTML = `
          <div class="hv-flex-between" style="margin-bottom:10px;">
            <h3 style="margin:0;">${HVApi.escapeHtml(a.instrument)} (${HVApi.escapeHtml(a.timeframe)}) — MTF Report</h3>
            <button class="btn btn-danger btn-sm" onclick="HVDash.deleteAnalysis('${a.uuid}', ${onlyBookmarks})">Delete</button>
          </div>
          <pre style="white-space:pre-wrap; font-size:12px;">${HVApi.escapeHtml(JSON.stringify(a.report, null, 2))}</pre>`;
      }
      target.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    } catch (err) {
      target.innerHTML = `<div class="hv-banner hv-banner-error">${HVApi.escapeHtml(err.message)}</div>`;
    }
  },

  async deleteAnalysis(uuid, onlyBookmarks = false) {
    if (!window.confirm('Delete this saved chart analysis report permanently?')) {
      return;
    }
    try {
      await HVApi.del(`ai/analyses/${uuid}`);
      HVApi.toast('Analysis report deleted.', 'success');
      await this.renderHistory(onlyBookmarks);
    } catch (err) {
      HVApi.toast(err.message, 'error');
    }
  },

  // 10. ECONOMIC CALENDAR
  async renderCalendar() {
    const main = document.getElementById('dash-main');
    const res = await HVApi.get('market/economic-calendar');
    const d = res.data;
    main.innerHTML = `
      <h1 style="margin:0 0 8px; font-size:24px;">Economic Calendar & Macro Events</h1>
      <p style="color:var(--text-secondary); margin:0 0 16px;">Published macroeconomic event schedule clearly separated from AI chart interpretation.</p>
      ${!d.connected ? `<div class="hv-banner hv-banner-paid" style="margin-bottom:16px;">${HVApi.escapeHtml(d.message)}</div>` : ''}
      <div class="hv-table-wrap">
        <table class="hv-table">
          <thead><tr><th>Date/Time (UTC)</th><th>Country</th><th>Event</th><th>Impact</th><th>Previous</th><th>Forecast</th><th>Actual</th></tr></thead>
          <tbody>
            ${(d.events || []).map(ev => `
              <tr>
                <td class="tabular-nums">${HVApi.escapeHtml(ev.datetime_utc)}</td>
                <td>${HVApi.escapeHtml(ev.country)}</td>
                <td><strong>${HVApi.escapeHtml(ev.event)}</strong></td>
                <td><span class="hv-badge ${ev.impact === 'HIGH' ? 'hv-badge-bearish' : ''}">${HVApi.escapeHtml(ev.impact)}</span></td>
                <td class="tabular-nums">${HVApi.escapeHtml(ev.previous)}</td>
                <td class="tabular-nums">${HVApi.escapeHtml(ev.forecast)}</td>
                <td class="tabular-nums">${HVApi.escapeHtml(ev.actual)}</td>
              </tr>
            `).join('') || '<tr><td colspan="7" style="color:var(--text-muted);">Connect FINNHUB_API_KEY or TRADING_ECONOMICS_KEY in .env to stream live calendar events.</td></tr>'}
          </tbody>
        </table>
      </div>
    `;
  },

  // 11. NOTIFICATIONS
  async renderNotifications() {
    const main = document.getElementById('dash-main');
    const res = await HVApi.get('notifications');
    main.innerHTML = `
      <div class="hv-flex-between" style="margin-bottom:16px;">
        <h1 style="margin:0; font-size:24px;">Notifications</h1>
        <button class="btn btn-secondary btn-sm" onclick="HVApi.post('notifications/read-all').then(()=>HVDash.renderNotifications())">Mark All Read</button>
      </div>
      <div class="hv-card">
        ${(res.data || []).map(n => `
          <div style="padding:12px 0; border-bottom:1px solid var(--border-subtle); opacity:${n.is_read ? 0.65 : 1};">
            <div class="hv-flex-between"><strong>${HVApi.escapeHtml(n.title)}</strong><span class="hv-badge">${HVApi.escapeHtml(n.category)}</span></div>
            <div style="font-size:13px; color:var(--text-secondary); margin-top:4px;">${HVApi.escapeHtml(n.message)}</div>
          </div>
        `).join('') || '<div style="color:var(--text-muted);">No notifications.</div>'}
      </div>
    `;
  },

  // 12. SUBSCRIPTION & FEATURE ACCESS MANAGEMENT
  async renderSubscription() {
    const main = document.getElementById('dash-main');
    const [cat, hist] = await Promise.all([HVApi.get('billing/catalog'), HVApi.get('billing/history')]);
    const plans = (cat.data.plans || []).filter(p => p.price_inr > 0);
    await this.refreshEntitlements();

    const pol = cat.data.access_policy || {};
    const polBanner = pol.global_mode === 'maintenance'
      ? `<div class="hv-banner hv-banner-error" style="margin-bottom:16px;"><span>${HVApi.escapeHtml(pol.maintenance_message || 'Platform maintenance active.')}</span></div>`
      : pol.is_free_window_active
        ? `<div class="hv-banner hv-banner-free" style="margin-bottom:16px;"><span><strong>Temporarily Free Access Active</strong> — Existing subscriptions, plans, and credits remain preserved${pol.expires_at ? ' (scheduled until ' + HVApi.escapeHtml(pol.expires_at) + ')' : ''}.</span></div>`
        : '';

    main.innerHTML = `
      <h1 style="margin:0 0 16px; font-size:24px;">Subscription &amp; Feature Entitlements</h1>
      ${polBanner}

      <div class="hv-grid-3" style="margin-bottom:24px;">
        ${plans.map(p => `
          <div class="hv-card">
            <div class="hv-micro-label">${HVApi.escapeHtml(p.name)}</div>
            <div class="hv-metric-value" style="margin:8px 0;">₹${p.price_inr}<span style="font-size:13px; color:var(--text-muted);">/mo</span></div>
            <ul style="font-size:12.5px; color:var(--text-secondary); padding-left:16px; margin-bottom:16px;">
              ${(p.features || []).map(f => `<li>${HVApi.escapeHtml(f)}</li>`).join('')}
            </ul>
            <button class="btn btn-primary" style="width:100%;" onclick="HVDash.startCheckout('subscription', '${p.slug}')">Subscribe with Razorpay</button>
          </div>
        `).join('')}
      </div>

      <div class="hv-card" style="margin-bottom:20px;">
        <h3 style="margin:0 0 12px;">Your Per-Feature Access Status</h3>
        <div class="hv-table-wrap">
          <table class="hv-table">
            <thead><tr><th>Feature</th><th>Status</th><th>Single-Use Price</th><th>Action</th></tr></thead>
            <tbody>
              ${this.state.entitlements.map(f => `
                <tr>
                  <td><strong>${HVApi.escapeHtml(f.name)}</strong><div style="font-size:12px; color:var(--text-muted);">${HVApi.escapeHtml(f.banner)}</div></td>
                  <td><span class="hv-badge ${f.allowed ? 'hv-badge-bullish' : 'hv-badge-warning'}">${HVApi.escapeHtml(f.status)}</span></td>
                  <td class="tabular-nums">₹${f.promo_price_inr ?? f.single_use_price_inr}</td>
                  <td>${!f.allowed ? `<button class="btn btn-secondary btn-sm" onclick="HVDash.buyFeature('${f.feature_key}')">Buy 1 Use</button>` : 'Available'}</td>
                </tr>
              `).join('')}
            </tbody>
          </table>
        </div>
      </div>

      <div class="hv-card">
        <h3 style="margin:0 0 12px;">Transaction History</h3>
        <div class="hv-table-wrap">
          <table class="hv-table">
            <thead><tr><th>Date</th><th>Type</th><th>Target</th><th>Amount</th><th>Status</th></tr></thead>
            <tbody>
              ${(hist.data.payments || []).map(p => `
                <tr><td>${p.created_at}</td><td>${p.payment_type}</td><td>${p.target_slug}</td><td class="tabular-nums">₹${p.amount_inr}</td><td><span class="hv-badge">${p.status}</span></td></tr>
              `).join('') || '<tr><td colspan="5" style="color:var(--text-muted);">No payments recorded.</td></tr>'}
            </tbody>
          </table>
        </div>
      </div>
    `;
  },

  buyFeature(featureKey) {
    this.startCheckout('feature_purchase', featureKey);
  },

  async startCheckout(paymentType, targetSlug) {
    try {
      const orderRes = await HVApi.post('billing/create-order', { payment_type: paymentType, target_slug: targetSlug });
      const o = orderRes.data;
      if (typeof Razorpay === 'undefined') {
        HVApi.toast('Razorpay Checkout script failed to load.', 'error');
        return;
      }
      const rzp = new Razorpay({
        key: o.key_id,
        amount: o.amount_paise,
        currency: o.currency,
        name: 'HARSHVIK GROUP',
        description: `${paymentType}: ${targetSlug}`,
        order_id: o.order_id,
        handler: async (resp) => {
          try {
            const ver = await HVApi.post('billing/verify-payment', {
              razorpay_order_id: resp.razorpay_order_id,
              razorpay_payment_id: resp.razorpay_payment_id,
              razorpay_signature: resp.razorpay_signature,
            });
            HVApi.toast(ver.message, 'success');
            await this.refreshEntitlements();
            this.renderSubscription();
          } catch (err) {
            HVApi.toast(err.message, 'error');
          }
        },
        theme: { color: '#111215' },
      });
      rzp.open();
    } catch (err) {
      HVApi.toast(err.message, 'error');
    }
  },

  // 13. PROFILE & SETTINGS
  renderProfile() {
    const u = this.state.user;
    const main = document.getElementById('dash-main');
    main.innerHTML = `
      <h1 style="margin:0 0 16px; font-size:24px;">Profile & Settings</h1>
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
          document.getElementById('user-initials').textContent = newName.slice(0, 2).toUpperCase();
        }
        HVApi.toast('Profile updated.', 'success');
      } catch (err) {
        HVApi.toast(err.message || 'Unable to update profile.', 'error');
      }
    });
  },
};

document.addEventListener('DOMContentLoaded', () => HVDash.init());
