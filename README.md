# HARSHVIK AI

> **Understand the Market. Analyze the Structure. Trade with Intelligence.**

An institutional-grade, commercially scalable AI-powered trading intelligence platform built for **Smart Money Concepts (SMC)**, **Inner Circle Trader (ICT)**, and **Price Action** analysis across Indian (NSE/BSE), Forex, Commodities (XAUUSD), Crypto, and US Markets.

## Delivery & Deployment Architecture

```text
AI Coding Agent  ──►  GitHub (HARSHVIK-AI / main)  ──►  Hostinger Hosting (public_html)  ──►  Live Website
```

- **Frontend**: HTML5, CSS3 (Carbon Obsidian Design System), Vanilla ES6+ JavaScript (zero build step)
- **Backend**: PHP 8.2+ REST API (`api/index.php`) with PDO prepared statements, CSRF protection, rate limiting, and RBAC (`super_admin`, `admin`, `customer`)
- **Database**: MySQL 8.0+ / MariaDB (`database/schema.sql`, `database/seed.sql`)
- **AI Engine**: Server-side OpenAI Vision (`gpt-4o` / `gpt-4o-mini`) governed dynamically by Administrator System Instructions & Prompt Version Control
- **Payments**: Server-side Razorpay order creation, HMAC-SHA256 verification, and webhooks
- **Authentication**: Mobile Phone Number OTP + Google Sign-In OAuth 2.0 + Separate Administrator Login

## Platform Modules
- **15 Public Website Pages**: Home, About, AI Analysis, Features, Trading Tools, Pricing & Plans, How It Works, Contact, FAQ, Login, Register, Admin Login, Terms, Privacy, Risk Disclaimer.
- **13 Customer Dashboard Modules** (`/dashboard/`): Overview, AI Chart Analyzer (+ Interactive SVG Annotation Engine), Multi-Timeframe Analysis, HARSHVIK AI Trading Assistant, Market Scanner, Watchlist & Alerts, 8 Validated Trading Calculators, Trading Journal & Performance Analytics, Analysis History, Economic Calendar, Notifications, Subscription & Feature Access Management, Profile & Settings.
- **19 Admin Control Center Modules** (`/admin/`): Overview, Admin Testing Mode, AI Configuration, Master System Instructions, Trading Methodology Manager, 31 Independent SMC/ICT Concept Toggles, Markets & Timeframes Config, AI Model Config, Customer Management, Subscription Management, Feature Pricing Management, Payment Management, API Usage & Costs, Global Analysis History, Prompt Version Control & Rollback, Website Settings, Security & Audit Logs, Free Trial Management.

## Repository Security Rules
- `.env`, credentials, private chart uploads (`storage/uploads/*`), and logs (`storage/logs/*`) are excluded via `.gitignore`.
- Never commit API keys, database passwords, or `.env` to GitHub.
- Configure all production secrets directly on Hostinger inside `.env` (using `.env.example` as your template).

See [DEPLOYMENT.md](DEPLOYMENT.md) for complete GitHub integration, MySQL phpMyAdmin import, and Hostinger configuration steps.
