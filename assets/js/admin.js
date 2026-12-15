/**
 * HARSHVIK GROUP - Admin Control Center Controller
 */

const HVAdmin = {
  state: { user: null, currentView: 'overview', acTab: 'global', acOverview: null, acSelectedUserId: null },

  async init() {
    try {
      const me = await HVApi.get('auth/me');
      if (!me.data.authenticated || !me.data.is_admin) {
        window.location.href = '/admin-login.html';
        return;
      }
      this.state.user = me.data.user;
      HVApi.csrfToken = me.data.csrf_token || '';

      const tmToggle = document.getElementById('testing-mode-toggle');
      tmToggle.checked = Boolean(Number(this.state.user.testing_mode_enabled));
      tmToggle.addEventListener('change', async () => {
        await HVApi.post('admin/testing-mode', { enabled: tmToggle.checked });
        HVApi.toast(`Admin Testing Mode ${tmToggle.checked ? 'ENABLED (test records isolated)' : 'DISABLED'}`, 'success');
      });

      this.go(window.location.hash.replace('#', '') || 'overview');
    } catch (err) {
      document.getElementById('adm-main').innerHTML = `<div class="hv-card hv-banner-error">${HVApi.escapeHtml(err.message)}</div>`;
    }
  },

  async logout() {
    try { await HVApi.post('auth/logout', {}); } catch {}
    window.location.href = '/admin-login.html';
  },

  go(view) {
    this.state.currentView = view;
    window.location.hash = view;
    document.querySelectorAll('#adm-sidebar .hv-sidebar-item').forEach(el => {
      el.classList.toggle('active', el.dataset.view === view);
    });
    document.getElementById('adm-sidebar').classList.remove('open');

    const routes = {
      overview: () => this.renderOverview(),
      testing: () => this.renderTesting(),
      'ai-config': () => this.renderAiConfig(),
      concepts: () => this.renderConcepts(),
      markets: () => this.renderMarkets(),
      prompts: () => this.renderPrompts(),
      signals: () => this.renderSignalsAdmin(),
      notifications: () => this.renderNotificationsAdmin(),
      'access-control': () => this.renderAccessControl(),
      users: () => this.renderUsers(),
      monetization: () => this.renderMonetization(),
      payments: () => this.renderPayments(),
      'api-usage': () => this.renderApiUsage(),
      analyses: () => this.renderAnalyses(),
      'chart-monitor': () => this.renderChartMonitor(),
      'market-status': () => this.renderMarketStatus(),
      settings: () => this.renderSettings(),
      audit: () => this.renderAudit(),
    };
    (routes[view] || routes.overview)();
  },

  async renderOverview() {
    const main = document.getElementById('adm-main');
    const res = await HVApi.get('admin/overview');
    const d = res.data;
    main.innerHTML = `
      <div class="hv-flex-between" style="margin-bottom:20px;">
        <div>
          <h1 style="margin:0; font-size:24px;">Admin Control Center</h1>
          <div style="color:var(--text-muted); font-size:13px;">Unlimited Free Admin Access • Live Platform Telemetry</div>
        </div>
        <span class="hv-badge ${d.testing_mode_enabled ? 'hv-badge-warning' : 'hv-badge-bullish'}">
          ${d.testing_mode_enabled ? 'Testing Mode Active' : 'Production Mode'}
        </span>
      </div>

      <div class="hv-grid-4" style="margin-bottom:20px;">
        <div class="hv-card hv-card-compact"><div class="hv-micro-label">Registered Customers</div><div class="hv-metric-value">${d.total_customers}</div></div>
        <div class="hv-card hv-card-compact"><div class="hv-micro-label">Active Subscriptions</div><div class="hv-metric-value">${d.active_subscriptions}</div></div>
        <div class="hv-card hv-card-compact"><div class="hv-micro-label">Live Analyses</div><div class="hv-metric-value">${d.total_analyses}</div><div style="font-size:11px; color:var(--text-muted);">Test isolated: ${d.test_analyses_isolated}</div></div>
        <div class="hv-card hv-card-compact"><div class="hv-micro-label">Demo Accounts / Open</div><div class="hv-metric-value">${d.demo_accounts_count ?? 0} / ${d.open_demo_positions ?? 0}</div><div style="font-size:11px; color:var(--text-muted);">Verified Rev: ₹${d.total_revenue_inr}</div></div>
      </div>

      <div class="hv-card" style="margin-bottom:18px;">
        <h3 style="margin:0 0 12px;">External Integration Readiness</h3>
        <div style="display:flex; gap:10px; flex-wrap:wrap;">
          <span class="hv-badge ${d.gemini_configured ? 'hv-badge-bullish' : 'hv-badge-bearish'}">Gemini Vision: ${d.gemini_configured ? 'CONFIGURED' : 'MISSING KEY'}</span>
          <span class="hv-badge ${d.razorpay_configured ? 'hv-badge-bullish' : 'hv-badge-warning'}">Razorpay: ${d.razorpay_configured ? 'CONFIGURED' : 'NOT CONFIGURED'}</span>
          <span class="hv-badge ${d.google_configured ? 'hv-badge-bullish' : 'hv-badge-warning'}">Google OAuth: ${d.google_configured ? 'CONFIGURED' : 'NOT CONFIGURED'}</span>
        </div>
      </div>

      <div class="hv-card">
        <div class="hv-flex-between" style="flex-wrap:wrap; gap:10px;">
          <div>
            <div class="hv-micro-label">Global Access &amp; Monetization Policy</div>
            <div style="margin-top:6px; display:flex; gap:8px; flex-wrap:wrap; align-items:center;">
              <span class="hv-badge ${d.access_policy?.is_free_window_active ? 'hv-badge-bullish' : d.access_policy?.global_mode === 'maintenance' ? 'hv-badge-bearish' : 'hv-badge-info'}">Mode: ${HVApi.escapeHtml(d.access_policy?.global_mode || 'paid_for_everyone')}</span>
              <span class="hv-badge">${d.access_policy?.temporary_free_mode ? 'TEMPORARY_FREE_MODE: ON (' + HVApi.escapeHtml(d.access_policy.temp_free_scope) + ')' : 'TEMPORARY_FREE_MODE: OFF'}</span>
              ${d.access_policy?.expires_at ? `<span style="font-size:12px; color:var(--text-muted);">Expires: ${HVApi.escapeHtml(d.access_policy.expires_at)}</span>` : ''}
            </div>
          </div>
          <button class="btn btn-primary btn-sm" onclick="HVAdmin.go('access-control')">Open Access Control Center →</button>
        </div>
      </div>
    `;
  },

  renderTesting() {
    document.getElementById('adm-main').innerHTML = `
      <h1 style="margin:0 0 8px; font-size:24px;">Admin Testing Mode</h1>
      <p style="color:var(--text-secondary); margin:0 0 18px;">Run unlimited AI chart analyses, multi-timeframe workflows, and AI Assistant tests without paying or polluting real customer metrics.</p>
      <div class="hv-grid-2">
        <div class="hv-card">
          <h3>Quick Launch Customer Modules (Admin Free)</h3>
          <div style="display:flex; gap:10px; flex-wrap:wrap; margin-top:12px;">
            <a href="/dashboard/#analyzer" class="btn btn-primary btn-sm">Test Chart Analyzer</a>
            <a href="/dashboard/#mtf" class="btn btn-secondary btn-sm">Test MTF Engine</a>
            <a href="/dashboard/#assistant" class="btn btn-secondary btn-sm">Test AI Assistant</a>
            <a href="/dashboard/#scanner" class="btn btn-secondary btn-sm">Test Market Scanner</a>
          </div>
        </div>
        <div class="hv-card">
          <h3>Trial & Entitlement Controls</h3>
          <p style="color:var(--text-secondary); font-size:13px;">Toggle Testing Mode in the top bar to mark test AI analyses and API cost logs with <code>is_test_record = 1</code>, or reset any test customer's free trials inside Customer Management.</p>
          <button class="btn btn-secondary btn-sm" onclick="HVAdmin.go('users')">Manage Test Accounts →</button>
        </div>
      </div>
    `;
  },

  async renderAiConfig() {
    const main = document.getElementById('adm-main');
    const res = await HVApi.get('admin/ai-config');
    const c = res.data.config;
    const activeGemini = c.resolved_gemini_model || (String(c.openai_model || '').startsWith('gemini-') ? c.openai_model : 'gemini-3.5-flash-lite');
    const modelOptions = Array.from(new Set([activeGemini, ...(Array.isArray(c.available_gemini_models) ? c.available_gemini_models : []), 'gemini-3.5-flash-lite', 'gemini-2.5-flash', 'gemini-2.5-flash-lite', 'gemini-2.0-flash'].filter(Boolean)));
    main.innerHTML = `
      <h1 style="margin:0 0 8px; font-size:24px;">AI Configuration, System Instructions & Rules</h1>
      <p style="color:var(--text-secondary); margin:0 0 16px;">Changes save directly to MySQL, govern every live Google Gemini Vision call immediately, and archive a new Prompt Version.</p>

      <div class="hv-card">
        <form id="ai-cfg-form" style="display:flex; flex-direction:column; gap:14px;">
          <div class="hv-grid-4">
            <div class="hv-field"><label class="hv-micro-label">Methodology Name</label><input id="ai-meth" class="hv-input" value="${HVApi.escapeHtml(c.methodology_name)}" /></div>
            <div class="hv-field"><label class="hv-micro-label">Gemini Vision Model</label><select id="ai-model" class="hv-select">${modelOptions.map(m => `<option value="${HVApi.escapeHtml(m)}" ${activeGemini === m ? 'selected' : ''}>${HVApi.escapeHtml(m)}</option>`).join('')}</select></div>
            <div class="hv-field"><label class="hv-micro-label">Response Length</label><select id="ai-len" class="hv-select"><option ${c.response_length === 'concise' ? 'selected' : ''}>concise</option><option ${c.response_length === 'standard' ? 'selected' : ''}>standard</option><option ${c.response_length === 'detailed' ? 'selected' : ''}>detailed</option></select></div>
            <div class="hv-field"><label class="hv-micro-label">Language</label><input id="ai-lang" class="hv-input" value="${HVApi.escapeHtml(c.ai_language)}" /></div>
          </div>

          <div class="hv-field">
            <label class="hv-micro-label">Master System Instructions</label>
            <textarea id="ai-sys" class="hv-textarea" style="min-height:130px; font-family:var(--font-mono); font-size:12.5px;">${HVApi.escapeHtml(c.system_instructions)}</textarea>
          </div>

          <div class="hv-grid-2">
            <div class="hv-field"><label class="hv-micro-label">BOS Confirmation Rules</label><textarea id="ai-bos" class="hv-textarea">${HVApi.escapeHtml(c.bos_rules || '')}</textarea></div>
            <div class="hv-field"><label class="hv-micro-label">CHoCH Confirmation Rules</label><textarea id="ai-choch" class="hv-textarea">${HVApi.escapeHtml(c.choch_rules || '')}</textarea></div>
            <div class="hv-field"><label class="hv-micro-label">Order Block Validity Rules</label><textarea id="ai-ob" class="hv-textarea">${HVApi.escapeHtml(c.ob_validity_rules || '')}</textarea></div>
            <div class="hv-field"><label class="hv-micro-label">FVG Identification Rules</label><textarea id="ai-fvg" class="hv-textarea">${HVApi.escapeHtml(c.fvg_rules || '')}</textarea></div>
            <div class="hv-field"><label class="hv-micro-label">Liquidity Rules</label><textarea id="ai-liq" class="hv-textarea">${HVApi.escapeHtml(c.liquidity_rules || '')}</textarea></div>
            <div class="hv-field"><label class="hv-micro-label">Market Bias Rules</label><textarea id="ai-bias" class="hv-textarea">${HVApi.escapeHtml(c.market_bias_rules || '')}</textarea></div>
          </div>

          <div class="hv-grid-3">
            <div class="hv-field"><label class="hv-micro-label">Temperature (0.0 - 1.0)</label><input id="ai-temp" type="number" step="0.05" class="hv-input" value="${c.temperature}" /></div>
            <div class="hv-field"><label class="hv-micro-label">Max Tokens</label><input id="ai-maxt" type="number" class="hv-input" value="${c.max_tokens}" /></div>
            <div class="hv-field"><label class="hv-micro-label">Version Change Note</label><input id="ai-note" class="hv-input" placeholder="e.g. Tightened OB displacement check" /></div>
          </div>
          <button type="submit" class="btn btn-primary">Save AI Instructions & Create Version</button>
        </form>
      </div>
    `;

    document.getElementById('ai-cfg-form').addEventListener('submit', async (e) => {
      e.preventDefault();
      const resSave = await HVApi.put('admin/ai-config', {
        methodology_name: document.getElementById('ai-meth').value,
        openai_model: document.getElementById('ai-model').value,
        response_length: document.getElementById('ai-len').value,
        ai_language: document.getElementById('ai-lang').value,
        system_instructions: document.getElementById('ai-sys').value,
        bos_rules: document.getElementById('ai-bos').value,
        choch_rules: document.getElementById('ai-choch').value,
        ob_validity_rules: document.getElementById('ai-ob').value,
        fvg_rules: document.getElementById('ai-fvg').value,
        liquidity_rules: document.getElementById('ai-liq').value,
        market_bias_rules: document.getElementById('ai-bias').value,
        temperature: document.getElementById('ai-temp').value,
        max_tokens: document.getElementById('ai-maxt').value,
        change_note: document.getElementById('ai-note').value,
      });
      HVApi.toast(resSave.message, 'success');
    });
  },

  async renderConcepts() {
    const main = document.getElementById('adm-main');
    const res = await HVApi.get('admin/ai-config');
    const list = res.data.concepts || [];
    main.innerHTML = `
      <h1 style="margin:0 0 8px; font-size:24px;">Trading Concepts Manager (Independent ON/OFF)</h1>
      <p style="color:var(--text-secondary); margin:0 0 16px;">Only enabled concepts are passed to Google Gemini Vision and permitted in customer reports.</p>
      <div class="hv-table-wrap">
        <table class="hv-table">
          <thead><tr><th>Concept</th><th>Category</th><th>Enabled</th><th>Validity Rule</th><th>Save</th></tr></thead>
          <tbody>
            ${list.map(c => `
              <tr>
                <td><strong>${HVApi.escapeHtml(c.name)}</strong> <span class="hv-badge">${HVApi.escapeHtml(c.short_code)}</span></td>
                <td>${HVApi.escapeHtml(c.category)}</td>
                <td><input type="checkbox" id="con-en-${c.id}" ${Number(c.is_enabled) ? 'checked' : ''} /></td>
                <td><input class="hv-input" id="con-rule-${c.id}" value="${HVApi.escapeHtml(c.validity_rules || '')}" /></td>
                <td><button class="btn btn-secondary btn-sm" onclick="HVAdmin.saveConcept(${c.id})">Save</button></td>
              </tr>
            `).join('')}
          </tbody>
        </table>
      </div>
    `;
  },

  async saveConcept(id) {
    await HVApi.patch('admin/concepts', {
      id,
      is_enabled: document.getElementById(`con-en-${id}`).checked,
      validity_rules: document.getElementById(`con-rule-${id}`).value,
    });
    HVApi.toast('Concept updated.', 'success');
  },

  async renderMarkets() {
    const res = await HVApi.get('admin/markets-timeframes');
    document.getElementById('adm-main').innerHTML = `
      <h1 style="margin:0 0 16px; font-size:24px;">Markets & Timeframes Configuration</h1>
      <div class="hv-grid-2">
        <div class="hv-card">
          <h3>Markets</h3>
          ${res.data.markets.map(m => `
            <div class="hv-flex-between" style="padding:10px 0; border-bottom:1px solid var(--border-subtle);">
              <div><strong>${HVApi.escapeHtml(m.market_name)}</strong> (${m.market_code})</div>
              <input type="checkbox" ${Number(m.is_enabled) ? 'checked' : ''} onchange="HVApi.patch('admin/markets',{id:${m.id},is_enabled:this.checked}).then(()=>HVApi.toast('Market saved','success'))" />
            </div>
          `).join('')}
        </div>
        <div class="hv-card">
          <h3>Timeframes</h3>
          ${res.data.timeframes.map(t => `
            <div class="hv-flex-between" style="padding:10px 0; border-bottom:1px solid var(--border-subtle);">
              <div><strong>${t.tf_code}</strong> — ${HVApi.escapeHtml(t.tf_label)}</div>
              <input type="checkbox" ${Number(t.is_enabled) ? 'checked' : ''} onchange="HVApi.patch('admin/timeframes',{id:${t.id},is_enabled:this.checked}).then(()=>HVApi.toast('Timeframe saved','success'))" />
            </div>
          `).join('')}
        </div>
      </div>
    `;
  },

  async renderPrompts() {
    const res = await HVApi.get('admin/ai-config');
    document.getElementById('adm-main').innerHTML = `
      <h1 style="margin:0 0 16px; font-size:24px;">Prompt Version Control</h1>
      <div class="hv-table-wrap">
        <table class="hv-table">
          <thead><tr><th>Version</th><th>Methodology</th><th>Note</th><th>Created</th><th>Action</th></tr></thead>
          <tbody>
            ${(res.data.versions || []).map(v => `
              <tr>
                <td><span class="hv-badge">${HVApi.escapeHtml(v.version_tag)}</span></td>
                <td>${HVApi.escapeHtml(v.methodology_name)}</td>
                <td>${HVApi.escapeHtml(v.change_note || '')}</td>
                <td>${v.created_at}</td>
                <td><button class="btn btn-secondary btn-sm" onclick="HVApi.post('admin/prompt-versions/rollback',{version_id:${v.id}}).then(r=>HVApi.toast(r.message,'success'))">Rollback</button></td>
              </tr>
            `).join('')}
          </tbody>
        </table>
      </div>
    `;
  },

  async renderUsers() {
    const res = await HVApi.get('admin/users');
    document.getElementById('adm-main').innerHTML = `
      <h1 style="margin:0 0 16px; font-size:24px;">Customer & Free Trial Management</h1>
      <div class="hv-table-wrap">
        <table class="hv-table">
          <thead><tr><th>User</th><th>Contact</th><th>Role</th><th>Status</th><th>Analyses / Trials</th><th>Actions</th></tr></thead>
          <tbody>
            ${(res.data || []).map(u => `
              <tr>
                <td><strong>${HVApi.escapeHtml(u.full_name)}</strong></td>
                <td style="font-size:12px;">${HVApi.escapeHtml(u.phone_e164 || u.email || '—')}</td>
                <td><span class="hv-badge">${u.role_slug}</span></td>
                <td><span class="hv-badge ${u.account_status === 'active' ? 'hv-badge-bullish' : 'hv-badge-bearish'}">${u.account_status}</span></td>
                <td class="tabular-nums">${u.total_analyses} / ${u.free_trials_used}</td>
                <td style="display:flex; gap:6px;">
                  ${u.role_slug === 'customer' ? `
                    <button class="btn btn-secondary btn-sm" onclick="HVApi.patch('admin/users/${u.id}',{account_status:'${u.account_status === 'active' ? 'suspended' : 'active'}'}).then(()=>HVAdmin.renderUsers())">${u.account_status === 'active' ? 'Suspend' : 'Activate'}</button>
                    <button class="btn btn-ghost btn-sm" onclick="HVApi.post('admin/users/${u.id}/reset-trials').then(r=>{HVApi.toast(r.message,'success'); HVAdmin.renderUsers();})">Reset Trials</button>
                  ` : 'Protected'}
                </td>
              </tr>
            `).join('')}
          </tbody>
        </table>
      </div>
    `;
  },

  async renderMonetization() {
    const res = await HVApi.get('admin/monetization');
    document.getElementById('adm-main').innerHTML = `
      <h1 style="margin:0 0 16px; font-size:24px;">Subscription Plans & Feature Pricing</h1>
      <div class="hv-card" style="margin-bottom:20px;">
        <div class="hv-flex-between" style="margin-bottom:10px;">
          <h3 style="margin:0;">Subscription Plans (Monthly &amp; Yearly)</h3>
          <button class="btn btn-secondary btn-sm" onclick="HVAdmin.go('access-control')">Temporary Free Mode &amp; Rules →</button>
        </div>
        <div class="hv-table-wrap">
          <table class="hv-table">
            <thead><tr><th>Plan</th><th>Price (INR)</th><th>Cycle Days (30=Mo / 365=Yr)</th><th>Monthly Limit</th><th>Daily Limit</th><th>Active</th><th>Save</th></tr></thead>
            <tbody>
              ${res.data.plans.map(p => `
                <tr>
                  <td><strong>${HVApi.escapeHtml(p.name)}</strong></td>
                  <td><input type="number" class="hv-input" id="pl-px-${p.id}" value="${p.price_inr}" style="width:100px;" /></td>
                  <td><input type="number" class="hv-input" id="pl-cy-${p.id}" value="${p.billing_cycle_days || 30}" style="width:90px;" /></td>
                  <td><input type="number" class="hv-input" id="pl-ml-${p.id}" value="${p.monthly_analysis_limit}" style="width:90px;" /></td>
                  <td><input type="number" class="hv-input" id="pl-dl-${p.id}" value="${p.daily_analysis_limit}" style="width:80px;" /></td>
                  <td><input type="checkbox" id="pl-ac-${p.id}" ${Number(p.is_active) ? 'checked' : ''} /></td>
                  <td><button class="btn btn-primary btn-sm" onclick="HVAdmin.savePlan(${p.id})">Save</button></td>
                </tr>
              `).join('')}
            </tbody>
          </table>
        </div>
      </div>

      <div class="hv-card">
        <h3>Feature Pricing &amp; First-Use Free Eligibility</h3>
        <div class="hv-table-wrap">
          <table class="hv-table">
            <thead><tr><th>Feature</th><th>1st Use Free</th><th>Single Price (INR)</th><th>Promo (INR)</th><th>Enabled</th><th>Save</th></tr></thead>
            <tbody>
              ${res.data.features.map(f => `
                <tr>
                  <td><strong>${HVApi.escapeHtml(f.name)}</strong></td>
                  <td><input type="checkbox" id="ft-ff-${f.id}" ${Number(f.first_use_free) ? 'checked' : ''} /></td>
                  <td><input type="number" class="hv-input" id="ft-sp-${f.id}" value="${f.single_use_price_inr}" style="width:90px;" /></td>
                  <td><input type="number" class="hv-input" id="ft-pp-${f.id}" value="${f.promo_price_inr ?? ''}" placeholder="None" style="width:90px;" /></td>
                  <td><input type="checkbox" id="ft-en-${f.id}" ${Number(f.is_enabled) ? 'checked' : ''} /></td>
                  <td><button class="btn btn-secondary btn-sm" onclick="HVAdmin.saveFeature(${f.id})">Save</button></td>
                </tr>
              `).join('')}
            </tbody>
          </table>
        </div>
      </div>
    `;
  },

  async savePlan(id) {
    await HVApi.patch('admin/plans', {
      id,
      price_inr: document.getElementById(`pl-px-${id}`).value,
      billing_cycle_days: document.getElementById(`pl-cy-${id}`).value,
      monthly_analysis_limit: document.getElementById(`pl-ml-${id}`).value,
      daily_analysis_limit: document.getElementById(`pl-dl-${id}`).value,
      is_active: document.getElementById(`pl-ac-${id}`).checked,
    });
    HVApi.toast('Plan updated (change logged).', 'success');
  },

  async saveFeature(id) {
    await HVApi.patch('admin/features', {
      id,
      first_use_free: document.getElementById(`ft-ff-${id}`).checked,
      single_use_price_inr: document.getElementById(`ft-sp-${id}`).value,
      promo_price_inr: document.getElementById(`ft-pp-${id}`).value,
      is_enabled: document.getElementById(`ft-en-${id}`).checked,
    });
    HVApi.toast('Feature pricing updated.', 'success');
  },

  async renderPayments() {
    const res = await HVApi.get('admin/payments');
    document.getElementById('adm-main').innerHTML = `
      <h1 style="margin:0 0 16px; font-size:24px;">Payment Records</h1>
      <div class="hv-table-wrap"><table class="hv-table">
        <thead><tr><th>Date</th><th>Customer</th><th>Type / Target</th><th>Amount</th><th>Order ID</th><th>Webhook</th><th>Status</th></tr></thead>
        <tbody>${(res.data || []).map(p => `<tr><td>${p.created_at}</td><td>${HVApi.escapeHtml(p.full_name)}</td><td>${p.payment_type}: ${p.target_slug}</td><td class="tabular-nums">₹${p.amount_inr}</td><td class="tabular-nums">${p.gateway_order_id}</td><td>${p.webhook_verified ? 'Yes' : 'No'}</td><td><span class="hv-badge">${p.status}</span></td></tr>`).join('') || '<tr><td colspan="7">No payments yet.</td></tr>'}</tbody>
      </table></div>`;
  },

  async renderApiUsage() {
    const res = await HVApi.get('admin/api-usage');
    document.getElementById('adm-main').innerHTML = `
      <h1 style="margin:0 0 16px; font-size:24px;">Gemini AI API Usage & Costs</h1>
      <div class="hv-grid-3" style="margin-bottom:18px;">
        ${(res.data.summary || []).map(s => `
          <div class="hv-card hv-card-compact"><div class="hv-micro-label">${s.feature_key} (${s.model})</div><div class="hv-metric-value">$${Number(s.total_cost_usd).toFixed(4)}</div><div style="font-size:12px; color:var(--text-muted);">${s.calls} calls • ${s.total_tokens} tokens</div></div>
        `).join('') || '<div class="hv-card">No API usage recorded yet.</div>'}
      </div>
      <div class="hv-table-wrap"><table class="hv-table">
        <thead><tr><th>Time</th><th>User</th><th>Feature</th><th>Model</th><th>Tokens</th><th>Cost USD</th><th>Test?</th></tr></thead>
        <tbody>${(res.data.logs || []).map(l => `<tr><td>${l.created_at}</td><td>${HVApi.escapeHtml(l.full_name || 'System')}</td><td>${l.feature_key}</td><td>${l.model}</td><td class="tabular-nums">${Number(l.prompt_tokens) + Number(l.completion_tokens)}</td><td class="tabular-nums">$${l.cost_usd}</td><td>${l.is_test_record ? 'Test' : 'Live'}</td></tr>`).join('')}</tbody>
      </table></div>`;
  },

  async renderAnalyses() {
    const res = await HVApi.get('admin/analyses');
    document.getElementById('adm-main').innerHTML = `
      <h1 style="margin:0 0 16px; font-size:24px;">Global Analysis History</h1>
      <div class="hv-table-wrap"><table class="hv-table">
        <thead><tr><th>Date</th><th>Customer</th><th>Instrument / TF</th><th>Bias</th><th>Billing</th><th>Test?</th></tr></thead>
        <tbody>${(res.data || []).map(a => `<tr><td>${a.created_at}</td><td>${HVApi.escapeHtml(a.full_name)}</td><td>${HVApi.escapeHtml(a.instrument)} (${a.timeframe})</td><td>${HVApi.escapeHtml(a.market_bias || a.status)}</td><td>${a.billing_mode}</td><td>${a.is_test_record ? 'Yes' : 'No'}</td></tr>`).join('')}</tbody>
      </table></div>`;
  },

  async renderSettings() {
    const res = await HVApi.get('admin/settings');
    document.getElementById('adm-main').innerHTML = `
      <h1 style="margin:0 0 16px; font-size:24px;">Website & Compliance Settings</h1>
      <form id="ws-form" class="hv-card" style="display:flex; flex-direction:column; gap:12px;">
        ${(res.data || []).map(s => `
          <div class="hv-field"><label class="hv-micro-label">${HVApi.escapeHtml(s.setting_key)} (${s.setting_group})</label><input class="hv-input ws-val" data-key="${HVApi.escapeHtml(s.setting_key)}" value="${HVApi.escapeHtml(s.setting_value || '')}" /></div>
        `).join('')}
        <button type="submit" class="btn btn-primary">Save Website Settings</button>
      </form>`;
    document.getElementById('ws-form').addEventListener('submit', async (e) => {
      e.preventDefault();
      const payload = {};
      document.querySelectorAll('.ws-val').forEach(el => { payload[el.dataset.key] = el.value; });
      await HVApi.put('admin/settings', payload);
      HVApi.toast('Settings updated.', 'success');
    });
  },

  async renderAudit() {
    const res = await HVApi.get('admin/audit-logs');
    document.getElementById('adm-main').innerHTML = `
      <h1 style="margin:0 0 16px; font-size:24px;">Security & Audit Logs</h1>
      <div class="hv-table-wrap"><table class="hv-table">
        <thead><tr><th>Time</th><th>Actor</th><th>Role</th><th>Action</th><th>Target</th><th>IP</th></tr></thead>
        <tbody>${(res.data || []).map(l => `<tr><td>${l.created_at}</td><td>${HVApi.escapeHtml(l.full_name || 'System')}</td><td><span class="hv-badge">${l.actor_role}</span></td><td>${HVApi.escapeHtml(l.action)}</td><td>${HVApi.escapeHtml((l.target_type || '') + ' ' + (l.target_id || ''))}</td><td class="tabular-nums">${l.ip_address}</td></tr>`).join('')}</tbody>
      </table></div>`;
  },

  // --- ACCESS CONTROL & MONETIZATION CENTER (Sections A-I) ---
  async renderAccessControl(tab) {
    if (tab) this.state.acTab = tab;
    const activeTab = this.state.acTab || 'global';
    const main = document.getElementById('adm-main');
    main.innerHTML = '<div class="hv-card"><div class="hv-micro-label">Loading Access Control Center...</div></div>';

    const res = await HVApi.get('admin/access/overview');
    const ov = res.data;
    this.state.acOverview = ov;
    const pol = ov.policy || {};

    main.innerHTML = `
      <div class="hv-flex-between" style="margin-bottom:14px; flex-wrap:wrap; gap:10px;">
        <div>
          <h1 style="margin:0; font-size:24px;">Access Control &amp; Temporary Free Mode</h1>
          <div style="color:var(--text-muted); font-size:13px;">Reversible policy engine preserving all subscriptions, plans, credits, and payment history.</div>
        </div>
        <div style="display:flex; gap:8px; flex-wrap:wrap;">
          <button class="btn btn-secondary btn-sm" onclick="HVAdmin.go('monetization')">Plans &amp; Pricing</button>
          <button class="btn btn-danger btn-sm" onclick="HVAdmin.restorePaidMode()">Restore Paid Mode</button>
        </div>
      </div>

      <div class="hv-banner ${pol.is_free_window_active ? 'hv-banner-free' : pol.global_mode === 'maintenance' ? 'hv-banner-error' : ''}" style="margin-bottom:16px; flex-wrap:wrap; gap:8px;">
        <div>
          <span class="hv-badge ${pol.is_free_window_active ? 'hv-badge-bullish' : 'hv-badge-info'}">${HVApi.escapeHtml(pol.global_mode || 'paid_for_everyone')}</span>
          <span style="font-size:13px; margin-left:8px;">TEMPORARY_FREE_MODE: <strong>${pol.temporary_free_mode ? 'ON' : 'OFF'}</strong> (${HVApi.escapeHtml(pol.temp_free_scope || 'everyone')})${pol.expires_at ? ' • Expires: ' + HVApi.escapeHtml(pol.expires_at) : ''}</span>
        </div>
        ${!pol.table_ready ? '<span class="hv-badge hv-badge-warning">Run Migration 003 SQL on DB</span>' : ''}
      </div>

      <div class="hv-tabs" style="margin-bottom:18px; flex-wrap:wrap;">
        <button class="hv-tab ${activeTab === 'global' ? 'active' : ''}" onclick="HVAdmin.renderAccessControl('global')">Global &amp; Scheduler</button>
        <button class="hv-tab ${activeTab === 'users' ? 'active' : ''}" onclick="HVAdmin.renderAccessControl('users')">User Access &amp; Preview</button>
        <button class="hv-tab ${activeTab === 'features' ? 'active' : ''}" onclick="HVAdmin.renderAccessControl('features')">Feature Rules</button>
        <button class="hv-tab ${activeTab === 'groups' ? 'active' : ''}" onclick="HVAdmin.renderAccessControl('groups')">Roles &amp; Groups</button>
        <button class="hv-tab ${activeTab === 'logs' ? 'active' : ''}" onclick="HVAdmin.renderAccessControl('logs')">Access Change Logs</button>
      </div>

      <div id="ac-tab-body"></div>
    `;

    if (activeTab === 'global') this.renderAcGlobalTab(ov);
    else if (activeTab === 'users') this.renderAcUsersTab(ov);
    else if (activeTab === 'features') this.renderAcFeaturesTab(ov);
    else if (activeTab === 'groups') this.renderAcGroupsTab(ov);
    else this.renderAcLogsTab(ov);
  },

  async restorePaidMode() {
    if (!window.confirm('Restore normal Paid Mode (turn OFF Temporary Free Mode and Maintenance Mode)? Existing paid plans and credits remain untouched.')) return;
    const res = await HVApi.post('admin/access/restore-paid', {});
    HVApi.toast(res.message, 'success');
    this.renderAccessControl();
  },

  renderAcGlobalTab(ov) {
    const p = ov.policy || {};
    const cfg = p.scope_config || {};
    const body = document.getElementById('ac-tab-body');
    body.innerHTML = `
      <form id="ac-global-form" class="hv-card" style="display:flex; flex-direction:column; gap:16px;">
        <div class="hv-grid-3">
          <div class="hv-field">
            <label class="hv-micro-label">Global Access Mode</label>
            <select id="ac-gmode" class="hv-select">
              <option value="paid_for_everyone" ${p.global_mode === 'paid_for_everyone' ? 'selected' : ''}>Paid for Everyone (Default)</option>
              <option value="free_for_everyone" ${p.global_mode === 'free_for_everyone' ? 'selected' : ''}>Free for Everyone</option>
              <option value="mixed" ${p.global_mode === 'mixed' ? 'selected' : ''}>Mixed Mode (Scoped Free + Paid)</option>
              <option value="custom" ${p.global_mode === 'custom' ? 'selected' : ''}>Custom Access Mode (Rules Engine)</option>
              <option value="maintenance" ${p.global_mode === 'maintenance' ? 'selected' : ''}>Maintenance / Disabled Mode</option>
            </select>
          </div>
          <div class="hv-field">
            <label class="hv-micro-label">TEMPORARY_FREE_MODE</label>
            <select id="ac-tfree" class="hv-select">
              <option value="0" ${!p.temporary_free_mode ? 'selected' : ''}>OFF (Normal Billing &amp; Trials)</option>
              <option value="1" ${p.temporary_free_mode ? 'selected' : ''}>ON (Bypass Payment Gates per Scope)</option>
            </select>
          </div>
          <div class="hv-field">
            <label class="hv-micro-label">Temporary Free Scope</label>
            <select id="ac-scope" class="hv-select">
              ${['everyone', 'selected_users', 'new_users', 'existing_users', 'active_subscribers', 'expired_subscribers', 'selected_roles', 'selected_groups'].map(s =>
                `<option value="${s}" ${p.temp_free_scope === s ? 'selected' : ''}>${s.replace(/_/g, ' ').toUpperCase()}</option>`
              ).join('')}
            </select>
          </div>
        </div>

        <div class="hv-grid-4">
          <div class="hv-field">
            <label class="hv-micro-label">Duration / Scheduler Preset</label>
            <select id="ac-preset" class="hv-select">
              <option value="immediate">Immediate / Until Revoked</option>
              <option value="1d">1-Day Access Window</option>
              <option value="7d">7-Day Access Window</option>
              <option value="30d">30-Day Access Window</option>
              <option value="lifetime">No Automatic Expiry</option>
              <option value="custom">Custom Start &amp; Expiry</option>
            </select>
          </div>
          <div class="hv-field">
            <label class="hv-micro-label">Schedule Starts (Optional)</label>
            <input id="ac-start" class="hv-input" placeholder="YYYY-MM-DD HH:MM:SS" value="${HVApi.escapeHtml(p.starts_at || '')}" />
          </div>
          <div class="hv-field">
            <label class="hv-micro-label">Schedule Expires (Optional)</label>
            <input id="ac-exp" class="hv-input" placeholder="YYYY-MM-DD HH:MM:SS" value="${HVApi.escapeHtml(p.expires_at || '')}" />
          </div>
          <div class="hv-field">
            <label class="hv-micro-label">Free AI Daily Safety Cap (0 = Plan/Rate)</label>
            <input id="ac-aicap" type="number" class="hv-input" value="${Number(cfg.daily_free_ai_cap || 0)}" />
          </div>
        </div>

        <div class="hv-grid-3">
          <div class="hv-field">
            <label class="hv-micro-label">New User Window (Days)</label>
            <input id="ac-newdays" type="number" class="hv-input" value="${Number(cfg.new_user_window_days || 7)}" />
          </div>
          <div class="hv-field">
            <label class="hv-micro-label">Scoped User IDs (comma-separated)</label>
            <input id="ac-uids" class="hv-input" placeholder="e.g. 12,15,24" value="${HVApi.escapeHtml((cfg.selected_user_ids || []).join(','))}" />
          </div>
          <div class="hv-field">
            <label class="hv-micro-label">Scoped Group IDs (comma-separated)</label>
            <input id="ac-gids" class="hv-input" placeholder="e.g. 1,2" value="${HVApi.escapeHtml((cfg.selected_group_ids || []).join(','))}" />
          </div>
        </div>

        <div class="hv-grid-2">
          <div class="hv-field">
            <label class="hv-micro-label">Maintenance Mode Message</label>
            <input id="ac-maint" class="hv-input" value="${HVApi.escapeHtml(p.maintenance_message || '')}" />
          </div>
          <div class="hv-field">
            <label class="hv-micro-label">Change Note (Audit Log)</label>
            <input id="ac-note" class="hv-input" placeholder="Reason for policy switch..." />
          </div>
        </div>

        <label style="font-size:13px;"><input type="checkbox" id="ac-autorestore" ${Number(p.auto_restore_paid ?? 1) ? 'checked' : ''} /> Automatically expire Free Mode and restore Paid Rules when expiry time passes</label>

        <div style="display:flex; gap:10px; flex-wrap:wrap;">
          <button type="submit" class="btn btn-primary">Save &amp; Apply Global Policy</button>
          <button type="button" class="btn btn-secondary" onclick="HVAdmin.restorePaidMode()">Restore Paid Mode Immediately</button>
        </div>
      </form>
    `;

    document.getElementById('ac-global-form').addEventListener('submit', async (e) => {
      e.preventDefault();
      const mode = document.getElementById('ac-gmode').value;
      const tfree = document.getElementById('ac-tfree').value === '1';
      if (!window.confirm(`Confirm global access change to "${mode}" (TEMPORARY_FREE_MODE=${tfree ? 'ON' : 'OFF'})?`)) return;

      const parseIds = (str) => str.split(',').map(x => parseInt(x.trim(), 10)).filter(n => !Number.isNaN(n) && n > 0);
      try {
        const res = await HVApi.put('admin/access/global-policy', {
          global_mode: mode,
          temporary_free_mode: tfree,
          temp_free_scope: document.getElementById('ac-scope').value,
          duration_preset: document.getElementById('ac-preset').value,
          starts_at: document.getElementById('ac-start').value,
          expires_at: document.getElementById('ac-exp').value,
          auto_restore_paid: document.getElementById('ac-autorestore').checked,
          maintenance_message: document.getElementById('ac-maint').value,
          change_note: document.getElementById('ac-note').value,
          scope_config: {
            new_user_window_days: parseInt(document.getElementById('ac-newdays').value || '7', 10),
            daily_free_ai_cap: parseInt(document.getElementById('ac-aicap').value || '0', 10),
            selected_user_ids: parseIds(document.getElementById('ac-uids').value),
            selected_group_ids: parseIds(document.getElementById('ac-gids').value),
            selected_roles: ['customer'],
          },
        });
        HVApi.toast(res.message, 'success');
        this.renderAccessControl('global');
      } catch (err) {
        HVApi.toast(err.message, 'error');
      }
    });
  },

  async renderAcUsersTab(ov) {
    const body = document.getElementById('ac-tab-body');
    const features = ov.features || [];
    const plans = ov.plans || [];
    const userRules = (ov.rules || []).filter(r => r.target_type === 'user');

    body.innerHTML = `
      <div class="hv-grid-asymmetric" style="gap:18px; align-items:start;">
        <div class="hv-card">
          <div class="hv-micro-label" style="margin-bottom:8px;">Search Users (Name, Email, Phone, or User ID)</div>
          <div style="display:flex; gap:8px; margin-bottom:12px;">
            <input id="ac-user-q" class="hv-input" placeholder="Search user ID, email, phone, or name..." />
            <button type="button" id="ac-user-search-btn" class="btn btn-primary btn-sm">Search</button>
          </div>
          <div id="ac-user-results" class="hv-table-wrap"></div>
        </div>

        <div class="hv-card">
          <div class="hv-micro-label" style="margin-bottom:8px;">Assign User Access Rule or Override</div>
          <form id="ac-user-rule-form" style="display:flex; flex-direction:column; gap:10px;">
            <div class="hv-grid-2">
              <div class="hv-field"><label class="hv-micro-label">User ID</label><input id="ur-uid" type="number" class="hv-input" value="${HVApi.escapeHtml(this.state.acSelectedUserId || '')}" required /></div>
              <div class="hv-field">
                <label class="hv-micro-label">Feature Scope</label>
                <select id="ur-fkey" class="hv-select">
                  <option value="*">All Features (*)</option>
                  ${features.map(f => `<option value="${HVApi.escapeHtml(f.feature_key)}">${HVApi.escapeHtml(f.name)}</option>`).join('')}
                </select>
              </div>
            </div>
            <div class="hv-grid-2">
              <div class="hv-field">
                <label class="hv-micro-label">Access Assignment</label>
                <select id="ur-mode" class="hv-select">
                  <option value="temp_free">Temporary Free Access</option>
                  <option value="free">Free Access</option>
                  <option value="lifetime_free">Lifetime Free Access</option>
                  <option value="trial">Trial Access</option>
                  <option value="paid">Paid Access (Force Paid)</option>
                  <option value="custom">Custom Price / Discount</option>
                  <option value="disabled">Disabled Access</option>
                </select>
              </div>
              <div class="hv-field">
                <label class="hv-micro-label">Duration</label>
                <select id="ur-dur" class="hv-select">
                  <option value="1d">1 Day</option>
                  <option value="7d">7 Days</option>
                  <option value="30d">30 Days</option>
                  <option value="lifetime">Lifetime</option>
                  <option value="custom">Custom Window</option>
                </select>
              </div>
            </div>
            <div class="hv-grid-2">
              <div class="hv-field"><label class="hv-micro-label">Custom Price INR (Optional)</label><input id="ur-price" type="number" step="0.01" class="hv-input" placeholder="Optional" /></div>
              <div class="hv-field"><label class="hv-micro-label">Discount % (Optional)</label><input id="ur-disc" type="number" step="0.1" class="hv-input" placeholder="e.g. 25" /></div>
            </div>
            <div class="hv-grid-2">
              <div class="hv-field"><label class="hv-micro-label">Start (Optional)</label><input id="ur-start" class="hv-input" placeholder="YYYY-MM-DD HH:MM:SS" /></div>
              <div class="hv-field"><label class="hv-micro-label">Expiry (If Custom)</label><input id="ur-exp" class="hv-input" placeholder="YYYY-MM-DD HH:MM:SS" /></div>
            </div>
            <div class="hv-field"><label class="hv-micro-label">Reason / Note</label><input id="ur-reason" class="hv-input" placeholder="e.g. Partner complimentary pass" /></div>
            <button type="submit" class="btn btn-primary btn-sm">Apply User Access Rule</button>
          </form>

          <hr style="border:0; border-top:1px solid var(--border-subtle); margin:16px 0;" />
          <div class="hv-micro-label" style="margin-bottom:8px;">Grant Complimentary Subscription (Preserves Payments)</div>
          <div style="display:flex; gap:8px; flex-wrap:wrap;">
            <select id="cg-plan" class="hv-select" style="flex:1;">${plans.filter(p => Number(p.price_inr) > 0).map(p => `<option value="${HVApi.escapeHtml(p.slug)}">${HVApi.escapeHtml(p.name)}</option>`).join('')}</select>
            <input id="cg-days" type="number" class="hv-input" value="30" style="width:80px;" title="Days" />
            <button type="button" class="btn btn-secondary btn-sm" onclick="HVAdmin.grantComplimentarySub()">Grant Plan</button>
          </div>
        </div>
      </div>

      <div id="ac-user-preview-box" style="margin-top:18px;"></div>

      <div class="hv-card" style="margin-top:18px;">
        <h3 style="margin:0 0 12px;">Active User-Specific Rules</h3>
        ${this.renderRulesTable(userRules, 'users')}
      </div>
    `;

    const loadUsers = async () => {
      const q = document.getElementById('ac-user-q').value;
      const resU = await HVApi.get('admin/access/users?q=' + encodeURIComponent(q));
      document.getElementById('ac-user-results').innerHTML = `
        <table class="hv-table">
          <thead><tr><th>ID</th><th>User</th><th>Role / Status</th><th>Plan / Credits</th><th>Actions</th></tr></thead>
          <tbody>
            ${(resU.data || []).map(u => `
              <tr>
                <td class="tabular-nums">#${u.id}</td>
                <td><strong>${HVApi.escapeHtml(u.full_name)}</strong><div style="font-size:11px; color:var(--text-muted);">${HVApi.escapeHtml(u.email || u.phone_e164 || '—')}</div></td>
                <td><span class="hv-badge">${HVApi.escapeHtml(u.role_slug)}</span> <span class="hv-badge ${u.account_status === 'active' ? 'hv-badge-bullish' : 'hv-badge-bearish'}">${HVApi.escapeHtml(u.account_status)}</span></td>
                <td style="font-size:12px;">${HVApi.escapeHtml(u.active_plan_name || 'None')} • ${u.feature_credits} cr</td>
                <td style="display:flex; gap:6px; flex-wrap:wrap;">
                  <button class="btn btn-secondary btn-sm" onclick="HVAdmin.previewUser(${u.id})">Preview Access</button>
                  <button class="btn btn-ghost btn-sm" onclick="document.getElementById('ur-uid').value='${u.id}'; HVAdmin.state.acSelectedUserId=${u.id};">Select</button>
                </td>
              </tr>
            `).join('') || '<tr><td colspan="5" style="color:var(--text-muted);">No matching users.</td></tr>'}
          </tbody>
        </table>`;
    };
    document.getElementById('ac-user-search-btn').addEventListener('click', loadUsers);
    loadUsers();

    document.getElementById('ac-user-rule-form').addEventListener('submit', async (e) => {
      e.preventDefault();
      try {
        const res = await HVApi.post('admin/access/rules', {
          target_type: 'user',
          target_id: document.getElementById('ur-uid').value,
          feature_key: document.getElementById('ur-fkey').value,
          access_mode: document.getElementById('ur-mode').value,
          duration_preset: document.getElementById('ur-dur').value,
          custom_price_inr: document.getElementById('ur-price').value,
          discount_percent: document.getElementById('ur-disc').value,
          starts_at: document.getElementById('ur-start').value,
          expires_at: document.getElementById('ur-exp').value,
          reason: document.getElementById('ur-reason').value,
        });
        HVApi.toast(res.message, 'success');
        this.renderAccessControl('users');
      } catch (err) {
        HVApi.toast(err.message, 'error');
      }
    });

    if (this.state.acSelectedUserId) {
      this.previewUser(this.state.acSelectedUserId);
    }
  },

  async previewUser(uid) {
    this.state.acSelectedUserId = uid;
    const uidInput = document.getElementById('ur-uid');
    if (uidInput) uidInput.value = uid;
    const box = document.getElementById('ac-user-preview-box');
    box.innerHTML = '<div class="hv-card"><div class="hv-micro-label">Calculating effective feature permissions...</div></div>';
    try {
      const res = await HVApi.get(`admin/access/users/${uid}/preview`);
      const d = res.data;
      const u = d.user;
      box.innerHTML = `
        <div class="hv-card" style="border-color:var(--border-strong);">
          <div class="hv-flex-between" style="margin-bottom:12px; flex-wrap:wrap; gap:8px;">
            <div>
              <h3 style="margin:0;">Effective Access Preview: ${HVApi.escapeHtml(u.full_name)} (#${u.id})</h3>
              <div style="font-size:12px; color:var(--text-muted);">Status: ${HVApi.escapeHtml(u.account_status)} • Groups: ${(d.groups || []).map(g => HVApi.escapeHtml(g.name)).join(', ') || 'None'} • Sub: ${HVApi.escapeHtml(d.latest_subscription ? `${d.latest_subscription.plan_name} (${d.latest_subscription.status}, exp ${d.latest_subscription.expires_at})` : 'None')}</div>
            </div>
          </div>
          <div class="hv-table-wrap">
            <table class="hv-table">
              <thead><tr><th>Feature</th><th>Access</th><th>Decision Reason</th><th>Source / Expiry</th><th>Effective Price</th></tr></thead>
              <tbody>
                ${(d.features || []).map(f => `
                  <tr>
                    <td><strong>${HVApi.escapeHtml(f.feature_name)}</strong><div style="font-size:11px; color:var(--text-muted);">${HVApi.escapeHtml(f.feature_key)}</div></td>
                    <td><span class="hv-badge ${f.allowed ? 'hv-badge-bullish' : 'hv-badge-bearish'}">${HVApi.escapeHtml(f.status)}</span></td>
                    <td style="font-size:12.5px;">${HVApi.escapeHtml(f.reason)}</td>
                    <td style="font-size:12px;">${HVApi.escapeHtml(f.rule_source)}${f.expires_at ? '<br/>Exp: ' + HVApi.escapeHtml(f.expires_at) : ''}</td>
                    <td class="tabular-nums">₹${f.effective_price_inr}</td>
                  </tr>
                `).join('')}
              </tbody>
            </table>
          </div>
        </div>`;
    } catch (err) {
      box.innerHTML = `<div class="hv-banner hv-banner-error">${HVApi.escapeHtml(err.message)}</div>`;
    }
  },

  async grantComplimentarySub() {
    const uid = document.getElementById('ur-uid').value;
    if (!uid) { HVApi.toast('Select or enter a User ID first.', 'error'); return; }
    try {
      const res = await HVApi.post('admin/access/grant-complimentary', {
        user_id: uid,
        grant_type: 'subscription',
        target_slug: document.getElementById('cg-plan').value,
        days: document.getElementById('cg-days').value,
      });
      HVApi.toast(res.message, 'success');
      this.previewUser(uid);
    } catch (err) {
      HVApi.toast(err.message, 'error');
    }
  },

  renderAcFeaturesTab(ov) {
    const features = ov.features || [];
    const featRules = (ov.rules || []).filter(r => r.target_type === 'feature');
    document.getElementById('ac-tab-body').innerHTML = `
      <div class="hv-card" style="margin-bottom:18px;">
        <h3 style="margin:0 0 12px;">Set Independent Feature Access Rule</h3>
        <form id="ac-feat-rule-form" class="hv-grid-4" style="gap:10px; align-items:end;">
          <div class="hv-field"><label class="hv-micro-label">Feature</label><select id="fr-key" class="hv-select">${features.map(f => `<option value="${HVApi.escapeHtml(f.feature_key)}">${HVApi.escapeHtml(f.name)}</option>`).join('')}</select></div>
          <div class="hv-field">
            <label class="hv-micro-label">Feature Mode</label>
            <select id="fr-mode" class="hv-select">
              <option value="free_for_everyone">Free for Everyone</option>
              <option value="paid_for_everyone">Paid for Everyone</option>
              <option value="free_selected_users">Free for Selected Users</option>
              <option value="paid_selected_users">Paid for Selected Users</option>
              <option value="trial">Trial Access</option>
              <option value="disabled">Disabled</option>
              <option value="custom">Custom Rule / Price</option>
            </select>
          </div>
          <div class="hv-field"><label class="hv-micro-label">Duration</label><select id="fr-dur" class="hv-select"><option value="lifetime">Until Revoked</option><option value="1d">1 Day</option><option value="7d">7 Days</option><option value="30d">30 Days</option></select></div>
          <button type="submit" class="btn btn-primary">Apply Feature Rule</button>
          <div class="hv-field"><label class="hv-micro-label">Custom Price INR</label><input id="fr-price" type="number" step="0.01" class="hv-input" placeholder="Optional" /></div>
          <div class="hv-field"><label class="hv-micro-label">Discount %</label><input id="fr-disc" type="number" step="0.1" class="hv-input" placeholder="Optional" /></div>
          <div class="hv-field" style="grid-column:span 2;"><label class="hv-micro-label">Reason</label><input id="fr-reason" class="hv-input" placeholder="Optional explanation..." /></div>
        </form>
      </div>
      <div class="hv-card">
        <h3 style="margin:0 0 12px;">Active Feature-Level Rules</h3>
        ${this.renderRulesTable(featRules, 'features')}
      </div>
    `;
    document.getElementById('ac-feat-rule-form').addEventListener('submit', async (e) => {
      e.preventDefault();
      const fkey = document.getElementById('fr-key').value;
      const res = await HVApi.post('admin/access/rules', {
        target_type: 'feature',
        target_id: fkey,
        feature_key: fkey,
        access_mode: document.getElementById('fr-mode').value,
        duration_preset: document.getElementById('fr-dur').value,
        custom_price_inr: document.getElementById('fr-price').value,
        discount_percent: document.getElementById('fr-disc').value,
        reason: document.getElementById('fr-reason').value,
      });
      HVApi.toast(res.message, 'success');
      this.renderAccessControl('features');
    });
  },

  renderAcGroupsTab(ov) {
    const groups = ov.groups || [];
    const roles = ov.roles || [];
    const features = ov.features || [];
    const grRules = (ov.rules || []).filter(r => r.target_type === 'group' || r.target_type === 'role');

    document.getElementById('ac-tab-body').innerHTML = `
      <div class="hv-grid-2" style="gap:18px; margin-bottom:18px;">
        <div class="hv-card">
          <h3 style="margin:0 0 10px;">Create User Group</h3>
          <form id="ac-grp-form" style="display:flex; flex-direction:column; gap:10px;">
            <input id="grp-name" class="hv-input" placeholder="Group Name (e.g. Early Beta Traders)" required />
            <input id="grp-desc" class="hv-input" placeholder="Description..." />
            <button type="submit" class="btn btn-primary btn-sm">Create Group</button>
          </form>
          <hr style="border:0; border-top:1px solid var(--border-subtle); margin:14px 0;" />
          <div class="hv-micro-label" style="margin-bottom:8px;">Existing Groups &amp; Member Assignment</div>
          ${groups.map(g => `
            <div class="hv-flex-between" style="padding:8px 0; border-bottom:1px solid var(--border-subtle); gap:8px; flex-wrap:wrap;">
              <div><strong>${HVApi.escapeHtml(g.name)}</strong> <span class="hv-badge">#${g.id} • ${g.member_count} members</span></div>
              <div style="display:flex; gap:4px;">
                <input type="number" id="gm-uid-${g.id}" class="hv-input" placeholder="User ID" style="width:90px;" />
                <button class="btn btn-secondary btn-sm" onclick="HVAdmin.groupMember(${g.id},'add')">Add</button>
                <button class="btn btn-danger btn-sm" onclick="HVAdmin.groupMember(${g.id},'remove')">Remove</button>
              </div>
            </div>
          `).join('') || '<div style="color:var(--text-muted); font-size:13px;">No groups created yet.</div>'}
        </div>

        <div class="hv-card">
          <h3 style="margin:0 0 10px;">Assign Group or Role Rule</h3>
          <form id="ac-gr-rule-form" style="display:flex; flex-direction:column; gap:10px;">
            <div class="hv-grid-2">
              <div class="hv-field"><label class="hv-micro-label">Target Type</label><select id="gr-type" class="hv-select"><option value="group">User Group</option><option value="role">Role</option></select></div>
              <div class="hv-field"><label class="hv-micro-label">Group ID or Role Slug</label><input id="gr-tid" class="hv-input" placeholder="Group ID (e.g. 1) or customer" required /></div>
            </div>
            <div class="hv-grid-2">
              <div class="hv-field"><label class="hv-micro-label">Feature</label><select id="gr-fkey" class="hv-select"><option value="*">All Features (*)</option>${features.map(f => `<option value="${HVApi.escapeHtml(f.feature_key)}">${HVApi.escapeHtml(f.name)}</option>`).join('')}</select></div>
              <div class="hv-field"><label class="hv-micro-label">Mode</label><select id="gr-mode" class="hv-select"><option value="temp_free">Temporary Free</option><option value="free">Free</option><option value="trial">Trial</option><option value="paid">Paid</option><option value="disabled">Disabled</option></select></div>
            </div>
            <div class="hv-grid-2">
              <div class="hv-field"><label class="hv-micro-label">Duration</label><select id="gr-dur" class="hv-select"><option value="7d">7 Days</option><option value="1d">1 Day</option><option value="30d">30 Days</option><option value="lifetime">Lifetime</option></select></div>
              <div class="hv-field"><label class="hv-micro-label">Reason</label><input id="gr-reason" class="hv-input" placeholder="e.g. VIP cohort access" /></div>
            </div>
            <button type="submit" class="btn btn-primary btn-sm">Apply Group/Role Rule</button>
          </form>
          <div style="margin-top:12px; font-size:12px; color:var(--text-muted);">Available Roles: ${roles.map(r => HVApi.escapeHtml(r.slug)).join(', ')}</div>
        </div>
      </div>
      <div class="hv-card">
        <h3 style="margin:0 0 12px;">Active Group &amp; Role Rules</h3>
        ${this.renderRulesTable(grRules, 'groups')}
      </div>
    `;
    document.getElementById('ac-grp-form').addEventListener('submit', async (e) => {
      e.preventDefault();
      await HVApi.post('admin/access/groups', { name: document.getElementById('grp-name').value, description: document.getElementById('grp-desc').value });
      HVApi.toast('Group saved.', 'success');
      this.renderAccessControl('groups');
    });
    document.getElementById('ac-gr-rule-form').addEventListener('submit', async (e) => {
      e.preventDefault();
      await HVApi.post('admin/access/rules', {
        target_type: document.getElementById('gr-type').value,
        target_id: document.getElementById('gr-tid').value,
        feature_key: document.getElementById('gr-fkey').value,
        access_mode: document.getElementById('gr-mode').value,
        duration_preset: document.getElementById('gr-dur').value,
        reason: document.getElementById('gr-reason').value,
      });
      HVApi.toast('Rule saved.', 'success');
      this.renderAccessControl('groups');
    });
  },

  async groupMember(gid, action) {
    const uid = document.getElementById(`gm-uid-${gid}`).value;
    if (!uid) { HVApi.toast('Enter User ID.', 'error'); return; }
    await HVApi.post(`admin/access/groups/${gid}/members`, { user_id: uid, action });
    HVApi.toast('Group membership updated.', 'success');
    this.renderAccessControl('groups');
  },

  renderAcLogsTab(ov) {
    const logs = ov.logs || [];
    document.getElementById('ac-tab-body').innerHTML = `
      <div class="hv-card">
        <h3 style="margin:0 0 12px;">Access &amp; Pricing Change Audit Logs</h3>
        <div class="hv-table-wrap"><table class="hv-table">
          <thead><tr><th>Time</th><th>Admin</th><th>Action</th><th>Scope</th><th>Previous → New</th><th>Note</th></tr></thead>
          <tbody>
            ${logs.map(l => `
              <tr>
                <td>${HVApi.escapeHtml(l.created_at)}</td>
                <td>${HVApi.escapeHtml(l.admin_name || 'System')}</td>
                <td><span class="hv-badge">${HVApi.escapeHtml(l.action)}</span></td>
                <td>${HVApi.escapeHtml(l.scope_type)}:${HVApi.escapeHtml(l.scope_id || '')}</td>
                <td style="font-size:11px; max-width:340px; word-break:break-word;">
                  <div style="color:var(--text-muted);">Prev: ${HVApi.escapeHtml(l.previous_value_json || '—')}</div>
                  <div>New: ${HVApi.escapeHtml(l.new_value_json || '—')}</div>
                </td>
                <td style="font-size:12px;">${HVApi.escapeHtml(l.note || '')}</td>
              </tr>
            `).join('') || '<tr><td colspan="6" style="color:var(--text-muted);">No access change logs recorded yet.</td></tr>'}
          </tbody>
        </table></div>
      </div>
    `;
  },

  renderRulesTable(rules, currentTab) {
    return `
      <div class="hv-table-wrap"><table class="hv-table">
        <thead><tr><th>Target</th><th>Feature</th><th>Mode</th><th>Window</th><th>Reason</th><th>Status</th><th>Action</th></tr></thead>
        <tbody>
          ${(rules || []).map(r => `
            <tr>
              <td><strong>${HVApi.escapeHtml(r.target_type)}</strong>: ${HVApi.escapeHtml(r.target_user_name || r.target_group_name || r.target_id)}</td>
              <td>${HVApi.escapeHtml(r.feature_key)}</td>
              <td><span class="hv-badge">${HVApi.escapeHtml(r.access_mode)}</span>${r.custom_price_inr !== null ? ` (₹${r.custom_price_inr})` : ''}${r.discount_percent !== null ? ` (-${r.discount_percent}%)` : ''}</td>
              <td style="font-size:11.5px;">${r.is_lifetime ? 'Lifetime' : (r.expires_at ? 'Until ' + HVApi.escapeHtml(r.expires_at) : 'Until Revoked')}</td>
              <td style="font-size:12px;">${HVApi.escapeHtml(r.reason || '—')}</td>
              <td><span class="hv-badge ${Number(r.is_active) ? 'hv-badge-bullish' : ''}">${Number(r.is_active) ? 'Active' : 'Inactive'}</span></td>
              <td>${Number(r.is_active) ? `<button class="btn btn-danger btn-sm" onclick="HVApi.post('admin/access/rules/${r.id}/revoke').then(()=>HVAdmin.renderAccessControl('${currentTab}'))">Revoke</button>` : '—'}</td>
            </tr>
          `).join('') || '<tr><td colspan="7" style="color:var(--text-muted);">No active rules in this category.</td></tr>'}
        </tbody>
      </table></div>`;
  },

  async renderSignalsAdmin() {
    const main = document.getElementById('adm-main');
    main.innerHTML = '<div class="hv-card"><div class="hv-micro-label">Loading Signals Command Center...</div></div>';
    const res = await HVApi.get('admin/signals');
    const d = res.data || {};
    const adminSignals = d.admin_signals || [];
    const aiSignals = d.ai_signals || [];
    const liveMsgs = d.live_messages || [];
    const auditLogs = d.audit_logs || [];
    const intErrors = d.integration_errors || [];
    const tg = d.telegram_status || {};
    const wa = d.whatsapp_status || {};
    const webhooks = d.webhook_urls || {};
    const allSources = [...(tg.sources || []), ...(wa.sources || [])];

    const badgeForStatus = (st) => {
      if (st === 'ACTIVE_VERIFIED') return 'hv-badge-bullish';
      if (st === 'AWAITING_TEST_MESSAGE') return 'hv-badge-warning';
      return 'hv-badge-bearish';
    };

    main.innerHTML = `
      <div class="hv-flex-between" style="margin-bottom:16px; flex-wrap:wrap; gap:10px;">
        <div>
          <h1 style="margin:0 0 4px; font-size:24px;">Trading Signals Command Center</h1>
          <div style="font-size:12.5px; color:var(--text-muted);">Manage all 3 signal modules independently: Live Message Feed (Telegram + WhatsApp), Admin Signal Composer, and AI Market Signals.</div>
        </div>
        <div style="display:flex; gap:8px; flex-wrap:wrap;">
          <span class="hv-badge ${badgeForStatus(tg.status)}">Telegram: ${HVApi.escapeHtml(tg.status || 'NOT_CONFIGURED')} (${tg.messages_received || 0})</span>
          <span class="hv-badge ${badgeForStatus(wa.status)}">WhatsApp: ${HVApi.escapeHtml(wa.status || 'NOT_CONFIGURED')} (${wa.messages_received || 0})</span>
          <span class="hv-badge hv-badge-info">AI Feed: ${HVApi.escapeHtml(String(d.market_data_mode || 'auto').toUpperCase())}</span>
        </div>
      </div>

      <!-- 1. Admin Signal Composer (Mandatory Feature) -->
      <div class="hv-card" style="margin-bottom:18px;">
        <div class="hv-flex-between" style="margin-bottom:12px; flex-wrap:wrap; gap:8px;">
          <div>
            <h2 style="margin:0 0 2px; font-size:18px;">Admin Signal Composer</h2>
            <div style="font-size:12px; color:var(--text-muted);">Publish directly to Admin Signals tab with optional chart screenshot, preview, pin, and strictly opt-in external broadcast.</div>
          </div>
          <span class="hv-badge hv-badge-warning">ADMIN ORIGIN</span>
        </div>
        <form id="adm-sig-form" style="display:flex; flex-direction:column; gap:12px;">
          <div class="hv-grid-4" style="gap:10px;">
            <div class="hv-field">
              <label class="hv-micro-label" for="as-mkt">Market</label>
              <select id="as-mkt" class="hv-select"><option>FOREX</option><option>COMMODITIES</option><option>CRYPTO</option><option>INDIAN</option><option>US_EQUITIES</option></select>
            </div>
            <div class="hv-field">
              <label class="hv-micro-label" for="as-inst">Instrument</label>
              <input id="as-inst" class="hv-input" placeholder="e.g. XAUUSD, BTCUSD, EURUSD" required />
            </div>
            <div class="hv-field">
              <label class="hv-micro-label" for="as-dir">Direction</label>
              <select id="as-dir" class="hv-select"><option value="BUY">BUY</option><option value="SELL">SELL</option></select>
            </div>
            <div class="hv-field">
              <label class="hv-micro-label" for="as-tf">Timeframe</label>
              <select id="as-tf" class="hv-select"><option>1M</option><option>3M</option><option>5M</option><option>15M</option><option>30M</option><option>45M</option><option value="1H" selected>1H</option><option>2H</option><option>4H</option><option>6H</option><option>8H</option><option>12H</option><option>D1</option><option>W1</option><option>MN</option></select>
            </div>
          </div>

          <div class="hv-grid-4" style="gap:10px;">
            <div class="hv-field"><label class="hv-micro-label" for="as-entry">Entry Price (Exact)</label><input id="as-entry" class="hv-input" placeholder="e.g. 3715.40" /></div>
            <div class="hv-field"><label class="hv-micro-label" for="as-zone">or Entry Zone</label><input id="as-zone" class="hv-input" placeholder="e.g. 3712.00 - 3716.00" /></div>
            <div class="hv-field"><label class="hv-micro-label" for="as-sl">Stop Loss</label><input id="as-sl" class="hv-input" placeholder="e.g. 3702.00" /></div>
            <div class="hv-field"><label class="hv-micro-label" for="as-tp1">Take Profit 1</label><input id="as-tp1" class="hv-input" placeholder="e.g. 3738.00" /></div>
          </div>

          <div class="hv-grid-3" style="gap:10px;">
            <div class="hv-field"><label class="hv-micro-label" for="as-tp2">Take Profit 2 (Optional)</label><input id="as-tp2" class="hv-input" placeholder="Optional TP2" /></div>
            <div class="hv-field"><label class="hv-micro-label" for="as-tp3">Take Profit 3 (Optional)</label><input id="as-tp3" class="hv-input" placeholder="Optional TP3" /></div>
            <div class="hv-field"><label class="hv-micro-label" for="as-note">Risk / Invalidation Note</label><input id="as-note" class="hv-input" placeholder="e.g. Invalidated below H1 swing low" /></div>
          </div>

          <div class="hv-grid-2" style="gap:12px;">
            <div class="hv-field">
              <label class="hv-micro-label" for="as-analysis">Signal Explanation &amp; Technical Analysis</label>
              <textarea id="as-analysis" class="hv-textarea" style="min-height:92px;" placeholder="Explain structure, liquidity sweep, BOS, or setup criteria..."></textarea>
            </div>
            <div class="hv-field">
              <label class="hv-micro-label" for="as-chart">Optional Chart Screenshot (PNG, JPG, WEBP)</label>
              <input id="as-chart" type="file" accept="image/png,image/jpeg,image/webp" class="hv-input" />
              <div id="as-chart-prev" style="font-size:11.5px; color:var(--text-muted); margin-top:4px;">Attached screenshot displays cleanly inside Admin Signals cards.</div>
            </div>
          </div>

          <div class="hv-grid-3" style="gap:10px; align-items:center;">
            <div class="hv-field">
              <label class="hv-micro-label" for="as-status">Publish Visibility</label>
              <select id="as-status" class="hv-select"><option value="approved">Publish Live Now</option><option value="pending">Save Draft (Hidden)</option></select>
            </div>
            <div class="hv-field">
              <label class="hv-micro-label" for="as-life">Signal State</label>
              <select id="as-life" class="hv-select"><option value="active">LIVE</option><option value="closed">CLOSED</option><option value="stopped_out">INVALIDATED</option><option value="expired">EXPIRED</option></select>
            </div>
            <label style="display:flex; gap:8px; align-items:center; font-size:13px; padding-top:16px;">
              <input type="checkbox" id="as-pinned" /> Pin signal at top of Admin Signals
            </label>
          </div>

          <!-- Optional External Publishing Architecture (Default Off, Explicit Opt-In) -->
          <div style="padding:10px 12px; background:var(--bg-canvas); border:1px solid var(--border-subtle); border-radius:8px;">
            <div class="hv-micro-label" style="margin-bottom:6px;">Optional External Publishing (Disabled Unless Explicitly Checked)</div>
            <div style="display:flex; gap:14px; flex-wrap:wrap; align-items:center; font-size:12.5px;">
              <label><input type="checkbox" id="as-ext-tg" /> Also send to authorized Telegram Channel</label>
              <label><input type="checkbox" id="as-ext-wa" /> Also send via WhatsApp Cloud API</label>
              <input id="as-ext-wa-to" class="hv-input" style="max-width:220px; padding:4px 8px; font-size:12px;" placeholder="WhatsApp recipient e.g. 9198..." />
            </div>
          </div>

          <div id="as-preview-box" style="display:none; padding:12px; border:1px solid var(--accent-border); border-radius:8px; background:var(--bg-canvas);"></div>

          <div style="display:flex; gap:10px; flex-wrap:wrap; justify-content:flex-end;">
            <button type="button" id="as-preview-btn" class="btn btn-secondary">Preview Before Publishing</button>
            <button type="submit" id="as-publish-btn" class="btn btn-primary">Publish Admin Signal</button>
          </div>
        </form>
      </div>

      <!-- 2. Telegram & WhatsApp Authorized Sources + Connection Controls -->
      <div class="hv-grid-2" style="gap:16px; margin-bottom:18px; align-items:start;">
        <div class="hv-card">
          <div class="hv-flex-between" style="margin-bottom:10px;">
            <h3 style="margin:0;">Telegram &amp; WhatsApp Webhook Health</h3>
            <button type="button" id="adm-tg-sync-btn" class="btn btn-secondary btn-sm">Sync Telegram Updates</button>
          </div>
          <div style="display:flex; flex-direction:column; gap:8px; font-size:12.5px; color:var(--text-secondary);">
            <div><strong>Telegram Bot Status:</strong> ${HVApi.escapeHtml(tg.status)} ${tg.bot_info?.username ? '(' + HVApi.escapeHtml(tg.bot_info.username) + ')' : ''} &bull; Received: ${tg.messages_received || 0}</div>
            ${tg.api_error ? `<div style="color:var(--bearish);">Telegram API: ${HVApi.escapeHtml(tg.api_error)}</div>` : ''}
            <div><strong>Telegram Webhook URL:</strong> <code>${HVApi.escapeHtml(webhooks.telegram || '')}</code></div>
            <div><strong>WhatsApp Cloud Status:</strong> ${HVApi.escapeHtml(wa.status)} &bull; Received: ${wa.messages_received || 0}</div>
            <div><strong>WhatsApp Webhook URL:</strong> <code>${HVApi.escapeHtml(webhooks.whatsapp || '')}</code></div>
            <div style="font-size:11.5px; color:var(--text-muted);">API tokens and webhook secrets live strictly inside server <code>.env</code> and are never exposed here.</div>
          </div>
        </div>

        <div class="hv-card">
          <h3 style="margin:0 0 10px;">Authorized Live Feed Sources (${allSources.length})</h3>
          <form id="adm-src-form" class="hv-grid-3" style="gap:8px; margin-bottom:10px;">
            <select id="src-provider" class="hv-select">
              <option value="telegram_channel">Telegram Channel / Group</option>
              <option value="telegram_bot">Telegram Bot</option>
              <option value="whatsapp">WhatsApp Cloud API</option>
            </select>
            <input id="src-name" class="hv-input" placeholder="Display Name" required />
            <input id="src-ext-id" class="hv-input" placeholder="Chat ID (-100...) / Phone ID" required />
            <button type="submit" class="btn btn-primary btn-sm" style="grid-column:1/-1;">Add / Update Authorized Source</button>
          </form>
          <div style="display:flex; flex-direction:column; gap:6px; max-height:170px; overflow-y:auto;">
            ${allSources.map(src => `
              <div class="hv-flex-between" style="padding:6px 8px; background:var(--bg-canvas); border:1px solid var(--border-subtle); border-radius:6px; font-size:12px;">
                <div>
                  <strong>${HVApi.escapeHtml(src.source_name)}</strong>
                  <span class="hv-badge" style="margin-left:4px;">${HVApi.escapeHtml(src.provider)}</span>
                  <span style="color:var(--text-muted); margin-left:4px;">${HVApi.escapeHtml(src.external_source_id)}</span>
                </div>
                <div style="display:flex; gap:6px;">
                  <button type="button" class="btn btn-secondary btn-sm" onclick="HVApi.patch('admin/signals/sources/${src.uuid}', { is_enabled: ${src.is_enabled ? 'false' : 'true'} }).then(()=>HVAdmin.renderSignalsAdmin())">${src.is_enabled ? 'Disable' : 'Enable'}</button>
                  <button type="button" class="btn btn-danger btn-sm" onclick="HVApi.del('admin/signals/sources/${src.uuid}').then(()=>HVAdmin.renderSignalsAdmin())">Remove</button>
                </div>
              </div>
            `).join('') || '<div style="font-size:12px; color:var(--text-muted);">No sources registered yet. Add your Telegram Channel/Group ID (-100...), Bot, or WhatsApp Phone Number ID above.</div>'}
          </div>
        </div>
      </div>

      <!-- 3. Published Admin Signals Management + Edit / Close / Invalidate / Audit -->
      <div class="hv-card" style="margin-bottom:18px;">
        <h3 style="margin:0 0 12px;">Published Admin Signals History (${adminSignals.length})</h3>
        <div id="adm-sig-edit-wrap" style="display:none; margin-bottom:14px; padding:12px; border:1px solid var(--accent-border); border-radius:8px; background:var(--bg-canvas);"></div>
        <div class="hv-table-wrap">
          <table class="hv-table">
            <thead><tr><th>Instrument &amp; Pin</th><th>Dir / TF</th><th>Entry / SL / TP</th><th>Visibility</th><th>Lifecycle</th><th>Actions</th></tr></thead>
            <tbody>
              ${adminSignals.map(s => `
                <tr>
                  <td>
                    <strong>${HVApi.escapeHtml(s.instrument)}</strong>
                    ${s.is_pinned ? '<span class="hv-badge hv-badge-warning" style="margin-left:4px;">PINNED</span>' : ''}
                    <div style="font-size:11px; color:var(--text-muted);">${HVApi.escapeHtml(s.market_code)} &bull; ${HVApi.escapeHtml(s.published_at || s.created_at)}</div>
                  </td>
                  <td><span class="hv-badge ${s.direction === 'BUY' ? 'hv-badge-bullish' : 'hv-badge-bearish'}">${HVApi.escapeHtml(s.direction)}</span> <span class="hv-badge">${HVApi.escapeHtml(s.timeframe)}</span></td>
                  <td class="tabular-nums" style="font-size:12px;">E: ${HVApi.escapeHtml(s.entry_zone || s.entry_price || '—')} | SL: ${HVApi.escapeHtml(s.stop_loss || '—')} | TP: ${HVApi.escapeHtml(s.take_profit_1 || '—')}</td>
                  <td><span class="hv-badge ${s.status === 'approved' ? 'hv-badge-bullish' : 'hv-badge-warning'}">${HVApi.escapeHtml(s.status)}</span></td>
                  <td>
                    <select class="hv-select" style="padding:4px 8px; font-size:12px;" onchange="HVApi.patch('admin/signals/${s.uuid}', { trade_status: this.value }).then(()=>{ HVApi.toast('Lifecycle updated','success'); HVAdmin.renderSignalsAdmin(); })">
                      ${[['active', 'LIVE'], ['target_hit', 'TARGET HIT'], ['closed', 'CLOSED'], ['stopped_out', 'INVALIDATED'], ['cancelled', 'CANCELLED'], ['expired', 'EXPIRED']].map(([val, lbl]) => `<option value="${val}" ${s.trade_status === val ? 'selected' : ''}>${lbl}</option>`).join('')}
                    </select>
                  </td>
                  <td style="display:flex; gap:5px; flex-wrap:wrap;">
                    <button type="button" class="btn btn-secondary btn-sm adm-edit-sig-btn" data-sig="${HVApi.escapeHtml(JSON.stringify({ uuid: s.uuid, instrument: s.instrument, market_code: s.market_code, timeframe: s.timeframe, direction: s.direction, entry_price: s.entry_price || '', entry_zone: s.entry_zone || '', stop_loss: s.stop_loss || '', take_profit_1: s.take_profit_1 || '', formatted_message: s.formatted_message || '', risk_note: s.risk_note || '', is_pinned: !!s.is_pinned }))}">Edit</button>
                    <button type="button" class="btn btn-ghost btn-sm" onclick="HVApi.patch('admin/signals/${s.uuid}', { is_pinned: ${s.is_pinned ? 'false' : 'true'} }).then(()=>HVAdmin.renderSignalsAdmin())">${s.is_pinned ? 'Unpin' : 'Pin'}</button>
                    <button type="button" class="btn btn-danger btn-sm" onclick="if(confirm('Delete published signal?')) HVApi.del('admin/signals/${s.uuid}').then(()=>HVAdmin.renderSignalsAdmin())">Delete</button>
                  </td>
                </tr>
              `).join('') || '<tr><td colspan="6" style="color:var(--text-muted);">No Admin-published signals yet. Use the Admin Signal Composer above to publish one.</td></tr>'}
            </tbody>
          </table>
        </div>
      </div>

      <!-- 4. AI Market Signals Control & History + Live Feed / Audit Logs -->
      <div class="hv-card" style="margin-bottom:18px;">
        <div class="hv-flex-between" style="flex-wrap:wrap; gap:10px; margin-bottom:12px;">
          <div>
            <h3 style="margin:0 0 4px;">AI Market Signals History (${aiSignals.length})</h3>
            <div style="font-size:12px; color:var(--text-muted);">Evaluated strictly from verified OHLCV data (separate from Admin Signals).</div>
          </div>
          <form id="adm-gen-sig-form" style="display:flex; gap:8px; flex-wrap:wrap;">
            <select id="adm-gen-inst" class="hv-select" style="width:140px;"><option>XAUUSD</option><option>BTCUSD</option><option>ETHUSD</option><option>EURUSD</option><option>GBPUSD</option><option>USDJPY</option><option>NIFTY 50</option><option>NAS100</option></select>
            <select id="adm-gen-tf" class="hv-select" style="width:115px;"><option>1M</option><option>3M</option><option>5M</option><option>15M</option><option>30M</option><option>45M</option><option selected>1H</option><option>2H</option><option>4H</option><option>6H</option><option>8H</option><option>12H</option><option>D1</option><option>W1</option><option>MN</option></select>
            <button type="submit" id="adm-gen-btn" class="btn btn-primary btn-sm">Generate AI Market Signal</button>
          </form>
        </div>
        <div class="hv-table-wrap">
          <table class="hv-table">
            <thead><tr><th>Instrument &amp; Feed</th><th>Signal / TF</th><th>Entry / SL / TP / R:R</th><th>Lifecycle</th><th>Timestamp</th></tr></thead>
            <tbody>
              ${aiSignals.slice(0, 25).map(s => `
                <tr>
                  <td><strong>${HVApi.escapeHtml(s.instrument)}</strong><div style="font-size:11px; color:var(--text-muted);">${HVApi.escapeHtml(s.data_source || 'Market Engine')}</div></td>
                  <td><span class="hv-badge ${s.signal_classification === 'BUY' ? 'hv-badge-bullish' : s.signal_classification === 'SELL' ? 'hv-badge-bearish' : 'hv-badge-warning'}">${HVApi.escapeHtml(s.signal_classification || s.direction)}</span> <span class="hv-badge">${HVApi.escapeHtml(s.timeframe)}</span></td>
                  <td class="tabular-nums" style="font-size:12px;">${HVApi.escapeHtml(s.entry_zone || s.entry_price || '—')} | SL: ${HVApi.escapeHtml(s.stop_loss || '—')} | TP: ${HVApi.escapeHtml(s.take_profit_1 || '—')} | ${HVApi.escapeHtml(s.risk_reward_ratio || '—')}</td>
                  <td><span class="hv-badge">${HVApi.escapeHtml(s.lifecycle_status || 'LIVE')}</span></td>
                  <td class="tabular-nums" style="font-size:11.5px;">${HVApi.escapeHtml(s.data_timestamp || s.created_at)}</td>
                </tr>
              `).join('') || '<tr><td colspan="5" style="color:var(--text-muted);">No AI Market Signals generated yet.</td></tr>'}
            </tbody>
          </table>
        </div>
      </div>

      <div class="hv-grid-2" style="gap:16px;">
        <div class="hv-card">
          <h3 style="margin:0 0 10px;">Recent Live Messages (${liveMsgs.length})</h3>
          <div style="max-height:220px; overflow-y:auto; display:flex; flex-direction:column; gap:6px; font-size:12px;">
            ${liveMsgs.map(m => `<div style="padding:6px 8px; border-bottom:1px solid var(--border-subtle);"><strong>[${HVApi.escapeHtml(m.origin_label)}]</strong> ${HVApi.escapeHtml(m.source_name)}: ${HVApi.escapeHtml((m.message_text || m.caption_text || '[Media]').slice(0, 90))} <span style="color:var(--text-muted);">(${HVApi.escapeHtml(m.external_timestamp || m.created_at)})</span></div>`).join('') || '<div style="color:var(--text-muted);">No Telegram/WhatsApp messages received yet.</div>'}
          </div>
        </div>
        <div class="hv-card">
          <h3 style="margin:0 0 10px;">Admin Signal Audit &amp; Integration Errors</h3>
          <div style="max-height:220px; overflow-y:auto; display:flex; flex-direction:column; gap:6px; font-size:12px;">
            ${auditLogs.map(l => `<div style="padding:5px 0; border-bottom:1px solid var(--border-subtle);"><strong>${HVApi.escapeHtml(l.action)}</strong> &bull; ${HVApi.escapeHtml(l.note)} <span style="color:var(--text-muted);">(${HVApi.escapeHtml(l.created_at)})</span></div>`).join('') || ''}
            ${intErrors.map(e => `<div style="padding:5px 0; color:var(--bearish); border-bottom:1px solid var(--border-subtle);">[ERROR ${HVApi.escapeHtml(e.provider)}] ${HVApi.escapeHtml(e.model)} (${HVApi.escapeHtml(e.created_at)})</div>`).join('') || ''}
            ${!auditLogs.length && !intErrors.length ? '<div style="color:var(--text-muted);">No audit events or integration errors recorded yet.</div>' : ''}
          </div>
        </div>
      </div>
    `;

    // Composer live preview
    document.getElementById('as-preview-btn')?.addEventListener('click', () => {
      const box = document.getElementById('as-preview-box');
      const inst = document.getElementById('as-inst').value || 'INSTRUMENT';
      const dir = document.getElementById('as-dir').value;
      const tf = document.getElementById('as-tf').value;
      const entry = document.getElementById('as-zone').value || document.getElementById('as-entry').value || '—';
      const sl = document.getElementById('as-sl').value || '—';
      const tp1 = document.getElementById('as-tp1').value || '—';
      const txt = document.getElementById('as-analysis').value || '';
      box.style.display = 'block';
      box.innerHTML = `<div class="hv-micro-label" style="margin-bottom:6px;">Signal Preview (ADMIN)</div>
        <strong>${HVApi.escapeHtml(inst.toUpperCase())} &bull; ${HVApi.escapeHtml(dir)} &bull; ${HVApi.escapeHtml(tf)}</strong>
        <div class="tabular-nums" style="margin-top:4px; font-size:12.5px;">Entry: ${HVApi.escapeHtml(entry)} | SL: ${HVApi.escapeHtml(sl)} | TP1: ${HVApi.escapeHtml(tp1)}</div>
        ${txt ? `<div style="margin-top:6px; font-size:12.5px; white-space:pre-wrap; color:var(--text-secondary);">${HVApi.escapeHtml(txt)}</div>` : ''}`;
    });

    // Composer submit (multipart for optional screenshot upload)
    document.getElementById('adm-sig-form')?.addEventListener('submit', async (ev) => {
      ev.preventDefault();
      const extTg = document.getElementById('as-ext-tg').checked;
      const extWa = document.getElementById('as-ext-wa').checked;
      let confirmExt = false;
      if (extTg || extWa) {
        if (!window.confirm('You selected external Telegram/WhatsApp publishing. Confirm sending this Admin signal externally?')) {
          return;
        }
        confirmExt = true;
      }

      const btn = document.getElementById('as-publish-btn');
      btn.disabled = true; btn.textContent = 'Publishing...';
      try {
        const fd = new FormData();
        fd.append('market_code', document.getElementById('as-mkt').value);
        fd.append('instrument', document.getElementById('as-inst').value);
        fd.append('direction', document.getElementById('as-dir').value);
        fd.append('timeframe', document.getElementById('as-tf').value);
        fd.append('entry_price', document.getElementById('as-entry').value);
        fd.append('entry_zone', document.getElementById('as-zone').value);
        fd.append('stop_loss', document.getElementById('as-sl').value);
        fd.append('take_profit_1', document.getElementById('as-tp1').value);
        fd.append('take_profit_2', document.getElementById('as-tp2').value);
        fd.append('take_profit_3', document.getElementById('as-tp3').value);
        fd.append('risk_note', document.getElementById('as-note').value);
        fd.append('formatted_message', document.getElementById('as-analysis').value);
        fd.append('status', document.getElementById('as-status').value);
        fd.append('trade_status', document.getElementById('as-life').value);
        if (document.getElementById('as-pinned').checked) fd.append('is_pinned', '1');
        if (extTg) fd.append('publish_to_telegram', '1');
        if (extWa) {
          fd.append('publish_to_whatsapp', '1');
          fd.append('whatsapp_recipient', document.getElementById('as-ext-wa-to').value);
        }
        if (confirmExt) fd.append('confirm_external_publish', '1');
        const chartFile = document.getElementById('as-chart').files[0];
        if (chartFile) fd.append('chart_image', chartFile);

        await HVApi.post('admin/signals', fd);
        HVApi.toast('Admin signal published cleanly.', 'success');
        this.renderSignalsAdmin();
      } catch (err) {
        HVApi.toast(err.message, 'error');
      } finally {
        btn.disabled = false; btn.textContent = 'Publish Admin Signal';
      }
    });

    // Inline Edit Drawer for Existing Admin Signals
    document.querySelectorAll('.adm-edit-sig-btn').forEach(btn => {
      btn.addEventListener('click', () => {
        const sig = JSON.parse(btn.dataset.sig);
        const wrap = document.getElementById('adm-sig-edit-wrap');
        wrap.style.display = 'block';
        wrap.innerHTML = `
          <form id="adm-sig-edit-form" style="display:flex; flex-direction:column; gap:8px;">
            <div class="hv-flex-between"><strong>Editing Admin Signal: ${HVApi.escapeHtml(sig.instrument)}</strong><button type="button" class="btn btn-ghost btn-sm" onclick="document.getElementById('adm-sig-edit-wrap').style.display='none'">Close</button></div>
            <div class="hv-grid-4" style="gap:8px;">
              <input id="ed-entry" class="hv-input" value="${HVApi.escapeHtml(sig.entry_price)}" placeholder="Entry Price" />
              <input id="ed-zone" class="hv-input" value="${HVApi.escapeHtml(sig.entry_zone)}" placeholder="Entry Zone" />
              <input id="ed-sl" class="hv-input" value="${HVApi.escapeHtml(sig.stop_loss)}" placeholder="Stop Loss" />
              <input id="ed-tp1" class="hv-input" value="${HVApi.escapeHtml(sig.take_profit_1)}" placeholder="Take Profit 1" />
            </div>
            <textarea id="ed-msg" class="hv-textarea" style="min-height:60px;">${HVApi.escapeHtml(sig.formatted_message)}</textarea>
            <div class="hv-flex-between"><input id="ed-note" class="hv-input" value="${HVApi.escapeHtml(sig.risk_note)}" placeholder="Risk note" style="flex:1; margin-right:8px;" /><button type="submit" class="btn btn-primary btn-sm">Save Edit</button></div>
          </form>`;
        document.getElementById('adm-sig-edit-form').addEventListener('submit', async (ev) => {
          ev.preventDefault();
          await HVApi.patch(`admin/signals/${sig.uuid}`, {
            entry_price: document.getElementById('ed-entry').value,
            entry_zone: document.getElementById('ed-zone').value,
            stop_loss: document.getElementById('ed-sl').value,
            take_profit_1: document.getElementById('ed-tp1').value,
            formatted_message: document.getElementById('ed-msg').value,
            risk_note: document.getElementById('ed-note').value,
          });
          HVApi.toast('Admin signal updated & audited.', 'success');
          this.renderSignalsAdmin();
        });
      });
    });

    document.getElementById('adm-src-form')?.addEventListener('submit', async (ev) => {
      ev.preventDefault();
      try {
        await HVApi.post('admin/signals/sources', {
          provider: document.getElementById('src-provider').value,
          source_name: document.getElementById('src-name').value,
          external_source_id: document.getElementById('src-ext-id').value,
          is_enabled: true,
        });
        HVApi.toast('Authorized source saved.', 'success');
        this.renderSignalsAdmin();
      } catch (err) {
        HVApi.toast(err.message, 'error');
      }
    });

    document.getElementById('adm-tg-sync-btn')?.addEventListener('click', async () => {
      try {
        const r = await HVApi.post('admin/signals/sync-telegram', {});
        HVApi.toast(`Telegram checked: ${r.data.ingested} new, ${r.data.duplicates} dup.`, 'success');
        this.renderSignalsAdmin();
      } catch (err) {
        HVApi.toast(err.message, 'error');
      }
    });

    document.getElementById('adm-gen-sig-form')?.addEventListener('submit', async (ev) => {
      ev.preventDefault();
      const btn = document.getElementById('adm-gen-btn');
      btn.disabled = true; btn.textContent = 'Generating...';
      try {
        const resG = await HVApi.post('admin/signals/generate', {
          instrument: document.getElementById('adm-gen-inst').value,
          timeframe: document.getElementById('adm-gen-tf').value,
        });
        HVApi.toast(resG.message || 'AI Market Signal generated.', 'success');
        this.renderSignalsAdmin();
      } catch (err) {
        HVApi.toast(err.message, 'error');
      } finally {
        btn.disabled = false; btn.textContent = 'Generate AI Market Signal';
      }
    });
  },

  async renderChartMonitor() {
    const main = document.getElementById('adm-main');
    main.innerHTML = '<div class="hv-card"><div class="hv-micro-label">Loading Chart Intelligence Monitor...</div></div>';
    const res = await HVApi.get('admin/chart-monitor');
    const d = res.data;
    main.innerHTML = `
      <h1 style="margin:0 0 6px; font-size:24px;">Chart Intelligence Monitor</h1>
      <p style="color:var(--text-secondary); margin:0 0 18px;">Live usage telemetry by depth, market, instrument, and failed vision requests.</p>
      <div class="hv-grid-3" style="margin-bottom:18px;">
        <div class="hv-card hv-card-compact"><div class="hv-micro-label">Total Live Analyses</div><div class="hv-metric-value">${d.total_analyses}</div></div>
        <div class="hv-card hv-card-compact"><div class="hv-micro-label">Insufficient Images Flagged</div><div class="hv-metric-value">${d.insufficient_image_count}</div></div>
        <div class="hv-card hv-card-compact"><div class="hv-micro-label">Recent API Failures</div><div class="hv-metric-value" style="color:${(d.recent_api_errors || []).length ? 'var(--bearish)' : 'var(--bullish)'};">${(d.recent_api_errors || []).length}</div></div>
      </div>
      <div class="hv-grid-3" style="gap:16px; margin-bottom:18px;">
        <div class="hv-card"><h3 style="margin:0 0 10px; font-size:15px;">By Analysis Depth</h3>${(d.by_depth || []).map(x => `<div class="hv-flex-between" style="padding:6px 0; border-bottom:1px solid var(--border-subtle);"><span>${HVApi.escapeHtml(x.analysis_depth)}</span><strong class="tabular-nums">${x.cnt}</strong></div>`).join('') || '<div style="color:var(--text-muted);">No data</div>'}</div>
        <div class="hv-card"><h3 style="margin:0 0 10px; font-size:15px;">By Market</h3>${(d.by_market || []).map(x => `<div class="hv-flex-between" style="padding:6px 0; border-bottom:1px solid var(--border-subtle);"><span>${HVApi.escapeHtml(x.market_code)}</span><strong class="tabular-nums">${x.cnt}</strong></div>`).join('') || '<div style="color:var(--text-muted);">No data</div>'}</div>
        <div class="hv-card"><h3 style="margin:0 0 10px; font-size:15px;">Top Instruments</h3>${(d.top_instruments || []).map(x => `<div class="hv-flex-between" style="padding:6px 0; border-bottom:1px solid var(--border-subtle);"><span>${HVApi.escapeHtml(x.instrument)}</span><strong class="tabular-nums">${x.cnt}</strong></div>`).join('') || '<div style="color:var(--text-muted);">No data</div>'}</div>
      </div>
      <div class="hv-card">
        <h3 style="margin:0 0 10px;">Recent API Error Telemetry</h3>
        <div class="hv-table-wrap"><table class="hv-table">
          <thead><tr><th>ID</th><th>Feature</th><th>Model</th><th>Latency ms</th><th>Timestamp</th></tr></thead>
          <tbody>
            ${(d.recent_api_errors || []).map(e => `<tr><td class="tabular-nums">${e.id}</td><td>${HVApi.escapeHtml(e.feature_key)}</td><td>${HVApi.escapeHtml(e.model)}</td><td class="tabular-nums">${e.latency_ms}</td><td class="tabular-nums">${HVApi.escapeHtml(e.created_at)}</td></tr>`).join('') || '<tr><td colspan="5" style="color:var(--text-muted);">Zero recent AI errors logged.</td></tr>'}
          </tbody>
        </table></div>
      </div>
    `;
  },

  async renderMarketStatus() {
    const main = document.getElementById('adm-main');
    main.innerHTML = '<div class="hv-card"><div class="hv-micro-label">Checking Platform Integrations &amp; Logs...</div></div>';
    const res = await HVApi.get('admin/market-status');
    const d = res.data;
    const stats = d.signal_stats || {};
    const curMode = d.provider_mode || 'auto';
    main.innerHTML = `
      <h1 style="margin:0 0 6px; font-size:24px;">Market Data Status &amp; Error Logs</h1>
      <p style="color:var(--text-secondary); margin:0 0 18px;">Configure market-data providers, toggle Trading Signals availability, and monitor AI/system telemetry (never prints secrets).</p>

      <div class="hv-card" style="margin-bottom:18px;">
        <h3 style="margin:0 0 12px;">Market Data Provider &amp; Signals Control</h3>
        <form id="adm-md-form" class="hv-grid-3" style="gap:12px; align-items:end;">
          <div class="hv-field">
            <label class="hv-micro-label" for="md-provider-sel">Active Market Data Mode</label>
            <select id="md-provider-sel" class="hv-select">
              <option value="auto" ${curMode === 'auto' ? 'selected' : ''}>Auto (Configured Keys + Verified Public Feeds)</option>
              <option value="public_feeds" ${curMode === 'public_feeds' ? 'selected' : ''}>Verified Public Feeds Only (Kraken &amp; Yahoo Finance)</option>
              <option value="twelve_data" ${curMode === 'twelve_data' ? 'selected' : ''}>Twelve Data API Key Only</option>
              <option value="disabled" ${curMode === 'disabled' ? 'selected' : ''}>Paused / Disabled</option>
            </select>
          </div>
          <div class="hv-field">
            <label style="display:flex; gap:8px; align-items:center; font-size:13px;">
              <input type="checkbox" id="md-sig-enabled" ${stats.signals_feature_enabled !== false ? 'checked' : ''} />
              Enable Trading Signals Module for Customers
            </label>
            <div style="font-size:11.5px; color:var(--text-muted); margin-top:4px;">Total Signals: ${stats.total_signals || 0} &bull; Live Engine: ${stats.live_engine_signals || 0}</div>
          </div>
          <button type="submit" class="btn btn-primary">Save Provider Settings</button>
        </form>
      </div>

      <div class="hv-card" style="margin-bottom:18px;">
        <h3 style="margin:0 0 12px;">Configured Integrations</h3>
        <div class="hv-table-wrap"><table class="hv-table">
          <thead><tr><th>Provider / Module</th><th>Status</th><th>Operational Mode</th></tr></thead>
          <tbody>
            ${(d.integrations || []).map(i => `
              <tr>
                <td><strong>${HVApi.escapeHtml(i.name)}</strong></td>
                <td><span class="hv-badge ${i.configured ? 'hv-badge-bullish' : 'hv-badge-warning'}">${i.configured ? 'CONFIGURED' : 'UNCONFIGURED'}</span></td>
                <td>${HVApi.escapeHtml(i.mode)}</td>
              </tr>
            `).join('')}
          </tbody>
        </table></div>
      </div>
      <div class="hv-card">
        <h3 style="margin:0 0 12px;">System API Error Log (Last 40)</h3>
        <div class="hv-table-wrap"><table class="hv-table">
          <thead><tr><th>ID</th><th>Feature</th><th>Provider</th><th>Model</th><th>Latency ms</th><th>Timestamp</th></tr></thead>
          <tbody>
            ${(d.error_logs || []).map(e => `<tr><td class="tabular-nums">${e.id}</td><td>${HVApi.escapeHtml(e.feature_key)}</td><td>${HVApi.escapeHtml(e.provider)}</td><td>${HVApi.escapeHtml(e.model)}</td><td class="tabular-nums">${e.latency_ms}</td><td class="tabular-nums">${HVApi.escapeHtml(e.created_at)}</td></tr>`).join('') || '<tr><td colspan="6" style="color:var(--text-muted);">No error logs found.</td></tr>'}
          </tbody>
        </table></div>
      </div>
    `;

    document.getElementById('adm-md-form')?.addEventListener('submit', async (ev) => {
      ev.preventDefault();
      try {
        const resp = await HVApi.post('admin/market-provider', {
          provider_mode: document.getElementById('md-provider-sel').value,
          trading_signals_enabled: document.getElementById('md-sig-enabled').checked,
        });
        HVApi.toast(resp.message || 'Market provider saved.', 'success');
        this.renderMarketStatus();
      } catch (err) {
        HVApi.toast(err.message, 'error');
      }
    });
  },

  async renderNotificationsAdmin() {
    const main = document.getElementById('adm-main');
    main.innerHTML = '<div class="hv-card"><div class="hv-micro-label">Loading Notification Management...</div></div>';
    const [res, usersRes] = await Promise.all([
      HVApi.get('admin/notifications'),
      HVApi.get('admin/notifications/users'),
    ]);

    const d = res.data || {};
    const sum = d.summary || {};
    const vapid = d.vapid || {};
    const campaigns = d.campaigns || [];
    const failures = d.recent_push_failures || [];
    const usersList = Array.isArray(usersRes.data) ? usersRes.data : [];

    const makeIdemKey = () => `adm_${Date.now()}_${Math.random().toString(36).slice(2, 10)}`;
    let draftIdemKey = makeIdemKey();

    main.innerHTML = `
      <div class="hv-flex-between" style="margin-bottom:18px; flex-wrap:wrap; gap:10px;">
        <div>
          <h1 style="margin:0 0 4px; font-size:24px;">Notification Management</h1>
          <div style="color:var(--text-muted); font-size:13px;">Manual broadcasts, automatic trading signal alerts, delivery telemetry &amp; Web Push queue.</div>
        </div>
        <div style="display:flex; gap:8px; flex-wrap:wrap; align-items:center;">
          <span class="hv-badge ${vapid.configured ? 'hv-badge-bullish' : 'hv-badge-warning'}">
            Web Push VAPID: ${vapid.configured ? ('READY (' + HVApi.escapeHtml(String(vapid.source || '').toUpperCase()) + ')') : 'NOT CONFIGURED'}
          </span>
          ${!vapid.configured ? `<button type="button" id="adm-gen-vapid-btn" class="btn btn-primary btn-sm">Generate VAPID Keys</button>` : ''}
          <button type="button" id="adm-retry-queue-btn" class="btn btn-secondary btn-sm">Process Retry Queue (${sum.pending_queue || 0})</button>
        </div>
      </div>

      <div class="hv-grid-4" style="margin-bottom:18px;">
        <div class="hv-card hv-card-compact"><div class="hv-micro-label">Campaigns Dispatched</div><div class="hv-metric-value">${sum.total_campaigns || 0}</div><div style="font-size:11px; color:var(--text-muted);">Manual + Signal Auto-Alerts</div></div>
        <div class="hv-card hv-card-compact"><div class="hv-micro-label">In-App Delivered</div><div class="hv-metric-value" style="color:var(--bullish);">${sum.total_in_app_sent || 0}</div><div style="font-size:11px; color:var(--text-muted);">Active users: ${sum.active_users || 0}</div></div>
        <div class="hv-card hv-card-compact"><div class="hv-micro-label">Browser Push Sent</div><div class="hv-metric-value">${sum.total_push_sent || 0}</div><div style="font-size:11px; color:var(--text-muted);">Active devices: ${sum.active_subscriptions || 0}</div></div>
        <div class="hv-card hv-card-compact"><div class="hv-micro-label">Push Failed / Expired</div><div class="hv-metric-value" style="color:${(sum.total_push_failed || 0) > 0 ? 'var(--bearish)' : 'var(--text-primary)'};">${sum.total_push_failed || 0} / ${sum.total_push_expired || 0}</div><div style="font-size:11px; color:var(--text-muted);">Queue waiting: ${sum.pending_queue || 0}</div></div>
      </div>

      <div class="hv-card" style="margin-bottom:18px;">
        <div class="hv-flex-between" style="margin-bottom:12px; flex-wrap:wrap; gap:8px;">
          <h3 style="margin:0;">Manual Notification Composer</h3>
          <span class="hv-micro-label">Protected by duplicate-prevention &amp; CSRF</span>
        </div>
        <form id="adm-notif-form" style="display:flex; flex-direction:column; gap:12px;">
          <div class="hv-grid-3">
            <div class="hv-field">
              <label class="hv-micro-label" for="anf-target">Recipients</label>
              <select id="anf-target" class="hv-select">
                <option value="all">All Registered Users (${sum.active_users || 0})</option>
                <option value="selected">Selected User</option>
              </select>
            </div>
            <div class="hv-field">
              <label class="hv-micro-label" for="anf-type">Notification Type</label>
              <select id="anf-type" class="hv-select">
                <option value="announcement">Announcement</option>
                <option value="system">System Notice</option>
                <option value="signal">Signal Alert</option>
                <option value="signal_update">Trading Update</option>
                <option value="alert">Market Alert</option>
              </select>
            </div>
            <div class="hv-field">
              <label class="hv-micro-label" for="anf-url">Destination URL (Optional)</label>
              <input id="anf-url" class="hv-input" maxlength="255" placeholder="e.g. /dashboard/#signals or /dashboard/#analyzer" />
            </div>
          </div>

          <div id="anf-user-wrap" style="display:none; padding:10px; background:var(--bg-canvas); border:1px solid var(--border-subtle); border-radius:6px;">
            <div class="hv-grid-2">
              <div class="hv-field">
                <label class="hv-micro-label" for="anf-user-search">Filter Recipient User</label>
                <input id="anf-user-search" class="hv-input" placeholder="Search by name, email, phone, or ID..." />
              </div>
              <div class="hv-field">
                <label class="hv-micro-label" for="anf-user-id">Select Registered User</label>
                <select id="anf-user-id" class="hv-select">
                  ${usersList.map(u => `<option value="${Number(u.id)}">#${Number(u.id)} &mdash; ${HVApi.escapeHtml(u.full_name || 'User')} (${HVApi.escapeHtml(u.email || u.phone_e164 || 'No contact')})</option>`).join('') || '<option value="">No active users found</option>'}
                </select>
              </div>
            </div>
          </div>

          <div class="hv-field">
            <label class="hv-micro-label" for="anf-title">Notification Title</label>
            <input id="anf-title" class="hv-input" maxlength="160" placeholder="e.g. London Session Risk Briefing" required />
          </div>

          <div class="hv-field">
            <label class="hv-micro-label" for="anf-message">Message Body</label>
            <textarea id="anf-message" class="hv-textarea" rows="3" maxlength="2000" placeholder="Write concise notification details..." required></textarea>
          </div>

          <div id="anf-preview-box" style="display:none; padding:12px; background:var(--bg-canvas); border:1px solid var(--border-strong); border-radius:6px;"></div>

          <div style="display:flex; justify-content:flex-end; gap:8px; flex-wrap:wrap;">
            <button type="button" id="anf-preview-btn" class="btn btn-secondary">Preview Before Sending</button>
            <button type="submit" id="anf-send-btn" class="btn btn-primary">Send Notification</button>
          </div>
        </form>
      </div>

      <div class="hv-card" style="margin-bottom:18px;">
        <h3 style="margin:0 0 12px;">Notification History &amp; Delivery Status</h3>
        <div class="hv-table-wrap"><table class="hv-table">
          <thead><tr><th>Title &amp; Message</th><th>Source &amp; Type</th><th>Audience</th><th>In-App</th><th>Web Push</th><th>Created (UTC)</th></tr></thead>
          <tbody>
            ${campaigns.map(c => {
              const aud = c.target_type === 'selected'
                ? (`User #${c.target_user_id || '?'} (${HVApi.escapeHtml(c.target_user_name || c.target_user_email || 'Selected')})`)
                : 'All Active Users';
              const srcBadge = c.source === 'admin_manual' ? 'hv-badge-info' : (c.source === 'signal_published' ? 'hv-badge-bullish' : 'hv-badge-warning');
              return `
                <tr>
                  <td style="max-width:340px;">
                    <strong>${HVApi.escapeHtml(c.title)}</strong>
                    <div style="font-size:12px; color:var(--text-secondary); margin-top:2px;">${HVApi.escapeHtml(String(c.message || '').slice(0, 140))}</div>
                    ${c.destination_url ? `<div style="font-size:11px; color:var(--accent); margin-top:2px;">Target: ${HVApi.escapeHtml(c.destination_url)}</div>` : ''}
                  </td>
                  <td>
                    <span class="hv-badge ${srcBadge}">${HVApi.escapeHtml(String(c.source || '').replace(/_/g, ' ').toUpperCase())}</span>
                    <div style="font-size:11px; color:var(--text-muted); margin-top:3px;">Type: ${HVApi.escapeHtml(c.notification_type)}</div>
                  </td>
                  <td style="font-size:12px;">${aud}</td>
                  <td class="tabular-nums" style="font-size:12px;"><strong style="color:var(--bullish);">${c.in_app_sent}</strong> / ${c.in_app_total}</td>
                  <td class="tabular-nums" style="font-size:12px;">
                    Sent: <strong>${c.push_sent}</strong> / ${c.push_total}
                    <div style="font-size:11px; color:var(--text-muted);">Fail: ${c.push_failed} &bull; Exp: ${c.push_expired}</div>
                  </td>
                  <td class="tabular-nums" style="font-size:11.5px;">${HVApi.escapeHtml(c.created_at)}</td>
                </tr>`;
            }).join('') || '<tr><td colspan="6" style="color:var(--text-muted);">No notification campaigns dispatched yet.</td></tr>'}
          </tbody>
        </table></div>
      </div>

      ${failures.length ? `
      <div class="hv-card">
        <h3 style="margin:0 0 10px;">Recent Push Delivery Errors &amp; Expired Endpoints</h3>
        <div class="hv-table-wrap"><table class="hv-table">
          <thead><tr><th>Queue ID</th><th>Campaign</th><th>User ID</th><th>Status</th><th>HTTP</th><th>Details</th><th>Timestamp</th></tr></thead>
          <tbody>
            ${failures.map(f => `
              <tr>
                <td class="tabular-nums">${f.id}</td>
                <td class="tabular-nums">#${f.campaign_id}</td>
                <td class="tabular-nums">#${f.user_id}</td>
                <td><span class="hv-badge ${f.status === 'expired' ? 'hv-badge-warning' : 'hv-badge-bearish'}">${HVApi.escapeHtml(String(f.status).toUpperCase())}</span></td>
                <td class="tabular-nums">${f.http_status || '—'}</td>
                <td style="font-size:12px; color:var(--text-secondary);">${HVApi.escapeHtml(f.error_message || '—')}</td>
                <td class="tabular-nums" style="font-size:11.5px;">${HVApi.escapeHtml(f.created_at)}</td>
              </tr>`).join('')}
          </tbody>
        </table></div>
      </div>` : ''}
    `;

    const refreshIdem = () => { draftIdemKey = makeIdemKey(); };
    ['anf-target', 'anf-type', 'anf-url', 'anf-user-id', 'anf-title', 'anf-message'].forEach(id => {
      document.getElementById(id)?.addEventListener('input', refreshIdem);
      document.getElementById(id)?.addEventListener('change', refreshIdem);
    });

    document.getElementById('anf-target')?.addEventListener('change', (ev) => {
      document.getElementById('anf-user-wrap').style.display = ev.target.value === 'selected' ? 'block' : 'none';
    });

    let userDeb = null;
    document.getElementById('anf-user-search')?.addEventListener('input', (ev) => {
      clearTimeout(userDeb);
      userDeb = setTimeout(async () => {
        try {
          const uRes = await HVApi.get('admin/notifications/users?q=' + encodeURIComponent(ev.target.value.trim()));
          const list = Array.isArray(uRes.data) ? uRes.data : [];
          const sel = document.getElementById('anf-user-id');
          if (sel) {
            sel.innerHTML = list.map(u => `<option value="${Number(u.id)}">#${Number(u.id)} &mdash; ${HVApi.escapeHtml(u.full_name || 'User')} (${HVApi.escapeHtml(u.email || u.phone_e164 || 'No contact')})</option>`).join('') || '<option value="">No matching active users</option>';
          }
        } catch {}
      }, 260);
    });

    document.getElementById('anf-preview-btn')?.addEventListener('click', () => {
      const box = document.getElementById('anf-preview-box');
      const title = document.getElementById('anf-title').value.trim() || '(Untitled Notification)';
      const msg = document.getElementById('anf-message').value.trim() || '(Empty message body)';
      const type = document.getElementById('anf-type').value;
      const target = document.getElementById('anf-target').value === 'selected'
        ? (document.getElementById('anf-user-id').selectedOptions?.[0]?.textContent || 'Selected User')
        : `All Registered Users (${sum.active_users || 0})`;
      const url = document.getElementById('anf-url').value.trim();

      box.style.display = 'block';
      box.innerHTML = `
        <div class="hv-flex-between" style="margin-bottom:6px; flex-wrap:wrap; gap:6px;">
          <span class="hv-micro-label">Notification Preview &bull; Target: ${HVApi.escapeHtml(target)}</span>
          <span class="hv-badge hv-badge-info">${HVApi.escapeHtml(type.replace(/_/g, ' ').toUpperCase())}</span>
        </div>
        <strong style="display:block; font-size:14px; margin-bottom:4px;">${HVApi.escapeHtml(title)}</strong>
        <div style="font-size:13px; color:var(--text-secondary); white-space:pre-wrap;">${HVApi.escapeHtml(msg)}</div>
        ${url ? `<div style="font-size:11.5px; color:var(--accent); margin-top:6px;">Destination Link: ${HVApi.escapeHtml(url)}</div>` : ''}
      `;
    });

    document.getElementById('adm-notif-form')?.addEventListener('submit', async (ev) => {
      ev.preventDefault();
      const sendBtn = document.getElementById('anf-send-btn');
      sendBtn.disabled = true;
      sendBtn.textContent = 'Sending...';
      try {
        const resp = await HVApi.post('admin/notifications/send', {
          target_type: document.getElementById('anf-target').value,
          target_user_id: document.getElementById('anf-target').value === 'selected' ? Number(document.getElementById('anf-user-id').value) : null,
          notification_type: document.getElementById('anf-type').value,
          destination_url: document.getElementById('anf-url').value.trim(),
          title: document.getElementById('anf-title').value.trim(),
          message: document.getElementById('anf-message').value.trim(),
          idempotency_key: draftIdemKey,
        });
        HVApi.toast(resp.message || 'Notification dispatched.', 'success');
        this.renderNotificationsAdmin();
      } catch (err) {
        HVApi.toast(err.message || 'Unable to send notification.', 'error');
      } finally {
        sendBtn.disabled = false;
        sendBtn.textContent = 'Send Notification';
      }
    });

    document.getElementById('adm-retry-queue-btn')?.addEventListener('click', async () => {
      try {
        const r = await HVApi.post('admin/notifications/retry-queue', {});
        const st = r.data || {};
        HVApi.toast(`Queue run: ${st.processed || 0} processed (${st.sent || 0} sent, ${st.failed || 0} failed, ${st.expired || 0} expired).`, 'success');
        this.renderNotificationsAdmin();
      } catch (err) {
        HVApi.toast(err.message || 'Unable to process push queue.', 'error');
      }
    });

    document.getElementById('adm-gen-vapid-btn')?.addEventListener('click', async () => {
      try {
        await HVApi.post('admin/notifications/vapid-generate', {});
        HVApi.toast('VAPID Web Push keys generated and stored securely.', 'success');
        this.renderNotificationsAdmin();
      } catch (err) {
        HVApi.toast(err.message || 'Unable to generate VAPID keys.', 'error');
      }
    });
  },
};

document.addEventListener('DOMContentLoaded', () => HVAdmin.init());
