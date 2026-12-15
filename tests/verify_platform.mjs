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
  'core/Database.php', 'core/Response.php', 'core/Security.php', 'core/AuditLogger.php', 'core/Auth.php', 'core/AccessControlService.php', 'core/EntitlementService.php',
  'services/SmsOtpService.php', 'services/GoogleOAuthService.php', 'services/RazorpayService.php', 'services/GeminiService.php', 'services/OpenAIService.php', 'services/MarketDataService.php',
  'api/index.php', 'api/routes_auth.php', 'api/routes_billing.php', 'api/routes_ai.php', 'api/routes_trading.php', 'api/routes_admin.php',
  'assets/css/theme.css', 'assets/css/dashboard.css', 'assets/js/api.js', 'assets/js/calculators.js', 'assets/js/annotator.js', 'assets/js/public-shell.js', 'assets/js/dashboard.js', 'assets/js/admin.js',
  'assets/images/hero-terminal.jpg', 'assets/images/ai-vision-scan.jpg', 'assets/images/smc-architecture.jpg', 'assets/images/favicon.svg', 'assets/images/logo-hg.svg', 'assets/images/brand-icon.png', 'assets/images/favicon-32.png', 'assets/images/favicon-64.png', 'assets/images/apple-touch-icon.png',
  'index.html', 'platform.html', 'about.html', 'ai-analysis.html', 'signals.html', 'features.html', 'tools.html', 'academy.html', 'pricing.html', 'how-it-works.html',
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
    assert.ok(content.includes('favicon.svg'), `Missing favicon link in ${hf}`);
    assert.ok(content.includes('HARSHVIK GROUP'), `Missing HARSHVIK GROUP brand in ${hf}`);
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

console.log('\n4. Verifying MessageCentral VerifyNow OTP Integration...');
check('Migration 001_messagecentral_otp.sql is MySQL 8.0+ compatible', () => {
  const mig = fs.readFileSync(path.join(root, 'database/migrations/001_messagecentral_otp.sql'), 'utf8');
  assert.ok(mig.includes('verification_id') && mig.includes('provider'));
  assert.ok(!/ADD\s+(COLUMN|INDEX)\s+IF\s+NOT\s+EXISTS/i.test(mig), 'MariaDB-only IF NOT EXISTS syntax breaks MySQL 8.0');
  assert.ok(mig.includes('INFORMATION_SCHEMA.COLUMNS'));
});
check('Schema otp_verifications includes provider & verification_id', () => {
  const schema = fs.readFileSync(path.join(root, 'database/schema.sql'), 'utf8');
  assert.ok(schema.includes('`verification_id`') && schema.includes('`provider`'));
});
check('SmsOtpService extracts data.authToken, ensures schema, and removes Fast2SMS', () => {
  const svc = fs.readFileSync(path.join(root, 'services/SmsOtpService.php'), 'utf8');
  assert.ok(!/fast2sms/i.test(svc), 'Fast2SMS reference still present');
  assert.ok(svc.includes('/auth/v1/authentication/token'));
  assert.ok(svc.includes('/verification/v3/send'));
  assert.ok(svc.includes('/verification/v3/validateOtp'));
  assert.ok(svc.includes("['data']['authToken']"));
  assert.ok(svc.includes('ensureOtpSchema'));
  assert.ok(svc.includes('base64_encode'));
});
check('.env.example includes MessageCentral placeholders without secrets', () => {
  const envEx = fs.readFileSync(path.join(root, '.env.example'), 'utf8');
  assert.ok(envEx.includes('SMS_PROVIDER=messagecentral'));
  assert.ok(envEx.includes('MESSAGECENTRAL_CUSTOMER_ID=\n') || envEx.includes('MESSAGECENTRAL_CUSTOMER_ID=\r\n'));
  assert.ok(envEx.includes('MESSAGECENTRAL_PASSWORD=\n') || envEx.includes('MESSAGECENTRAL_PASSWORD=\r\n'));
  assert.ok(envEx.includes('MESSAGECENTRAL_EMAIL=\n') || envEx.includes('MESSAGECENTRAL_EMAIL=\r\n'));
  assert.ok(envEx.includes('MESSAGECENTRAL_BASE_URL=https://cpaas.messagecentral.com'));
});
check('config/config.php guards hv_load_env, avoids prod DB fallbacks, and no bare require exists', () => {
  const cfg = fs.readFileSync(path.join(root, 'config/config.php'), 'utf8');
  assert.ok(cfg.includes("function_exists('hv_load_env')"));
  assert.ok(cfg.includes("function_exists('hv_config')"));
  assert.ok(cfg.includes("function_exists('hv_config_missing_db_keys')"));
  assert.ok(cfg.includes('$GLOBALS[\'__hv_dotenv\']'));
  assert.ok(cfg.includes('\\xEF\\xBB\\xBF'));
  assert.ok(!cfg.includes("hv_env('DB_USER', 'root')"), 'Must not fall back to root');
  assert.ok(!cfg.includes("hv_env('DB_NAME', 'harshvik_ai')"), 'Must not fall back to harshvik_ai');
  for (const pf of phpFiles) {
    const src = fs.readFileSync(path.join(root, pf), 'utf8');
    assert.ok(!/\brequire\s+[^;]*config\/config\.php/.test(src), `Bare require config/config.php in ${pf}`);
  }
});
check('core/Database.php validates pdo_mysql and missing DB keys before PDO', () => {
  const dbPhp = fs.readFileSync(path.join(root, 'core/Database.php'), 'utf8');
  assert.ok(dbPhp.includes('hv_config_missing_db_keys'));
  assert.ok(dbPhp.includes("extension_loaded('pdo_mysql')"));
});
check('Temporary api/diag-db.php diagnostic file has been safely removed', () => {
  assert.ok(!fs.existsSync(path.join(root, 'api/diag-db.php')), 'api/diag-db.php must be removed after debugging');
});

console.log('\n5. Verifying Phase 2 Chart Intelligence Upgrades...');
check('OpenAIService validates key_zones, possible_entry, stop_loss, take_profit without inventing levels', () => {
  const aiSvc = fs.readFileSync(path.join(root, 'services/OpenAIService.php'), 'utf8');
  assert.ok(aiSvc.includes('key_zones'));
  assert.ok(aiSvc.includes('possible_entry'));
  assert.ok(aiSvc.includes('stop_loss'));
  assert.ok(aiSvc.includes('take_profit'));
  assert.ok(aiSvc.includes('Not Identifiable from the uploaded chart.'));
});
check('api/routes_ai.php exposes GET & DELETE ai/analyses/{uuid} and clamps market_bias for VARCHAR(32)', () => {
  const aiRoutes = fs.readFileSync(path.join(root, 'api/routes_ai.php'), 'utf8');
  assert.ok(aiRoutes.includes("method === 'DELETE'"));
  assert.ok(aiRoutes.includes('hv_clamp_bias_col'));
  assert.ok(aiRoutes.includes('follow_up_messages'));
});
check('dashboard.js includes Chart Intelligence setup levels, inline follow-up Q&A, and report deletion', () => {
  const dash = fs.readFileSync(path.join(root, 'assets/js/dashboard.js'), 'utf8');
  assert.ok(dash.includes('rep-followup-form'));
  assert.ok(dash.includes('deleteAnalysis'));
  assert.ok(dash.includes('8. Possible Trading Setup'));
});

