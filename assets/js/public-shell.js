/**
 * HARSHVIK AI - Public Website Shared Navigation & Footer
 */

(function () {
  const path = window.location.pathname.split('/').pop() || 'index.html';
  const navItems = [
    { href: '/index.html', label: 'Home' },
    { href: '/ai-analysis.html', label: 'AI Analysis' },
    { href: '/features.html', label: 'Features' },
    { href: '/tools.html', label: 'Trading Tools' },
    { href: '/pricing.html', label: 'Pricing' },
    { href: '/how-it-works.html', label: 'How It Works' },
    { href: '/about.html', label: 'About' },
    { href: '/faq.html', label: 'FAQ' },
    { href: '/contact.html', label: 'Contact' },
  ];

  const headerTarget = document.getElementById('hv-public-header');
  if (headerTarget) {
    headerTarget.innerHTML = `
      <header class="hv-topbar">
        <a href="/index.html" class="hv-brand">
          <span class="hv-brand-mark">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#ffffff" stroke-width="2.4">
              <path d="M4 18V6M4 12h8M12 6v12M16 14l4-8 4 8" />
            </svg>
          </span>
          <span>HARSHVIK AI</span>
        </a>

        <nav id="hv-pub-nav" class="hv-nav-links">
          ${navItems.map(item => {
            const active = ('/' + path) === item.href || (path === '' && item.href === '/index.html');
            return `<a href="${item.href}" class="hv-nav-link ${active ? 'active' : ''}">${item.label}</a>`;
          }).join('')}
        </nav>

        <div class="hv-topbar-actions">
          <a href="/login.html" id="hv-nav-login" class="btn btn-secondary btn-sm">Login</a>
          <a href="/register.html" id="hv-nav-cta" class="btn btn-primary btn-sm">Start Free</a>
          <button type="button" class="btn btn-secondary btn-sm hv-mobile-toggle" onclick="document.getElementById('hv-pub-nav').classList.toggle('mobile-open')">Menu</button>
        </div>
      </header>
    `;

    // Update topbar dynamically if already signed in
    fetch('/api/auth/me', { credentials: 'same-origin' })
      .then(r => r.json())
      .then(res => {
        if (res && res.success && res.data && res.data.authenticated) {
          const loginBtn = document.getElementById('hv-nav-login');
          const ctaBtn = document.getElementById('hv-nav-cta');
          if (loginBtn) {
            loginBtn.textContent = res.data.is_admin ? 'Admin Center' : 'Dashboard';
            loginBtn.href = res.data.is_admin ? '/admin/' : '/dashboard/';
          }
          if (ctaBtn) {
            ctaBtn.textContent = 'Launch Analyzer';
            ctaBtn.href = '/dashboard/#analyzer';
          }
        }
      })
      .catch(() => {});
  }

  const footerTarget = document.getElementById('hv-public-footer');
  if (footerTarget) {
    footerTarget.innerHTML = `
      <footer style="border-top:1px solid var(--border-subtle); background:var(--bg-canvas); padding:48px 0 32px; margin-top:64px;">
        <div class="hv-container">
          <div class="hv-grid-4" style="gap:28px; margin-bottom:36px;">
            <div>
              <div class="hv-brand" style="margin-bottom:10px;">HARSHVIK AI</div>
              <p style="color:var(--text-muted); font-size:13px; margin:0 0 12px;">
                Understand the Market. Analyze the Structure. Trade with Intelligence.
              </p>
              <span class="hv-badge">SMC / ICT Vision Engine</span>
            </div>
            <div>
              <div class="hv-micro-label" style="margin-bottom:10px;">Platform</div>
              <div style="display:flex; flex-direction:column; gap:7px; font-size:13px; color:var(--text-secondary);">
                <a href="/ai-analysis.html">AI Trading Analysis</a>
                <a href="/features.html">Features & Concepts</a>
                <a href="/tools.html">Trading Tools</a>
                <a href="/pricing.html">Pricing & Plans</a>
              </div>
            </div>
            <div>
              <div class="hv-micro-label" style="margin-bottom:10px;">Company</div>
              <div style="display:flex; flex-direction:column; gap:7px; font-size:13px; color:var(--text-secondary);">
                <a href="/about.html">About HARSHVIK AI</a>
                <a href="/how-it-works.html">How It Works</a>
                <a href="/faq.html">FAQ</a>
                <a href="/contact.html">Contact Support</a>
              </div>
            </div>
            <div>
              <div class="hv-micro-label" style="margin-bottom:10px;">Compliance & Access</div>
              <div style="display:flex; flex-direction:column; gap:7px; font-size:13px; color:var(--text-secondary);">
                <a href="/terms.html">Terms & Conditions</a>
                <a href="/privacy.html">Privacy Policy</a>
                <a href="/risk-disclaimer.html">Risk Disclaimer</a>
                <a href="/admin-login.html" style="color:var(--text-muted);">Admin Portal</a>
              </div>
            </div>
          </div>

          <div style="border-top:1px solid var(--border-subtle); padding-top:20px; display:flex; justify-content:space-between; flex-wrap:wrap; gap:12px; font-size:12px; color:var(--text-muted);">
            <span>© ${new Date().getFullYear()} HARSHVIK AI. All rights reserved.</span>
            <span>Educational & structural market analysis only. Trading involves substantial risk of loss.</span>
          </div>
        </div>
      </footer>
    `;
  }
})();
