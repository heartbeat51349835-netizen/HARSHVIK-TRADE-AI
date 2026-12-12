# HARSHVIK AI — GitHub → Hostinger Production Deployment Guide

Workflow: **AI Coding Agent → GitHub (`HARSHVIK-AI`, `main` branch) → Hostinger Hosting → Live HARSHVIK AI Website**

---

## 1. Hostinger Server & Document Root Requirements
- **Hosting Plan**: Hostinger Web, Business, or Cloud Hosting with **PHP 8.2+** (minimum PHP 8.1) and **Apache `mod_rewrite`** enabled.
- **Required PHP Extensions** (check in **hPanel → Advanced → PHP Configuration → PHP Extensions**):
  - `pdo_mysql`
  - `curl`
  - `fileinfo`
  - `gd`
  - `json`
  - `mbstring`
  - `openssl`
- **Public Document Root**: Deploy the repository root directly into **`public_html/`** (or your target domain/subdomain's document root folder).
  - Do **not** deploy into a nested subfolder unless you update asset/API root paths; all frontend routes (`/assets/...`, `/api/...`, `/dashboard/`, `/admin/`) expect the repository root to be the domain's document root.
- **SSL**: Enable Free Lifetime SSL in **hPanel → Security → SSL** before enabling the HTTPS redirect inside `.htaccess`.

---

## 2. Database Setup (Hostinger MySQL + phpMyAdmin)
Do **not** commit database passwords to GitHub. Create the database directly on Hostinger:

1. In Hostinger **hPanel → Databases → Management**, create a new **MySQL Database** and **MySQL User** with a strong password. Note:
   - `DB_NAME` (e.g. `u123456789_harshvik`)
   - `DB_USER` (e.g. `u123456789_admin`)
   - `DB_PASS` (your generated database password)
   - `DB_HOST` (`127.0.0.1` or `localhost`, as shown in Hostinger hPanel)
2. Open **phpMyAdmin** for the newly created database.
3. Click **Import** and upload **`database/schema.sql`** first (creates all 28 tables, foreign keys, and indexes).
4. Click **Import** again and upload **`database/seed.sql`** (populates roles, plans, 31 SMC/ICT concepts, default AI instructions, markets, timeframes, and initial Super Admin account without a hardcoded password).

---

## 3. Connect Private GitHub Repo (`HARSHVIK-AI`) with Hostinger Auto-Deployment
1. Ensure your private GitHub repository **`HARSHVIK-AI`** has the **`main`** branch pushed and contains **no `.env` or secret files** (`.gitignore` excludes them).
2. In Hostinger **hPanel → Advanced → Git**:
   - **Repository**: `git@github.com:<your-username>/HARSHVIK-AI.git` (or HTTPS + Hostinger GitHub integration).
   - **Branch**: `main`
   - **Install Path (Document Root)**: Leave blank to deploy into `public_html/` (or follow hPanel's prompt for the target domain root).
3. If your repository is **private**, copy the **Hostinger SSH Deploy Key** shown in hPanel and add it in **GitHub → `HARSHVIK-AI` → Settings → Deploy keys** (read-only access is sufficient).
4. **Enable Automatic Deployment**:
   - Copy the **Auto-Deployment Webhook URL** provided by Hostinger hPanel → Git.
   - In **GitHub → `HARSHVIK-AI` → Settings → Webhooks → Add webhook**:
     - **Payload URL**: Paste Hostinger's Webhook URL.
     - **Content type**: `application/json`
     - **Event**: Just the `push` event.
   - From this point on, every `git push origin main` triggers Hostinger to automatically pull and update the live site (while keeping `.env` and `storage/uploads/` untouched on the server).

---

## 4. Server `.env` Configuration (Private on Hostinger Only)
In Hostinger **hPanel → Files → File Manager**, open `public_html/`:
1. Copy `.env.example` to a new file named **`.env`** inside `public_html/`.
2. Set `APP_KEY` to a random 64-character hex string (e.g., generated via an offline password generator).
3. Fill in your Hostinger MySQL credentials (`DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS`) and `APP_URL=https://yourdomain.com`.
4. Add your external API credentials as needed:

| Variable | Feature Powered | Callback / Webhook URL |
|---|---|---|
| `OPENAI_API_KEY` | AI Chart Analyzer, Multi-Timeframe, AI Assistant | Server-side outbound only |
| `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, `GOOGLE_REDIRECT_URI` | Google Sign-In OAuth 2.0 | `https://yourdomain.com/api/auth/google/callback` |
| `SMS_PROVIDER`, `MESSAGECENTRAL_CUSTOMER_ID`, `MESSAGECENTRAL_PASSWORD`, `MESSAGECENTRAL_EMAIL`, `MESSAGECENTRAL_BASE_URL` | Mobile Phone OTP Login & Recovery | Primary: `SMS_PROVIDER=messagecentral` (VerifyNow v3 API). If upgrading an existing DB, also run `database/migrations/001_messagecentral_otp.sql`. |
| `RAZORPAY_KEY_ID`, `RAZORPAY_KEY_SECRET`, `RAZORPAY_WEBHOOK_SECRET` | Subscriptions & Single-Feature Purchases | `https://yourdomain.com/api/billing/webhook/razorpay` |
| `TWELVE_DATA_API_KEY` | Live Quotes & Live Scanner (Demo Mode if blank) | Server-side outbound only |
| `FINNHUB_API_KEY` | Live Economic Calendar (notice shown if blank) | Server-side outbound only |

5. Verify `storage/uploads/` and `storage/logs/` have writable permissions (`755`). Direct HTTP access to `.env`, `storage/`, `config/`, `database/`, `core/`, `services/`, and `tests/` is blocked by `.htaccess` and `storage/.htaccess`.

---

## 5. First-Time Super Admin Initialization & Verification
1. Visit `https://yourdomain.com/api/health` — verify JSON `{"success":true,"data":{"status":"healthy"}}`.
2. Visit `https://yourdomain.com/admin-login.html`.
3. Because `database/seed.sql` intentionally leaves the Super Admin password unset, a one-time initialization form will appear:
   - Enter your server `APP_KEY` (from Hostinger `.env`).
   - Choose a strong Super Admin password (12+ characters).
   - Submit to initialize `admin@harshvik.ai`. Once set, the initialization endpoint permanently locks itself.
4. Sign in to `https://yourdomain.com/admin/`, enable **Admin Testing Mode**, and verify AI Configuration, Trading Concepts, and Plans.