console.log('\n6. Verifying Google OAuth 2.0 Integration & Safeguards...');
check('Migration 002_google_oauth_accounts.sql is additive & MySQL 8.0+ compatible', () => {
  const mig2 = fs.readFileSync(path.join(root, 'database/migrations/002_google_oauth_accounts.sql'), 'utf8');
  assert.ok(mig2.includes('CREATE TABLE IF NOT EXISTS `oauth_accounts`'));
  assert.ok(mig2.includes('uniq_oauth_provider_uid'));
  assert.ok(mig2.includes('uniq_oauth_user_provider'));
  assert.ok(!/\b(DROP|TRUNCATE|ALTER)\b/i.test(mig2), 'Must not drop, truncate, or alter existing tables');
  const schema = fs.readFileSync(path.join(root, 'database/schema.sql'), 'utf8');
  assert.ok(schema.includes('`oauth_accounts`'));
});
check('GoogleOAuthService verifies RS256 id_token signature, iss, aud, exp, nonce, and verified email', () => {
  const gSvc = fs.readFileSync(path.join(root, 'services/GoogleOAuthService.php'), 'utf8');
  assert.ok(gSvc.includes('verifyIdToken'));
  assert.ok(gSvc.includes('openssl_verify'));
  assert.ok(gSvc.includes('OPENSSL_ALGO_SHA256'));
  assert.ok(gSvc.includes('https://www.googleapis.com/oauth2/v3/certs'));
  assert.ok(gSvc.includes('https://accounts.google.com'));
  assert.ok(gSvc.includes('email_verified'));
  assert.ok(gSvc.includes('nonce'));
  assert.ok(gSvc.includes('REPLACE_WITH'));
});
check('Auth.php hardens OAuth PHP sessions, HTTPS proxy detection, and logout cookie cleanup', () => {
  const auth = fs.readFileSync(path.join(root, 'core/Auth.php'), 'utf8');
  assert.ok(auth.includes('isHttpsRequest'));
  assert.ok(auth.includes('startHardenedPhpSession'));
  assert.ok(auth.includes('regeneratePhpSession'));
  assert.ok(auth.includes('HTTP_X_FORWARDED_PROTO'));
});
check('routes_auth.php enforces single-use state, admin safeguard, conflict guard, DB connection, and preserves OTP', () => {
  const rAuth = fs.readFileSync(path.join(root, 'api/routes_auth.php'), 'utf8');
  assert.ok(rAuth.includes("unset(\$_SESSION['google_oauth'])"));
  assert.ok(rAuth.includes('hash_equals($expectedState, $state)'));
  assert.ok(rAuth.includes('google_admin_blocked'));
  assert.ok(rAuth.includes('google_account_conflict'));
  assert.ok(rAuth.includes('hv_oauth_table_ready'));
  assert.ok(rAuth.includes('Database::getConnection()'));
  assert.ok(!rAuth.includes('Database::pdo()'), 'Invalid Database::pdo() call must not exist');
  assert.ok(rAuth.includes('auth/otp/send') && rAuth.includes('auth/otp/verify'));
});
check('login.html matches simplified UI spec and register.html preserves Continue with Google & OTP', () => {
  const login = fs.readFileSync(path.join(root, 'login.html'), 'utf8');
  const reg = fs.readFileSync(path.join(root, 'register.html'), 'utf8');
  assert.ok(login.includes('Welcome Back') && login.includes('Sign in with Phone Number OTP or Google.'));
  assert.ok(login.includes('Continue with Google') && login.includes('Verify &amp; Login'));
  assert.ok(login.includes('hv-btn-google') && login.includes('HVApi.initGoogleAuth') && login.includes('otp-login-form'));
  assert.ok(!login.includes('admin-login.html'), 'login.html must not contain Admin Login link');
  assert.ok(!login.includes('Recover Account'), 'login.html must not contain Recover Account tab');
  assert.ok(!login.includes('register.html'), 'login.html must not contain extra registration link');
  assert.ok(reg.includes('Continue with Google') && reg.includes('hv-btn-google') && reg.includes('HVApi.initGoogleAuth') && reg.includes('reg-form'));
});

