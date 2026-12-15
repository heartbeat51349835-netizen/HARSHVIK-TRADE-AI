/**
 * HARSHVIK GROUP - Public Website Shared Navigation & Footer (Light Theme)
 */

(function () {
  const path = window.location.pathname.split('/').pop() || 'index.html';
  const navItems = [
    { href: '/', label: 'Home' },
    { href: '/platform.html', label: 'Platform' },
    { href: '/ai-analysis.html', label: 'HARSHVIK AI' },
    { href: '/signals.html', label: 'Trading Signals' },
    { href: '/tools.html', label: 'Trading Tools' },
    { href: '/academy.html', label: 'Academy' },
    { href: '/about.html', label: 'About' },
    { href: '/contact.html', label: 'Contact' },
  ];

  const brandSvg = `
    <svg width="16" height="16" viewBox="0 0 64 64" fill="none" aria-hidden="true">
      <path d="M10 47V17M10 32H28M28 17V47" stroke="currentColor" stroke-width="5.2" stroke-linecap="square" stroke-linejoin="miter"/>
      <path d="M54 24V17H36V47H54V32" stroke="currentColor" stroke-width="5.2" stroke-linecap="square" stroke-linejoin="miter"/>
      <path d="M44 32H54" stroke="#22C55E" stroke-width="5.2" stroke-linecap="square"/>
    </svg>`;

  const headerTarget = document.getElementById('hv-public-header');
  if (headerTarget) {
    headerTarget.innerHTML = `
      <header class="hv-topbar">
        <a href="/" class="hv-brand" aria-label="HARSHVIK GROUP Home">
          <span class="hv-brand-mark">${brandSvg}</span>
          <span>HARSHVIK GROUP</span>
        </a>

        <nav id="hv-pub-nav" class="hv-nav-links" aria-label="Main Navigation">
          ${navItems.map(item => {
            const active = ('/' + path) === item.href || ((path === '' || path === 'index.html') && item.href === '/');
            return `<a href="${item.href}" class="hv-nav-link ${active ? 'active' : ''}">${item.label}</a>`;
          }).join('')}
          <a href="/register.html" id="hv-mobile-cta" class="hv-nav-link hv-mobile-only">Get Started</a>
        </nav>

        <div class="hv-topbar-actions">
          <a href="/login.html" id="hv-nav-login" class="btn btn-secondary btn-sm">Login</a>
          <a href="/register.html" id="hv-nav-cta" class="btn btn-primary btn-sm hv-hide-mobile">Get Started</a>
          <button type="button" class="btn btn-secondary btn-sm hv-mobile-toggle" onclick="document.getElementById('hv-pub-nav').classList.toggle('mobile-open')">Menu</button>
        </div>
      </header>
    `;

    fetch('/api/auth/me', { credentials: 'same-origin' })
      .then(r => r.json())
      .then(res => {
        if (res && res.success && res.data && res.data.authenticated) {
          const loginBtn = document.getElementById('hv-nav-login');
          const ctaBtn = document.getElementById('hv-nav-cta');
          const mobileCta = document.getElementById('hv-mobile-cta');
          if (loginBtn) {
            loginBtn.textContent = res.data.is_admin ? 'Admin' : 'Dashboard';
            loginBtn.href = res.data.is_admin ? '/admin/' : '/dashboard/';
          }
          if (ctaBtn) {
            ctaBtn.textContent = 'Chart Intelligence';
            ctaBtn.href = '/dashboard/#analyzer';
          }
          if (mobileCta) {
            mobileCta.textContent = 'Chart Intelligence';
            mobileCta.href = '/dashboard/#analyzer';
          }
        }
      })
      .catch(() => {});
  }

  const footerTarget = document.getElementById('hv-public-footer');
  if (footerTarget) {
    footerTarget.innerHTML = `
      <footer style="border-top:1px solid var(--border-subtle); background:var(--bg-surface); padding:48px 0 32px; margin-top:64px;">
        <div class="hv-container">
          <div class="hv-grid-4" style="gap:28px; margin-bottom:36px;">
            <div>
              <div class="hv-brand" style="margin-bottom:10px;">
                <span class="hv-brand-mark">${brandSvg}</span>
                <span>HARSHVIK GROUP</span>
              </div>
              <p style="color:var(--text-muted); font-size:13px; margin:0 0 12px;">
                HARSHVIK AI — Intelligent Trading. Smarter Decisions. AI-powered chart analysis, live market signals, trading tools, and structured education by HARSHVIK GROUP.
              </p>
              <span class="hv-badge">HARSHVIK AI &bull; by HARSHVIK GROUP</span>
            </div>
            <div>
              <div class="hv-micro-label" style="margin-bottom:10px;">Platform</div>
              <div style="display:flex; flex-direction:column; gap:7px; font-size:13px; color:var(--text-secondary);">
                <a href="/platform.html">Platform Overview</a>
                <a href="/ai-analysis.html">AI Intelligence</a>
                <a href="/signals.html">Trading Signals</a>
                <a href="/tools.html">Trading Tools</a>
                <a href="/academy.html">Trading Academy</a>
              </div>
            </div>
            <div>
              <div class="hv-micro-label" style="margin-bottom:10px;">Company</div>
              <div style="display:flex; flex-direction:column; gap:7px; font-size:13px; color:var(--text-secondary);">
                <a href="/about.html">About HARSHVIK GROUP</a>
                <a href="/how-it-works.html">How It Works</a>
                <a href="/faq.html">FAQ</a>
                <a href="/contact.html">Contact Support</a>
              </div>
            </div>
            <div>
              <div class="hv-micro-label" style="margin-bottom:10px;">Governance &amp; Legal</div>
              <div style="display:flex; flex-direction:column; gap:7px; font-size:13px; color:var(--text-secondary);">
                <a href="/terms.html">Terms &amp; Conditions</a>
                <a href="/privacy.html">Privacy Policy</a>
                <a href="/risk-disclaimer.html">Risk Disclaimer</a>
                <a href="/admin-login.html" style="color:var(--text-muted);">Admin Portal</a>
              </div>
            </div>
          </div>

          <div style="border-top:1px solid var(--border-subtle); padding-top:20px; display:flex; justify-content:space-between; flex-wrap:wrap; gap:12px; font-size:12px; color:var(--text-muted);">
            <span>&copy; ${new Date().getFullYear()} HARSHVIK GROUP. All rights reserved.</span>
            <span>Educational &amp; structural market analysis only. Trading involves substantial risk of loss.</span>
          </div>
        </div>
      </footer>
    `;
  }
})();
