/**
 * HARSHVIK GROUP - Admin Control Center Controller
 */

const HVAdmin = {
  state: { user: null, currentView: 'overview' },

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
      users: () => this.renderUsers(),
      monetization: () => this.renderMonetization(),
      payments: () => this.renderPayments(),
      'api-usage': () => this.renderApiUsage(),
      analyses: () => this.renderAnalyses(),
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
        <div class="hv-card hv-card-compact"><div class="hv-micro-label">Verified Revenue</div><div class="hv-metric-value" style="color:var(--bullish);">₹${d.total_revenue_inr}</div><div style="font-size:11px; color:var(--text-muted);">OpenAI Cost: $${d.total_api_cost_usd}</div></div>
      </div>

      <div class="hv-card">
        <h3 style="margin:0 0 12px;">External Integration Readiness</h3>
        <div style="display:flex; gap:10px; flex-wrap:wrap;">
          <span class="hv-badge ${d.openai_configured ? 'hv-badge-bullish' : 'hv-badge-bearish'}">OpenAI Vision: ${d.openai_configured ? 'CONFIGURED' : 'MISSING KEY'}</span>
          <span class="hv-badge ${d.razorpay_configured ? 'hv-badge-bullish' : 'hv-badge-warning'}">Razorpay: ${d.razorpay_configured ? 'CONFIGURED' : 'NOT CONFIGURED'}</span>
          <span class="hv-badge ${d.google_configured ? 'hv-badge-bullish' : 'hv-badge-warning'}">Google OAuth: ${d.google_configured ? 'CONFIGURED' : 'NOT CONFIGURED'}</span>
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
    main.innerHTML = `
      <h1 style="margin:0 0 8px; font-size:24px;">AI Configuration, System Instructions & Rules</h1>
      <p style="color:var(--text-secondary); margin:0 0 16px;">Changes save directly to MySQL, govern every live OpenAI Vision call immediately, and archive a new Prompt Version.</p>

      <div class="hv-card">
        <form id="ai-cfg-form" style="display:flex; flex-direction:column; gap:14px;">
          <div class="hv-grid-4">
            <div class="hv-field"><label class="hv-micro-label">Methodology Name</label><input id="ai-meth" class="hv-input" value="${HVApi.escapeHtml(c.methodology_name)}" /></div>
            <div class="hv-field"><label class="hv-micro-label">OpenAI Model</label><select id="ai-model" class="hv-select"><option ${c.openai_model === 'gpt-4o' ? 'selected' : ''}>gpt-4o</option><option ${c.openai_model === 'gpt-4o-mini' ? 'selected' : ''}>gpt-4o-mini</option></select></div>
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
      <p style="color:var(--text-secondary); margin:0 0 16px;">Only enabled concepts are passed to OpenAI Vision and permitted in customer reports.</p>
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
        <h3>Subscription Plans</h3>
        <div class="hv-table-wrap">
          <table class="hv-table">
            <thead><tr><th>Plan</th><th>Price (INR)</th><th>Monthly Limit</th><th>Daily Limit</th><th>Active</th><th>Save</th></tr></thead>
            <tbody>
              ${res.data.plans.map(p => `
                <tr>
                  <td><strong>${HVApi.escapeHtml(p.name)}</strong></td>
                  <td><input type="number" class="hv-input" id="pl-px-${p.id}" value="${p.price_inr}" style="width:100px;" /></td>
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
        <h3>Feature Pricing & First-Use Free Eligibility</h3>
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
      monthly_analysis_limit: document.getElementById(`pl-ml-${id}`).value,
      daily_analysis_limit: document.getElementById(`pl-dl-${id}`).value,
      is_active: document.getElementById(`pl-ac-${id}`).checked,
    });
    HVApi.toast('Plan updated.', 'success');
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
      <h1 style="margin:0 0 16px; font-size:24px;">OpenAI API Usage & Costs</h1>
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
};

document.addEventListener('DOMContentLoaded', () => HVAdmin.init());