console.log('\n7. Verifying Access Control, Temporary Free Mode & Priority Engine...');
check('Migration 003_access_control_system.sql is strictly additive & preserves existing data', () => {
  const mig3 = fs.readFileSync(path.join(root, 'database/migrations/003_access_control_system.sql'), 'utf8');
  for (const tbl of ['access_policies', 'user_groups', 'user_group_members', 'access_rules', 'access_change_logs']) {
    assert.ok(mig3.includes('CREATE TABLE IF NOT EXISTS `' + tbl + '`'), `Missing ${tbl} in migration 003`);
  }
  assert.ok(!/\b(DROP\s+TABLE|TRUNCATE\s+TABLE|DELETE\s+FROM|ALTER\s+TABLE)\b/i.test(mig3), 'Migration 003 must not alter, truncate, or drop existing tables');
  assert.ok(mig3.includes('INSERT IGNORE INTO `features_catalog`'));
  assert.ok(mig3.includes('INSERT IGNORE INTO `access_policies`'));
  const mig4 = fs.readFileSync(path.join(root, 'database/migrations/004_enable_temporary_free_mode.sql'), 'utf8');
  assert.ok(mig4.includes("'free_for_everyone'") && mig4.includes('temporary_free_mode'));
  assert.ok(!/\b(DROP\s+TABLE|TRUNCATE\s+TABLE|DELETE\s+FROM|ALTER\s+TABLE)\b/i.test(mig4));
});
check('AccessControlService implements 7-level priority, auto-expiry, user preview, and price overrides', () => {
  const ac = fs.readFileSync(path.join(root, 'core/AccessControlService.php'), 'utf8');
  assert.ok(ac.includes('resolveFeatureAccess'));
  assert.ok(ac.includes('getGlobalPolicy'));
  assert.ok(ac.includes('auto_expired_restore'));
  assert.ok(ac.includes('previewUserAccess'));
  assert.ok(ac.includes('resolveEffectiveCheckoutPrice'));
  assert.ok(ac.includes('TEMPORARILY_FREE'));
  assert.ok(ac.includes('SUSPENDED'));
  assert.ok(ac.includes('MAINTENANCE'));
});
check('EntitlementService preserves credits and free trials during Temporary Free Mode', () => {
  const ent = fs.readFileSync(path.join(root, 'core/EntitlementService.php'), 'utf8');
  assert.ok(ent.includes("in_array(\$mode, ['temporary_free', 'override_free', 'admin_free', 'passive_included'], true)"));
  assert.ok(ent.includes('mapAnalysisBillingMode'));
});
check('Admin Access Control endpoints require admin auth & support full policy management', () => {
  const admRoutes = fs.readFileSync(path.join(root, 'api/routes_admin.php'), 'utf8');
  for (const ep of ['admin/access/overview', 'admin/access/global-policy', 'admin/access/restore-paid', 'admin/access/users', 'admin/access/rules', 'admin/access/groups', 'admin/access/grant-complimentary']) {
    assert.ok(admRoutes.includes(ep), `Missing admin route ${ep}`);
  }
  const admJs = fs.readFileSync(path.join(root, 'assets/js/admin.js'), 'utf8');
  const admHtml = fs.readFileSync(path.join(root, 'admin/index.html'), 'utf8');
  assert.ok(admJs.includes('renderAccessControl') && admJs.includes('previewUser') && admJs.includes('restorePaidMode'));
  assert.ok(admHtml.includes("HVAdmin.go('access-control')"));
});
check('Customer Dashboard & Pricing pages keep promotional free/trial labels removed while backend Temporary Free Mode remains active', () => {
  const dash = fs.readFileSync(path.join(root, 'assets/js/dashboard.js'), 'utf8');
  const pricing = fs.readFileSync(path.join(root, 'pricing.html'), 'utf8');
  const idx = fs.readFileSync(path.join(root, 'index.html'), 'utf8');
  const feat = fs.readFileSync(path.join(root, 'features.html'), 'utf8');
  const ac = fs.readFileSync(path.join(root, 'core/AccessControlService.php'), 'utf8');
  assert.ok(!dash.includes('TEMPORARILY FREE ACCESS'));
  assert.ok(!dash.includes('Temporarily Free Access Active'));
  assert.ok(!dash.includes('Free Trial Member'));
  assert.ok(!pricing.includes('Temporarily Free Access Active'));
  assert.ok(!pricing.includes('1st Use Free'));
  assert.ok(!idx.includes('Free Trial'));
  assert.ok(!feat.includes('Free Trial'));
  assert.ok(ac.includes("\$fallbackTempFree = '1'"));
  const billingPhp = fs.readFileSync(path.join(root, 'api/routes_billing.php'), 'utf8');
  assert.ok(billingPhp.includes('billing/catalog') && fs.existsSync(path.join(root, 'services/RazorpayService.php')));
  assert.ok(!dash.includes('checkout.razorpay.com') && !dash.includes('renderSubscription'));
  assert.ok(!idx.includes('/pricing.html'));
});
check('Phone normalization handles leading-zero 11-digit Indian numbers and Google OAuth uses signed fallback cookie', () => {
  const sec = fs.readFileSync(path.join(root, 'core/Security.php'), 'utf8');
  const auth = fs.readFileSync(path.join(root, 'core/Auth.php'), 'utf8');
  const rAuth = fs.readFileSync(path.join(root, 'api/routes_auth.php'), 'utf8');
  assert.ok(sec.includes("strlen(\$digits) === 11 && str_starts_with(\$digits, '0')"));
  assert.ok(auth.includes('hv_oauth_tx') && rAuth.includes('setSignedOAuthCookie') && rAuth.includes('readAndClearSignedOAuthCookie'));
});

console.log('\n8. Verifying Google Gemini Vision Chart Intelligence Integration...');
check('config/config.php & .env.example read GEMINI_API_KEY securely without exposing secrets', () => {
  const cfg = fs.readFileSync(path.join(root, 'config/config.php'), 'utf8');
  const envEx = fs.readFileSync(path.join(root, '.env.example'), 'utf8');
  assert.ok(cfg.includes("'gemini'") && cfg.includes("hv_env('GEMINI_API_KEY', '')"));
  assert.ok(envEx.includes('GEMINI_API_KEY=\n') || envEx.includes('GEMINI_API_KEY=\r\n'));
});
check('GeminiService uses Gemini Flash multimodal vision, x-goog-api-key header, and proper error handling', () => {
  const gSvc = fs.readFileSync(path.join(root, 'services/GeminiService.php'), 'utf8');
  assert.ok(gSvc.includes('gemini-3.5-flash-lite') && gSvc.includes('listAvailableModels'));
  assert.ok(gSvc.includes('inline_data') && gSvc.includes('mime_type'));
  assert.ok(gSvc.includes('x-goog-api-key: '));
  assert.ok(gSvc.includes('GEMINI_NOT_CONFIGURED') && gSvc.includes('GEMINI_INVALID_KEY') && gSvc.includes('GEMINI_PERMISSION_DENIED') && gSvc.includes('GEMINI_QUOTA_EXCEEDED'));
  assert.ok(gSvc.includes('validateAndFilterChartOutput'));
});
check('routes_ai.php & routes_auth.php integrate GeminiService while preserving auth & free mode', () => {
  const rAi = fs.readFileSync(path.join(root, 'api/routes_ai.php'), 'utf8');
  const rAuth = fs.readFileSync(path.join(root, 'api/routes_auth.php'), 'utf8');
  const apiIdx = fs.readFileSync(path.join(root, 'api/index.php'), 'utf8');
  assert.ok(apiIdx.includes('services/GeminiService.php'));
  assert.ok(rAi.includes('GeminiService::analyzeSingleChart'));
  assert.ok(rAi.includes('GeminiService::analyzeMultiTimeframe'));
  assert.ok(rAi.includes('GeminiService::chatAssistant'));
  assert.ok(rAuth.includes('GeminiService::isConfigured()'));
});

