# Laverkhata

Laverkhata is a multi-store POS and inventory management platform built for mobile and gadget retailers in Bangladesh. It combines owner-managed store operations, role-based staff access, auditable money/stock workflows, and a cPanel-friendly deployment model.

## Highlights

- **Multi-store SaaS workflow:** Owner provisioning, store creation with plan limits, and store-scoped operations.
- **Role-based access:** Owner and Shop Manager roles with owner-only approvals for sensitive actions.
- **POS operations:** Products/variants/barcodes, contacts, purchases, invoicing, returns, warranties, expenses, and cash reconciliation.
- **Inventory integrity:** Append-only stock ledger with weighted-average costing, adjustment approvals, and stock history.
- **Pricing controls:** Decimal-safe money calculations, VAT modes, discount policy, and below-cost sale rules.
- **Reporting & dashboard:** Store dashboard and permission-scoped reports with capped exports.
- **Security-first design:** Tenant isolation, audited actions, upload quarantine, integrity checks, rate limits, and backup tooling.
- **Shared-hosting ready:** Laravel backend + built React frontend with vendored local assets (no CDN runtime dependency).

## Tech Stack

| Layer | Technology |
|---|---|
| Backend | PHP 8.3, Laravel 12, Sanctum |
| Database | MariaDB / MySQL |
| Frontend | React 19, TypeScript, Vite, Tailwind CSS |
| PDF/Exports | mPDF, Maatwebsite Excel |
| AuthZ/Utilities | spatie/laravel-permission, custom tenant/audit services |

## Architecture

- **Thin controllers, explicit actions/services:** Business rules live in Actions/Services (e.g., stock posting, pricing, invoice creation, provisioning).
- **Tenant isolation:** Store/owner context is resolved from authenticated session/host context; tenant-scoped models fail closed when context is missing.
- **Append-only records:** Stock movements, audit events, and financial records are designed to preserve history rather than silently overwrite it.
- **Tamper-evident audit log:** Audit entries are hash-chained; `php artisan audit:verify` validates the chain.
- **Local assets:** Fonts and frontend build artifacts are served locally from the project (`public/fonts`, `public/build`).

## Core Modules

- **Auth & onboarding:** Owner login, forced credential change flow, Sanctum token auth, dual login throttling.
- **Store management:** Store limit enforcement with exact upgrade-limit API contract and owner-only manager management.
- **Catalog:** Categories, brands, products, variants, barcodes, device compatibility.
- **Purchasing:** Draft/submit/approve/receive/finalize workflow with guarded state transitions.
- **Inventory:** Stock ledger + balance projection, weighted-average cost, adjustments, purchase returns, stock history.
- **Sales:** Invoice creation with server-side totals, split payments, printable A4/thermal PDFs, sale returns.
- **Finance:** Expenses, payment accounts, cash sessions/reconciliation.
- **Operations:** Reports, dashboard, settings, notifications, uploads, backups/restore drill.

## Local Development

### Requirements
- PHP 8.3+ and Composer 2.x
- MariaDB 10.6+ / MySQL 8+
- Node.js 20+ and npm 10+

### Setup
1. Install backend dependencies:
   ```bash
   composer install
   ```
2. Create environment file and app key:
   ```bash
   copy .env.example .env
   php artisan key:generate
   ```
3. Configure `.env` database values, then run migrations:
   ```bash
   php artisan migrate
   ```
4. Build the frontend (output goes to `public/build`, which is not committed):
   ```bash
   cd frontend
   npm install
   npm run build
   ```
5. Start the app:
   ```bash
   php artisan serve
   ```

### Provision an owner (local/testing)
```bash
php artisan owner:provision owner@example.com yourshop --limit=1
```
The command prints a temporary password once. On first login, the user is required to change credentials.

## Testing & Quality Checks

Run the application test suite:

```bash
php artisan test
```

Run security/integrity checks:

```bash
php artisan audit:verify
php artisan integrity:verify
php artisan sql:safety
```

## Deployment (cPanel / Shared Hosting)

### Prerequisites
- cPanel with PHP 8.2/8.3 (`bcmath`, `gd`, `openssl`, `pdo_mysql`, `mbstring`, `xml`, `zip`, `intl`, `fileinfo`)
- MariaDB 10.6+ / MySQL 8.0
- Cloudflare (recommended for DNS/WAF/TLS)

### Checklist
1. **Upload code** to a non-public project directory and set the domain document root to `public/`.
2. **Configure `.env`** (`APP_URL`, DB credentials, `BACKUP_ENCRYPTION_KEY`, `UPGRADE_CONTACT_NUMBER`) and run:
   ```bash
   php artisan key:generate
   php artisan migrate --force
   ```
3. **Build frontend** on deploy/build machine:
   ```bash
   cd frontend && npm ci && npm run build
   ```
4. **Set permissions** for `storage/` and `bootstrap/cache/` (keep `.env` private).
5. **Add scheduler cron** (cPanel Cron Jobs):
   ```bash
   * * * * * /usr/local/bin/php /home/username/laverkhata/artisan schedule:run >> /dev/null 2>&1
   ```
6. **Configure Cloudflare** (Full Strict SSL, WAF, rate-limit login endpoint, bypass cache for `/api/*`).
7. **Verify backups & integrity**:
   ```bash
   php artisan backup:run --store=<id>
   php artisan restore:drill --store=<id>
   php artisan audit:verify
   php artisan integrity:verify
   ```

## Security Notes

- Tenant data is scoped by owner/store context; requests without valid store context fail closed.
- SQL access uses parameterized queries and allowlisted sort/filter inputs.
- Authentication uses Sanctum tokens with throttling and credential-rotation flows.
- Uploads are validated, quarantined, and re-encoded; sensitive files are stored outside web-accessible paths.
- Audit logs are append-only and hash-chained for tamper evidence.
- The runtime DB user should not have `UPDATE`/`DELETE` permissions on audit log tables.

## Status

Core POS, inventory, finance, reporting, and security workflows are implemented and validated with automated tests. The project is structured for local development first and production deployment on shared hosting (cPanel).
