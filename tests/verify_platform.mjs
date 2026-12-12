/**
 * HARSHVIK AI - Automated Platform & Math Verification Suite
 * Run with: node tests/verify_platform.mjs
 */

import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const root = process.cwd();
const calc = require(path.join(root, 'assets/js/calculators.js'));

let passed = 0;
function check(name, fn) {
  fn();
  passed++;
  console.log(`  [PASS] ${name}`);
}

console.log('1. Verifying Validated Trading Calculators...');
check('Position Size Calculator', () => {
  const res = calc.positionSize({ accountBalance: 100000, riskPercent: 1, entryPrice: 1.0850, stopLoss: 1.0800 });
  assert.equal(res.monetaryRisk, 1000);
  assert.equal(res.stopLossPips, 50);
  assert.equal(res.lotSize, 2);
});
check('Risk/Reward Calculator', () => {
  const res = calc.riskReward({ entryPrice: 2400, stopLoss: 2390, takeProfit: 2430 });
  assert.equal(res.rrRatio, 3);
  assert.equal(res.breakevenWinRatePct, 25);
});
check('Profit/Loss Calculator (SHORT)', () => {
  const res = calc.profitLoss({ direction: 'SHORT', entryPrice: 100, exitPrice: 90, units: 10 });
  assert.equal(res.pnl, 100);
  assert.equal(res.roiPct, 10);
});
check('Pip & Margin Calculators', () => {
  const p = calc.pipCalculator({ lotSize: 1, pipSize: 0.0001, contractSize: 100000 });
  assert.equal(p.pipValueAccount, 10);
  const m = calc.marginCalculator({ lotSize: 1, contractSize: 100000, assetPrice: 1.1, leverage: 100 });
  assert.equal(m.requiredMargin, 1100);
});
check('Compound Interest Calculator', () => {
  const c = calc.compoundInterest({ principal: 10000, monthlyReturnPct: 10, months: 2 });
  assert.equal(c.finalBalance, 12100);
  assert.equal(c.totalProfit, 2100);
});
check('Drawdown & Daily Risk Calculators', () => {
  const d = calc.drawdownCalculator({ peakEquity: 100000, currentEquity: 80000 });
  assert.equal(d.drawdownPct, 20);
  assert.equal(d.requiredRecoveryPct, 25);
  const dr = calc.dailyRiskCalculator({ accountBalance: 100000, maxDailyLossPct: 3, riskPerTradePct: 1 });
  assert.equal(dr.maxDailyLossAmount, 3000);
  assert.equal(dr.maxConsecutiveLossesAllowed, 3);
});
check('Invalid calculator inputs throw errors', () => {
  assert.throws(() => calc.positionSize({ accountBalance: 1000, riskPercent: 1, entryPrice: 100, stopLoss: 100 }));
});

console.log('\n2. Verifying Required Project Files & Assets...');
const requiredFiles = [
  '.htaccess', '.env.example', 'config/config.php',
  'database/schema.sql', 'database/seed.sql', 'database/install.php',
  'core/Database.php', 'core/Response.php', 'core/Security.php', 'core/AuditLogger.php', 'core/Auth.php', 'core/EntitlementService.php',
  'services/SmsOtpService.php', 'services/GoogleOAuthService.php', 'services/RazorpayService.php', 'services/OpenAIService.php', 'services/MarketDataService.php',
  'api/index.php', 'api/routes_auth.php', 'api/routes_billing.php', 'api/routes_ai.php', 'api/routes_trading.php', 'api/routes_admin.php',
  'assets/css/theme.css', 'assets/js/api.js', 'assets/js/calculators.js', 'assets/js/annotator.js', 'assets/js/public-shell.js', 'assets/js/dashboard.js', 'assets/js/admin.js',
  'assets/images/hero-terminal.jpg', 'assets/images/ai-vision-scan.jpg', 'assets/images/smc-architecture.jpg',
  'index.html', 'about.html', 'ai-analysis.html', 'features.html', 'tools.html', 'pricing.html', 'how-it-works.html',
  'contact.html', 'faq.html', 'login.html', 'register.html', 'admin-login.html', 'terms.html', 'privacy.html', 'risk-disclaimer.html',
  'dashboard/index.html', 'admin/index.html',
];

for (const rel of requiredFiles) {
  check(`Exists & non-empty: ${rel}`, () => {
    const full = path.join(root, rel);
    assert.ok(fs.existsSync(full), `Missing file: ${rel}`);
    const stat = fs.statSync(full);
    assert.ok(stat.size > 50, `File too small: ${rel}`);
  });
}

console.log('\n3. Verifying HTML Links & PHP Header Integrity...');
const htmlFiles = requiredFiles.filter(f => f.endsWith('.html'));
for (const hf of htmlFiles) {
  check(`Links & responsive meta valid in ${hf}`, () => {
    const content = fs.readFileSync(path.join(root, hf), 'utf8');
    assert.ok(content.includes('name="viewport"'), `Missing viewport meta in ${hf}`);
    const hrefMatches = [...content.matchAll(/href="(\/[^"#?]+)"/g)];
    for (const m of hrefMatches) {
      let target = m[1].slice(1);
      if (target.endsWith('/')) target += 'index.html';
      assert.ok(fs.existsSync(path.join(root, target)), `Broken link /${target} in ${hf}`);
    }
  });
}

const phpFiles = requiredFiles.filter(f => f.endsWith('.php'));
for (const pf of phpFiles) {
  check(`PHP opening tag & strict_types in ${pf}`, () => {
    const src = fs.readFileSync(path.join(root, pf), 'utf8');
    assert.ok(src.startsWith('<?php'), `Missing <?php in ${pf}`);
    assert.ok(src.includes('declare(strict_types=1);'), `Missing strict_types in ${pf}`);
  });
}

console.log(`\nALL ${passed} VERIFICATION CHECKS PASSED.`);