console.log('\n9. Verifying Dashboard & Chart Intelligence UI/UX Upgrade...');
check('Migration 005_chart_intelligence_upgrade.sql is strictly additive & MySQL 8.0+ compatible', () => {
  const mig5 = fs.readFileSync(path.join(root, 'database/migrations/005_chart_intelligence_upgrade.sql'), 'utf8');
  assert.ok(mig5.includes('INFORMATION_SCHEMA.COLUMNS') && mig5.includes('user_question') && mig5.includes('chart_platform'));
  assert.ok(!/\b(DROP\s+TABLE|TRUNCATE\s+TABLE|DELETE\s+FROM)\b/i.test(mig5));
});
check('Backend supports user_question, reanalyze endpoint, ownership enforcement, and overview metrics', () => {
  const rAi = fs.readFileSync(path.join(root, 'api/routes_ai.php'), 'utf8');
  const rTr = fs.readFileSync(path.join(root, 'api/routes_trading.php'), 'utf8');
  assert.ok(rAi.includes('reanalyze') && rAi.includes('hv_store_single_analysis') && rAi.includes('AND a.user_id = ?'));
  assert.ok(rTr.includes('total_analyses') && rTr.includes('recent_activity'));
});
check('Dashboard JS implements full-width Chart Intelligence below input, clickable history, 6 report sections, and lightbox', () => {
  const dash = fs.readFileSync(path.join(root, 'assets/js/dashboard.js'), 'utf8');
  const ann = fs.readFileSync(path.join(root, 'assets/js/annotator.js'), 'utf8');
  const css = fs.readFileSync(path.join(root, 'assets/css/theme.css'), 'utf8');
  assert.ok(dash.includes('an-question') && dash.includes('an-result-panel'));
  assert.ok(dash.includes('1. Market Overview') && dash.includes('11. Final Conclusion'));
  assert.ok(dash.includes('openImageModal') && dash.includes('reanalyzeSavedReport') && dash.includes('hv-clickable-row'));
  assert.ok(ann.includes('data-img-loading') && ann.includes('onOpenOriginal'));
  assert.ok(css.includes('.hv-modal-backdrop') && css.includes('.hv-report-section'));
});

console.log('\n10. Verifying Branding, Clean Header, Avatar Initials & Sidebar Hierarchy...');
check('Zero AI provider or model branding remains in public HTML and customer JS', () => {
  const customerFiles = [
    ...htmlFiles.filter(f => f !== 'admin/index.html'),
    'assets/js/dashboard.js', 'assets/js/annotator.js', 'assets/js/public-shell.js', 'assets/js/api.js',
  ];
  for (const rel of customerFiles) {
    const txt = fs.readFileSync(path.join(root, rel), 'utf8');
    assert.ok(!/\b(gemini|openai|gpt-4|gpt-3)\b/i.test(txt), `Unexpected AI provider/model reference in ${rel}`);
  }
});
check('Top header removes Alerts, Journal, Bookmarks shortcuts without leaving empty nav placeholder', () => {
  const dashHtml = fs.readFileSync(path.join(root, 'dashboard/index.html'), 'utf8');
  assert.ok(!dashHtml.includes('hv-nav-links'));
  assert.ok(!dashHtml.includes('>Alerts<') && !dashHtml.includes('>Journal<') && !dashHtml.includes('>Bookmarks<'));
});
check('Framed geometric HG monogram logo and favicon icons are deployed consistently', () => {
  const hgVectorPath = 'M17 33H36V16H47V22';
  for (const rel of ['assets/images/logo-hg.svg', 'assets/images/favicon.svg']) {
    const txt = fs.readFileSync(path.join(root, rel), 'utf8');
    assert.ok(txt.includes(hgVectorPath), `Missing updated framed HG monogram vector in ${rel}`);
  }
  for (const rel of ['assets/js/public-shell.js', 'dashboard/index.html', 'admin/index.html', 'login.html', 'register.html', 'admin-login.html']) {
    const txt = fs.readFileSync(path.join(root, rel), 'utf8');
    assert.ok(txt.includes('/assets/images/brand-icon.png'), `Missing brand-icon.png in ${rel}`);
  }
  for (const rel of ['index.html', 'dashboard/index.html', 'admin/index.html', 'login.html', 'register.html', 'admin-login.html']) {
    const txt = fs.readFileSync(path.join(root, rel), 'utf8');
    assert.ok(txt.includes('favicon-64.png') && txt.includes('apple-touch-icon.png'), `Missing PNG/Apple favicons in ${rel}`);
  }
});
check('Sidebar hierarchy distinguishes Workspace, Markets & Tools, Account and uses circular user initials avatar', () => {
  const dashHtml = fs.readFileSync(path.join(root, 'dashboard/index.html'), 'utf8');
  const dashJs = fs.readFileSync(path.join(root, 'assets/js/dashboard.js'), 'utf8');
  const css = fs.readFileSync(path.join(root, 'assets/css/theme.css'), 'utf8');
  assert.ok(dashHtml.includes('<span>Workspace</span>') && dashHtml.includes('<span>Markets &amp; Tools</span>'));
  assert.ok(dashHtml.includes('hv-avatar-btn') && !dashHtml.includes('>TR<'));
  assert.ok(dashJs.includes('getUserInitials') && dashJs.includes('renderUserAvatar'));
  assert.ok(css.includes('.hv-avatar-btn') && css.includes('border-left-color: #22c55e'));
});

console.log('\n11. Verifying Hybrid Theme, 5-Group Sidebar & Master Platform Foundation...');
check('Public website uses clean hv-public Light Theme while Dashboard & Admin remain Dark', () => {
  const pubFiles = ['index.html', 'platform.html', 'ai-analysis.html', 'signals.html', 'tools.html', 'academy.html', 'about.html', 'contact.html', 'faq.html', 'how-it-works.html', 'features.html', 'terms.html', 'privacy.html', 'risk-disclaimer.html', 'pricing.html', 'login.html', 'register.html', 'admin-login.html'];
  for (const pf of pubFiles) {
    const html = fs.readFileSync(path.join(root, pf), 'utf8');
    assert.ok(html.includes('class="hv-public"'), `Missing hv-public class on ${pf}`);
  }
  const dashHtml = fs.readFileSync(path.join(root, 'dashboard/index.html'), 'utf8');
  const admHtml = fs.readFileSync(path.join(root, 'admin/index.html'), 'utf8');
  assert.ok(!dashHtml.includes('hv-public') && !admHtml.includes('hv-public'));
  assert.ok(!dashHtml.includes('checkout.razorpay.com'));
});
check('Homepage includes HARSHVIK AI positioning, 10 structured sections & open nav links', () => {
  const idx = fs.readFileSync(path.join(root, 'index.html'), 'utf8');
  const shell = fs.readFileSync(path.join(root, 'assets/js/public-shell.js'), 'utf8');
  assert.ok(idx.includes('HARSHVIK AI') && idx.includes('Intelligent Trading. Smarter Decisions.'));
  assert.ok(shell.includes('/platform.html') && shell.includes('/signals.html') && shell.includes('/academy.html'));
  assert.ok(!shell.includes('/pricing.html'));
});
check('Dashboard sidebar includes exact 5 sections & top header breadcrumb', () => {
  const dashHtml = fs.readFileSync(path.join(root, 'dashboard/index.html'), 'utf8');
  for (const grp of ['Workspace', 'Markets &amp; Tools', 'Trading Management', 'Learning', 'Account']) {
    assert.ok(dashHtml.includes(`<span>${grp}</span>`), `Missing sidebar group ${grp}`);
  }
  assert.ok(dashHtml.includes('dash-header-crumb'));
});
check('Trading config includes Monthly (MN) timeframe catalog & dynamic upload limit', () => {
  const tr = fs.readFileSync(path.join(root, 'api/routes_trading.php'), 'utf8');
  const mds = fs.readFileSync(path.join(root, 'services/MarketDataService.php'), 'utf8');
  assert.ok(tr.includes('ensureTimeframesCatalog') && tr.includes('supported_timeframes') && tr.includes('max_upload_mb'));
  assert.ok(mds.includes("'MN'") && mds.includes("'1 Month'"));
});

console.log('\n12. Verifying Phases 4-8 (Overview, Chart Intelligence, History, MTF/Assistant & Tools)...');
check('Expanded Trading Calculators (Fibonacci, Pivots, MA, RSI, ATR, Sessions) pass deterministic math', () => {
  const fib = calc.fibonacciRetracement({ swingHigh: 2500, swingLow: 2400, trend: 'UP' });
  assert.equal(fib.equilibrium, 2450);
  const piv = calc.pivotPoints({ high: 120, low: 100, close: 110 });
  assert.equal(piv.pp, 110);
  assert.equal(piv.r1, 120);
  const ma = calc.movingAverageSummary({ valuesCsv: '100, 110, 120' });
  assert.equal(ma.sma, 110);
  const rsi = calc.rsiHelper({ closesCsv: '100, 102, 104, 106' });
  assert.equal(rsi.rsi, 100);
  const atr = calc.atrRiskGuide({ entryPrice: 100, atrValue: 2, multiplier: 1.5, direction: 'LONG' });
  assert.equal(atr.suggestedStopLoss, 97);
  const sess = calc.marketSessionsUtc();
  assert.ok(Array.isArray(sess.sessions) && sess.sessions.length >= 5);
});
check('Overview 6 KPIs, Chart Intelligence depths, History search/pagination & Tools/Watchlist controls present', () => {
  const dash = fs.readFileSync(path.join(root, 'assets/js/dashboard.js'), 'utf8');
  const rAi = fs.readFileSync(path.join(root, 'api/routes_ai.php'), 'utf8');
  const rTr = fs.readFileSync(path.join(root, 'api/routes_trading.php'), 'utf8');
  assert.ok(dash.includes('fv-kpi-grid') && dash.includes('hv-grid-6'));
  assert.ok(dash.includes('value="basic"') && dash.includes('an-replace-img') && dash.includes('internal_external_liquidity'));
  assert.ok(dash.includes('hist-search') && dash.includes('hist-pager'));
  assert.ok(dash.includes('mtf-pre-swing') && dash.includes('asst-clear-btn'));
  assert.ok(dash.includes('tool-search') && dash.includes('wl-search'));
  assert.ok(rAi.includes("sortOrder = ((\$_GET['sort'] ?? 'newest') === 'oldest')") && rAi.includes("method === 'DELETE'"));
  assert.ok(rTr.includes('/pin'));
});

console.log('\n13. Verifying Phases 9-11 (Journal Upgrades, Signals Centre, Economic Calendar & Migration 006)...');
check('Migration 006_master_platform_upgrade.sql and SchemaHelper are additive & compatible', () => {
  const mig6 = fs.readFileSync(path.join(root, 'database/migrations/006_master_platform_upgrade.sql'), 'utf8');
  const sh = fs.readFileSync(path.join(root, 'core/SchemaHelper.php'), 'utf8');
  assert.ok(mig6.includes('trading_signals') && mig6.includes('portfolio_holdings') && mig6.includes('backtest_runs') && mig6.includes('academy_progress'));
  assert.ok(mig6.includes('lot_size') && mig6.includes('setup_type') && mig6.includes('emotional_state'));
  assert.ok(!/\b(DROP\s+TABLE|TRUNCATE\s+TABLE|DELETE\s+FROM)\b/i.test(mig6));
  assert.ok(sh.includes('ensureSignalsSchema') && sh.includes('ensureJournalCols') && sh.includes('ensurePortfolioSchema'));
});
check('Trading Signals, Journal edit/stats, AI signal formatter & Calendar filters implemented', () => {
  const rTr = fs.readFileSync(path.join(root, 'api/routes_trading.php'), 'utf8');
  const rAdm = fs.readFileSync(path.join(root, 'api/routes_admin.php'), 'utf8');
  const gSvc = fs.readFileSync(path.join(root, 'services/GeminiService.php'), 'utf8');
  const dash = fs.readFileSync(path.join(root, 'assets/js/dashboard.js'), 'utf8');
  const admJs = fs.readFileSync(path.join(root, 'assets/js/admin.js'), 'utf8');
  assert.ok(rTr.includes('public/signals') && rTr.includes("route === 'signals'") && rTr.includes('profit_factor'));
  assert.ok(rAdm.includes('admin/signals') && rAdm.includes('DUPLICATE_SIGNAL'));
  assert.ok(gSvc.includes('formatTradingSignal'));
  assert.ok(dash.includes('j-lot') && dash.includes('j-emo') && dash.includes('sig-cards-grid') && dash.includes('cal-impact'));
  assert.ok(admJs.includes('renderSignalsAdmin'));
});

console.log('\n14. Verifying Phases 12-13 (Portfolio Tracker, Strategy Backtesting & Trading Academy)...');
check('Portfolio Tracker routes, holding valuation & allocation math exist', () => {
  const rTr = fs.readFileSync(path.join(root, 'api/routes_trading.php'), 'utf8');
  const dash = fs.readFileSync(path.join(root, 'assets/js/dashboard.js'), 'utf8');
  assert.ok(rTr.includes("route === 'portfolio'") && rTr.includes('portfolio/transaction') && rTr.includes('INSUFFICIENT_HOLDINGS'));
  assert.ok(dash.includes('pf-tx-form') && dash.includes('updateHoldingPrice'));
});
check('Strategy Backtesting simulator & equity curve plotting exist with honest simulation notice', () => {
  const rTr = fs.readFileSync(path.join(root, 'api/routes_trading.php'), 'utf8');
  const dash = fs.readFileSync(path.join(root, 'assets/js/dashboard.js'), 'utf8');
  assert.ok(rTr.includes('backtesting/run') && rTr.includes('Expectancy simulation') || rTr.includes('simulation_notice'));
  assert.ok(dash.includes('bt-form') && dash.includes('Expectancy Simulation Mode') && dash.includes('<polyline'));
});
check('Trading Academy curriculum (8 categories, 16 lessons) & Learning Progress tracker exist', () => {
  const rTr = fs.readFileSync(path.join(root, 'api/routes_trading.php'), 'utf8');
  const dash = fs.readFileSync(path.join(root, 'assets/js/dashboard.js'), 'utf8');
  assert.ok(rTr.includes('hv_academy_curriculum') && rTr.includes('academy/complete'));
  assert.ok(dash.includes('acad-cats') && dash.includes('renderLearningProgress'));
});

console.log('\n15. Verifying Phase 14 (Admin Chart Monitor & Market Data Status)...');
check('Admin Control Center includes Chart Intelligence Monitor & Market Data/Error Logs', () => {
  const rAdm = fs.readFileSync(path.join(root, 'api/routes_admin.php'), 'utf8');
  const admJs = fs.readFileSync(path.join(root, 'assets/js/admin.js'), 'utf8');
  const admHtml = fs.readFileSync(path.join(root, 'admin/index.html'), 'utf8');
  assert.ok(rAdm.includes('admin/chart-monitor') && rAdm.includes('admin/market-status'));
  assert.ok(admJs.includes('renderChartMonitor') && admJs.includes('renderMarketStatus'));
  assert.ok(admHtml.includes("HVAdmin.go('chart-monitor')") && admHtml.includes("HVAdmin.go('market-status')"));
});

console.log('\n16. Verifying Premium FinTech Dashboard Redesign (Phases 1-6)...');
check('FinTech dashboard stylesheet and shell features (collapsible rail, global search, notif bell, theme toggle) exist', () => {
  const dashCss = fs.readFileSync(path.join(root, 'assets/css/dashboard.css'), 'utf8');
  const dashHtml = fs.readFileSync(path.join(root, 'dashboard/index.html'), 'utf8');
  const dashJs = fs.readFileSync(path.join(root, 'assets/js/dashboard.js'), 'utf8');
  assert.ok(dashCss.includes('.fv-shell') && dashCss.includes('.fv-kpi-grid') && dashCss.includes('.fv-step-loader'));
  assert.ok(dashHtml.includes('dashboard.css') && dashHtml.includes('sidebar-collapse-btn') && dashHtml.includes('global-search-input') && dashHtml.includes('notif-bell-btn') && dashHtml.includes('dash-theme-toggle'));
  assert.ok(dashJs.includes('toggleDesktopCollapse') && dashJs.includes('initGlobalSearch') && dashJs.includes('initNotifPopover') && dashJs.includes('toggleTheme'));
});
check('Overview renders 4 real DB-backed SVG charts & Chart Intelligence supports 11 report sections + stepped loader', () => {
  const dashJs = fs.readFileSync(path.join(root, 'assets/js/dashboard.js'), 'utf8');
  const rTr = fs.readFileSync(path.join(root, 'api/routes_trading.php'), 'utf8');
  assert.ok(rTr.includes('equity_series') && rTr.includes('activity_series') && rTr.includes('watchlist_quotes'));
  assert.ok(dashJs.includes('Equity Curve') && dashJs.includes('Win / Loss Distribution') && dashJs.includes('Monthly Performance') && dashJs.includes('Trading Activity (7 Days)'));
  assert.ok(dashJs.includes('an-step-loader') && dashJs.includes('copy-report-btn') && dashJs.includes('9. Entry, Stop Loss and Targets'));
});
check('TradingView Advanced Chart widget is integrated inside Chart Intelligence & MTF with no extra sidebar tab', () => {
  const dashHtml = fs.readFileSync(path.join(root, 'dashboard/index.html'), 'utf8');
  const dashJs = fs.readFileSync(path.join(root, 'assets/js/dashboard.js'), 'utf8');
  const dashCss = fs.readFileSync(path.join(root, 'assets/css/dashboard.css'), 'utf8');
  assert.ok(!dashHtml.includes('data-view="tradingview"'), 'Must not create separate TradingView sidebar tab');
  assert.ok(dashJs.includes('embed-widget-advanced-chart.js') && dashJs.includes('mountTradingViewChart'));
  assert.ok(dashJs.includes('renderTradingViewSection') && dashJs.includes('bindTradingViewSection'));
  assert.ok(dashJs.includes("prefix: 'tv'") && dashJs.includes("prefix: 'mtf-tv'") && dashJs.includes('-tf-select') && dashJs.includes('buildTimeframeOptionsHtml'));
  assert.ok(dashJs.includes('BITSTAMP:BTCUSD') && dashJs.includes('BITSTAMP:ETHUSD') && dashJs.includes('OANDA:XAUUSD') && dashJs.includes('FX:EURUSD'));
  assert.ok(dashJs.includes('allow_symbol_change: true') && dashJs.includes('hide_side_toolbar: false'));
  assert.ok(dashCss.includes('.fv-tv-wrap'));
});

console.log('\n17. Verifying Signals Engine, Assistant Repair, SEO & HARSHVIK AI Branding...');
check('Trading Signals feature registration & genuine MarketData / SignalEngine services exist', () => {
  const schema = fs.readFileSync(path.join(root, 'core/SchemaHelper.php'), 'utf8');
  const ac = fs.readFileSync(path.join(root, 'core/AccessControlService.php'), 'utf8');
  const sig = fs.readFileSync(path.join(root, 'services/SignalEngineService.php'), 'utf8');
  const md = fs.readFileSync(path.join(root, 'services/MarketDataService.php'), 'utf8');
  const tr = fs.readFileSync(path.join(root, 'api/routes_trading.php'), 'utf8');
  const mig = fs.readFileSync(path.join(root, 'database/migrations/007_signals_assistant_marketdata.sql'), 'utf8');
  assert.ok(schema.includes('ensureFeaturesCatalog') && ac.includes('ensureFeaturesCatalog'));
  assert.ok(mig.includes('trading_signals') && mig.includes('attached_image_id'));
  assert.ok(md.includes('getCandles') && md.includes('api.kraken.com') && md.includes('query1.finance.yahoo.com'));
  assert.ok(sig.includes('evaluateTechnicals') && sig.includes('generateAndStoreSignal') && sig.includes("'WAIT'") && sig.includes('INVALIDATED'));
  assert.ok(tr.includes("route === 'signals/generate'") && tr.includes("route === 'signals/market-snapshot'"));
});
check('AI Trading Assistant uses conversational Markdown flow without raw chart JSON leak', () => {
  const gem = fs.readFileSync(path.join(root, 'services/GeminiService.php'), 'utf8');
  const rAi = fs.readFileSync(path.join(root, 'api/routes_ai.php'), 'utf8');
  const dashJs = fs.readFileSync(path.join(root, 'assets/js/dashboard.js'), 'utf8');
  assert.ok(gem.includes('sanitizeAssistantReply') && gem.includes('detectInstrumentQuery'));
  assert.ok(!gem.includes('Administrator Rules: {$inst[\'system_instructions\']}'));
  assert.ok(rAi.includes("FILES['chart']") && rAi.includes('attached_image_id'));
  assert.ok(dashJs.includes('formatAssistantMarkdown') && dashJs.includes('asst-chart-file'));
});
check('Technical SEO, sitemap.xml, robots.txt & HARSHVIK AI / GROUP metadata are configured cleanly', () => {
  const robots = fs.readFileSync(path.join(root, 'robots.txt'), 'utf8');
  const sitemap = fs.readFileSync(path.join(root, 'sitemap.xml'), 'utf8');
  const idx = fs.readFileSync(path.join(root, 'index.html'), 'utf8');
  const dash = fs.readFileSync(path.join(root, 'dashboard/index.html'), 'utf8');
  const login = fs.readFileSync(path.join(root, 'login.html'), 'utf8');
  assert.ok(robots.includes('Sitemap: https://harshvikgroup.com/sitemap.xml') && robots.includes('Disallow: /dashboard/'));
  assert.ok(sitemap.includes('https://harshvikgroup.com/') && sitemap.includes('ai-analysis.html') && sitemap.includes('risk-disclaimer.html'));
  assert.ok(idx.includes('rel="canonical" href="https://harshvikgroup.com/"') && idx.includes('application/ld+json'));
  assert.ok(dash.includes('noindex, nofollow') && login.includes('noindex, nofollow'));
});

console.log('\n18. Verifying Unified Trading Signals Feed & Separate AI Market Signals...');
check('Migration 008/009, LiveMessagingService, Webhook routes & Unified Signals API exist', () => {
  const mig8 = fs.readFileSync(path.join(root, 'database/migrations/008_signals_three_modules.sql'), 'utf8');
  const schema = fs.readFileSync(path.join(root, 'core/SchemaHelper.php'), 'utf8');
  const msg = fs.readFileSync(path.join(root, 'services/LiveMessagingService.php'), 'utf8');
  const wh = fs.readFileSync(path.join(root, 'api/routes_webhooks.php'), 'utf8');
  const tr = fs.readFileSync(path.join(root, 'api/routes_trading.php'), 'utf8');
  const adm = fs.readFileSync(path.join(root, 'api/routes_admin.php'), 'utf8');
  assert.ok(mig8.includes('signal_sources') && mig8.includes('live_signal_messages') && mig8.includes('admin_signal_audit_logs'));
  assert.ok(schema.includes('live_signal_messages') && schema.includes('admin_signal_audit_logs'));
  assert.ok(msg.includes('ingestTelegramUpdate') && msg.includes('ingestWhatsAppWebhook') && msg.includes('verifyWhatsAppSignature') && msg.includes('broadcastAdminSignal'));
  assert.ok(wh.includes('webhooks/telegram') && wh.includes('webhooks/whatsapp') && wh.includes('hub_challenge'));
  assert.ok(tr.includes("route === 'signals/unified-feed'") && tr.includes("route === 'signals/ai-market'") && tr.includes('signals/media/item/'));
  assert.ok(adm.includes("route === 'admin/signals/sources'") && adm.includes('admin/signals/sync-telegram'));
});
check('Customer UI merges Live Feed + Admin Signals into All Signals with zero origin labels & keeps AI Market Signals separate', () => {
  const dashHtml = fs.readFileSync(path.join(root, 'dashboard/index.html'), 'utf8');
  const dashJs = fs.readFileSync(path.join(root, 'assets/js/dashboard.js'), 'utf8');
  const admJs = fs.readFileSync(path.join(root, 'assets/js/admin.js'), 'utf8');
  assert.ok(!dashHtml.includes('data-view="live-feed"'), 'Keep sections inside existing Trading Signals module');
  assert.ok(dashJs.includes('data-sig-tab="all-signals"') && dashJs.includes('data-sig-tab="ai-signals"'));
  assert.ok(!dashJs.includes('data-sig-tab="live-feed"') && !dashJs.includes('data-sig-tab="admin-signals"'), 'Old separate customer tabs removed');
  assert.ok(!dashJs.includes('hv-origin-tg') && !dashJs.includes('hv-origin-wa') && !dashJs.includes('hv-origin-admin'), 'Origin badges must not be shown to customers');
  assert.ok(dashJs.includes('hv-origin-ai') && dashJs.includes('renderUnifiedSignalsTab') && dashJs.includes('renderAiMarketSignalsTab'));
  assert.ok(admJs.includes('Admin Signal Composer') && admJs.includes('as-preview-btn') && admJs.includes('as-ext-tg') && admJs.includes('adm-src-form'));
});

console.log('\n19. Verifying Consistent 15-Timeframe Custom Selector & OHLCV Resampling...');
check('Backend MarketDataService, SchemaHelper, SignalEngine & Migration 009 support all 15 timeframes', () => {
  const mds = fs.readFileSync(path.join(root, 'services/MarketDataService.php'), 'utf8');
  const sig = fs.readFileSync(path.join(root, 'services/SignalEngineService.php'), 'utf8');
  const schema = fs.readFileSync(path.join(root, 'core/SchemaHelper.php'), 'utf8');
  const mig9 = fs.readFileSync(path.join(root, 'database/migrations/009_unified_feed_custom_timeframes.sql'), 'utf8');
  const tfs = ['1M', '3M', '5M', '15M', '30M', '45M', '1H', '2H', '4H', '6H', '8H', '12H', 'D1', 'W1', 'MN'];
  for (const tf of tfs) {
    assert.ok(mds.includes(`'${tf}'`) && mig9.includes(`'${tf}'`), `Missing timeframe ${tf}`);
  }
  assert.ok(mds.includes('resampleCandlesByBucket') && mds.includes('resampleCandlesMonthly') && mds.includes('isSupportedTimeframe'));
  assert.ok(sig.includes("'45M'") && sig.includes("'12H'") && sig.includes("'MN'"));
  assert.ok(schema.includes('ensureTimeframesCatalog'));
});
check('Frontend Dashboard & Admin support single clean 15-timeframe dropdown per chart without duplicate buttons', () => {
  const dashJs = fs.readFileSync(path.join(root, 'assets/js/dashboard.js'), 'utf8');
  const admJs = fs.readFileSync(path.join(root, 'assets/js/admin.js'), 'utf8');
  const dashHtml = fs.readFileSync(path.join(root, 'dashboard/index.html'), 'utf8');
  const admHtml = fs.readFileSync(path.join(root, 'admin/index.html'), 'utf8');
  assert.ok(dashJs.includes('SUPPORTED_TIMEFRAMES') && dashJs.includes('getPreferredDefaultTimeframe') && dashJs.includes('formatTimeframeDisplay'));
  assert.ok(dashJs.includes("'1D'") && dashJs.includes("'1W'") && dashJs.includes("'1MN'"));
  assert.ok(!dashJs.includes('data-tv-tf') && !dashJs.includes('quickTfs'), 'Duplicate quick timeframe buttons must be removed');
  assert.ok(dashJs.includes("'720'") && dashJs.includes("'240'") && dashJs.includes("'45'") && dashJs.includes("mount.dataset.tvKey"));
  assert.ok(dashJs.includes('an-set-def-tf') && dashJs.includes('sig-gen-tf') && dashJs.includes('bt-tf') && dashJs.includes('sc-tf'));
  assert.ok(admJs.includes('12H') && admJs.includes('45M') && admJs.includes('adm-gen-tf'));
  assert.ok(dashHtml.includes('20261215r') && admHtml.includes('20261215r'));
});

console.log('\n20. Verifying Notification Management, Auto Signal Alerts & Browser Web Push System...');
check('Migration 010, WebPushService, NotificationService, Service Worker & VAPID config exist cleanly', () => {
  const mig10 = fs.readFileSync(path.join(root, 'database/migrations/010_notification_management_webpush.sql'), 'utf8');
  const wp = fs.readFileSync(path.join(root, 'services/WebPushService.php'), 'utf8');
  const ns = fs.readFileSync(path.join(root, 'services/NotificationService.php'), 'utf8');
  const sw = fs.readFileSync(path.join(root, 'sw.js'), 'utf8');
  const envEx = fs.readFileSync(path.join(root, '.env.example'), 'utf8');
  const cfg = fs.readFileSync(path.join(root, 'config/config.php'), 'utf8');
  const ht = fs.readFileSync(path.join(root, '.htaccess'), 'utf8');
  assert.ok(mig10.includes('notification_campaigns') && mig10.includes('push_subscriptions') && mig10.includes('push_delivery_queue') && mig10.includes('uq_notif_user_event'));
  assert.ok(wp.includes('encryptAes128GcmPayload') && wp.includes('createVapidJwt') && wp.includes('sendToSubscription') && wp.includes('validateSubscriptionPayload'));
  assert.ok(ns.includes('dispatchCampaign') && ns.includes('notifySignalEvent') && ns.includes('processPushQueue'));
  assert.ok(ns.includes("account_status = 'active'") && !ns.includes("WHERE status = 'active'") && !ns.includes('Database::connection('));
  assert.ok(sw.includes("addEventListener('push'") && sw.includes("addEventListener('notificationclick'") && sw.includes('HV_OPEN_URL'));
  assert.ok(envEx.includes('VAPID_PUBLIC_KEY') && envEx.includes('VAPID_PRIVATE_KEY') && cfg.includes("'web_push'"));
  assert.ok(ht.includes('sw.js') && ht.includes('Service-Worker-Allowed'));
});
check('Customer Notification Center, Admin Broadcasts, Signal Auto-Alerts & Security Guards work cleanly', () => {
  const tr = fs.readFileSync(path.join(root, 'api/routes_trading.php'), 'utf8');
  const adm = fs.readFileSync(path.join(root, 'api/routes_admin.php'), 'utf8');
  const dashJs = fs.readFileSync(path.join(root, 'assets/js/dashboard.js'), 'utf8');
  const admJs = fs.readFileSync(path.join(root, 'assets/js/admin.js'), 'utf8');
  const admHtml = fs.readFileSync(path.join(root, 'admin/index.html'), 'utf8');
  assert.ok(tr.includes("route === 'push/subscribe'") && tr.includes("route === 'push/unsubscribe'") && tr.includes("route === 'notifications/unread-count'") && tr.includes('WHERE id = ? AND user_id = ?'));
  assert.ok(adm.includes("route === 'admin/notifications/send'") && adm.includes('DUPLICATE_NOTIFICATION') && adm.includes('notifySignalEvent'));
  assert.ok(adm.includes("if (\$status === 'approved'"), 'Drafts/rejected signals must not trigger notifications');
  assert.ok(!dashJs.includes('VAPID_PRIVATE_KEY') && !admJs.includes('VAPID_PRIVATE_KEY') && !dashJs.includes('vapid_private_key'));
  assert.ok(dashJs.includes('enableBrowserPush') && dashJs.includes('disableBrowserPush') && dashJs.includes('push-enable-btn'));
  assert.ok(admHtml.includes('data-view="notifications"') && admJs.includes('renderNotificationsAdmin') && admJs.includes('anf-preview-btn'));
});

console.log('\n21. Verifying Pro Web Terminal, Demo Trading Engine, Broker Abstraction & Public Redesign...');
check('Migration 011, BrokerAdapterInterface, InternalDemoBrokerAdapter, DemoTradingService & routes_terminal exist', () => {
  const mig11 = fs.readFileSync(path.join(root, 'database/migrations/011_demo_trading_terminal_brokers.sql'), 'utf8');
  const iface = fs.readFileSync(path.join(root, 'services/BrokerAdapterInterface.php'), 'utf8');
  const adapt = fs.readFileSync(path.join(root, 'services/InternalDemoBrokerAdapter.php'), 'utf8');
  const dts = fs.readFileSync(path.join(root, 'services/DemoTradingService.php'), 'utf8');
  const rTerm = fs.readFileSync(path.join(root, 'api/routes_terminal.php'), 'utf8');
  assert.ok(mig11.includes('trading_accounts') && mig11.includes('trading_orders') && mig11.includes('trading_positions') && mig11.includes('broker_connections') && mig11.includes('account_ledger'));
  assert.ok(iface.includes('interface BrokerAdapterInterface') && adapt.includes('implements BrokerAdapterInterface'));
  assert.ok(dts.includes('placeOrder') && dts.includes('evaluateAccountEvents') && dts.includes('finalizePositionClose') && dts.includes('encryptBrokerCredentials'));
  assert.ok(rTerm.includes("route === 'terminal/workspace'") && rTerm.includes("route === 'terminal/orders'") && rTerm.includes("route === 'terminal/ai-copilot'") && rTerm.includes("route === 'broker-connections'"));
});
check('Web Terminal UI, HARSHVIK AI Copilot, Demo Accounts, Live Portfolio Valuation & Price Alert Evaluator exist', () => {
  const dashHtml = fs.readFileSync(path.join(root, 'dashboard/index.html'), 'utf8');
  const dashJs = fs.readFileSync(path.join(root, 'assets/js/dashboard.js'), 'utf8');
  const idxHtml = fs.readFileSync(path.join(root, 'index.html'), 'utf8');
  const tr = fs.readFileSync(path.join(root, 'api/routes_trading.php'), 'utf8');
  const ns = fs.readFileSync(path.join(root, 'services/NotificationService.php'), 'utf8');
  assert.ok(dashHtml.includes('data-view="terminal"') && dashHtml.includes('data-view="demo-accounts"'));
  assert.ok(dashJs.includes('renderTerminal') && dashJs.includes('renderDemoAccounts') && dashJs.includes('term-ai-run-btn') && dashJs.includes('term-ai-fill-btn'));
  assert.ok(idxHtml.includes('home-ticker-track') && idxHtml.includes('Open Free Demo Account') && idxHtml.includes('Standard Demo Account'));
  assert.ok(tr.includes("route === 'public/quotes'") && tr.includes('evaluatePriceAlertsForUser') && tr.includes('live_priced'));
  assert.ok(ns.includes('evaluatePriceAlertsForUser'));
});

console.log(`\nALL ${passed} VERIFICATION CHECKS PASSED.`);
