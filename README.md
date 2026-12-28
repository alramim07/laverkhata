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

---

## Full Deployment Guide (cPanel / Server) — follow this one

> This guide supersedes the short checklist above. Follow it top to bottom for every client POS. One client = one subdomain (for example `shop.example.com`) with its own project folder and its own database. Never share a database or `.env` between clients.

### 1. Requirements

- PHP **8.2 or 8.3** (8.3 recommended) with extensions: `bcmath`, `ctype`, `curl`, `dom`, `fileinfo`, `gd`, `intl`, `json`, `mbstring`, `openssl`, `pdo_mysql`, `sodium`, `tokenizer`, `xml`, `zip`. The `sodium` extension is required for POS activation (sealed-box keypair); without it the POS stops on an activation error screen instead of crashing
- MariaDB **10.6+** or MySQL **8.0+**
- Composer 2.x (on the server, or upload `vendor/` built locally with the same PHP version)
- Node.js 20+ / npm 10+ **on your PC only** — the frontend is built locally and uploaded; the server does not need Node
- HTTPS/SSL on the subdomain (AutoSSL in cPanel is fine). License checks must run over HTTPS
- Server clock synced (NTP). License signatures are rejected if clocks differ by more than 5 minutes

### 2. Build on your PC first

```powershell
cd "C:\Users\Lyns Romero\Desktop\Projects\laverkhata\frontend"
npm ci
npm run build
```

This writes the production frontend to `public\build` (not committed to git). Build again after every frontend change and re-upload `public/build`.

### 3. Create the subdomain, database, and folders in cPanel

1. **Domains / Subdomains:** create the client subdomain, for example `shop.example.com`.
2. **MySQL Databases:** create one database and one database user for this client, add the user to the database with **ALL PRIVILEGES**, and note the database name, username, and password.
3. Upload the project to a **non-public** folder, for example `/home/USER/laverkhata-shop/` (not inside `public_html`). Upload everything except `.env`, `node_modules`, and local test files. Include `vendor/` and the freshly built `public/build/`.
4. Set the subdomain **document root** to the project's `public` folder: `/home/USER/laverkhata-shop/public`. The project root, `.env`, and `storage/` must never be web-accessible.

### 4. Configure `.env`

Copy `.env.example` to `.env` in the project root and set at least:

```dotenv
APP_NAME=Laverkhata
APP_ENV=production
APP_DEBUG=false
APP_URL=https://shop.example.com

DB_CONNECTION=mariadb
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=USER_shop
DB_USERNAME=USER_shop
DB_PASSWORD=<database password>

SESSION_DRIVER=database
CACHE_STORE=database
QUEUE_CONNECTION=database

# Activation / Tools Management connection (see step 7).
# There is no shared secret to set: this POS activates with its own
# keypair and receives its own secret after approval.
LAVERKHATA_ADMIN_URL=https://example.com
LAVERKHATA_DOMAIN=shop.example.com
```

- `APP_DEBUG` must be `false` in production.
- Never commit `.env` or paste real secrets into chat, tickets, or screenshots.
- There is **no shared license secret** in `.env` anymore (remove any old `LAVERKHATA_LICENSE_SECRET` line). Each POS generates its own sodium keypair on first owner login, sends an activation request, and after approval stores its own secret encrypted in its database. Never copy one client's database or `APP_KEY` to another client.

### 5. Install, migrate, and set permissions

Run in the project root (cPanel Terminal or SSH):

```bash
composer install --no-dev --optimize-autoloader
php artisan key:generate
php artisan migrate --force
php artisan storage:link
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

- Skip `composer install` only if you uploaded a `vendor/` built with the same PHP version.
- Run `key:generate` **once** on a new install. Never regenerate it on a live client — encrypted data (for example the SMS API key) would become unreadable.
- Make `storage/` and `bootstrap/cache/` writable by the web server user (typically `755` folders / `644` files; use `775` only if your host requires it). Keep `.env` at `600` if the host allows.
- If `storage:link` fails on shared hosting, create the `public/storage` symlink from cPanel File Manager or ask the host; uploaded logos need it.

### 6. Cron jobs (scheduler + queue)

Heavy work (invoice SMS, license checks) runs in the background queue, and daily jobs (backup 02:00, integrity 03:00, stock reconcile 04:00, weekly SQL safety) run from the scheduler. In cPanel **Cron Jobs**, add these two entries every minute. Replace `USER`, the path, and the PHP binary with your real values (check the PHP version matches the site):

```cron
* * * * * /usr/local/bin/php /home/USER/laverkhata-shop/artisan schedule:run >> /dev/null 2>&1
* * * * * /usr/local/bin/php /home/USER/laverkhata-shop/artisan queue:work --stop-when-empty --max-time=50 --tries=3 >> /dev/null 2>&1
```

- If `php artisan schedule:list` already shows a `queue:work` entry, keep only the `schedule:run` cron — do not run two workers.
- No Redis or long-running process is needed; the queue uses the database (`QUEUE_CONNECTION=database`).
- Without the queue cron, invoice SMS and license refreshes will sit in the `jobs` table and never send.
- `schedule:list` does include `queue:work --stop-when-empty` every minute, so the single `schedule:run` cron is enough. Background license checks and invoice SMS are queued; the waiting-for-activation screen polls every 30 seconds only while waiting, and the renew-page **Check again** button (`?force=1`) is explicit and runs synchronously so it answers immediately. Details, local sync fallback, and what stays synchronous (PDF/export/import/image re-encode): `docs/queue-and-scheduler.md`. 

### 7. Activate with Tools Management (license)

Activation is per POS and needs no shared secret. The POS generates a sodium sealed-box keypair on this server, sends an activation request, and stays on a **Waiting for activation** screen until you approve it in Tools Management. Approval delivers this POS its own secret sealed to that keypair; only this POS can open it. The secret is stored encrypted in the POS database (`platform_configs`) and signs later license checks. Full contract and states: `docs/activation.md`.

1. Deploy Tools Management first (see its README) on the main domain.
2. In this POS `.env`, set `LAVERKHATA_ADMIN_URL` to the Tools Management URL (HTTPS, no trailing path) and `LAVERKHATA_DOMAIN` to this client's subdomain. Remove any old `LAVERKHATA_LICENSE_SECRET` line; it is no longer used.
3. Run `php artisan config:cache` after any `.env` change, and confirm the PHP `sodium` extension is enabled (`php -m` lists `sodium`).
4. Open the POS and log in as the owner once. The POS sends its activation request (domain, company name, notification number) and shows **Waiting for activation** with the domain and Laverkhata contact details. The screen polls automatically every 30 seconds while waiting; the public invoice link stays viewable, everything else is blocked for owner and managers.
5. In Tools Management, approve the activation request for this domain and set store slots, subscription type and expiry/renewal dates. Within about 30 seconds the POS opens by itself and the store-slot limit is synced. If you reject the request, the POS shows **Activation rejected**; the owner can use **Re-request activation** there after you are ready to approve.
6. After approval, license checks are signed with this POS own secret: daily cached check, owner-login recheck, and the renew-page **Check again** button. If Tools Management is unreachable, a last-known active license keeps working for 7 days. Expired/disabled subscriptions block the POS with the renew page. If you revoke a POS in Tools Management, it clears its secret and returns to **Waiting for activation** with a fresh request.
7. Plain localhost / `127.0.0.1` without an explicit `LAVERKHATA_DOMAIN`, and installs without `LAVERKHATA_ADMIN_URL`, never block and never call the admin site — that is only for local development.

**Local activation test (Tools on port 8000, POS on port 8080):** set in the POS `.env`:

```dotenv
LAVERKHATA_ADMIN_URL=http://localhost:8000
LAVERKHATA_DOMAIN=store1.localhost
```

The explicit `store1.localhost` domain turns activation on locally even though the POS itself is opened on localhost. Log in as the owner, approve `store1.localhost` in the local Tools Management, and the waiting screen opens within about 30 seconds. Remove both lines (or the domain line) to return to the normal localhost bypass.

### 8. First-login setup inside the POS

1. After activation approval (step 7), log in with the provisioned owner account and change the temporary credentials immediately. While waiting for activation the POS stays on the waiting screen, so credential setup happens after approval.
2. Settings: set company name/logo, **Notification Number** (subscription expiry SMS), and store Retail Address / Email / Hotline for invoices.
3. Settings → SMS: enable SMS, choose the provider (BulkSMS BD / Alpha SMS / Custom API), enter the shop's own gateway API key and sender ID, then send a test invoice SMS.
4. Create stores and manager accounts, add payment options, and confirm the store-slot limit matches Tools Management.

### 9. SSL and Cloudflare (recommended)

- Enable AutoSSL for the subdomain and force HTTPS redirect.
- If using Cloudflare: SSL mode **Full (Strict)**, WAF on, rate-limit the login endpoints, and bypass cache for `/api/*`.

### 10. Verify before handing over

```bash
php artisan about
php artisan migrate:status
php artisan schedule:list
php artisan queue:failed
php artisan backup:run
php artisan audit:verify
php artisan integrity:verify
```

Then in the browser: owner login, manager login, create a test invoice (stock decreases, SMS arrives, public invoice link `https://shop.example.com/INV-000001` opens), and confirm the client is approved/active in Tools Management with the right store slots.

### 11. Backups

- The scheduler runs `backup:run` daily at 02:00; also enable cPanel/host backups for files + database.
- Download a backup off-server regularly and test a restore (`php artisan restore:drill`) before you need it.
- Back up `.env` separately and privately — a database restore without the same `APP_KEY` cannot decrypt stored secrets.

### 12. Updating / redeploying a live client

1. Back up files + database first.
2. On your PC: pull/build (`cd frontend && npm ci && npm run build`).
3. Upload changed code and the new `public/build/`. Do not overwrite the client's `.env`, `storage/`, or uploaded files.
4. On the server:

```bash
php artisan down
composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan queue:restart
php artisan up
```

5. Smoke-test login + invoice creation, then check `storage/logs/laravel.log` and `php artisan queue:failed`.

### 13. Troubleshooting

- **500 error / blank page:** check `storage/logs/laravel.log`; confirm document root is `public/`, PHP version/extensions, and `storage/` + `bootstrap/cache/` permissions. Temporarily set `APP_DEBUG=true` only while debugging, then turn it off and re-run `php artisan config:cache`.
- **Old UI after update:** re-upload `public/build`, then hard-refresh (Ctrl+F5). The build output is not in git.
- **SMS not sending:** confirm the queue cron is running, check `php artisan queue:failed`, then verify SMS settings, gateway balance, and sender ID.
- **POS shows subscription expired:** check Tools Management (status/expiry), confirm `LAVERKHATA_ADMIN_URL` / `LAVERKHATA_DOMAIN` are correct, both sites use HTTPS, and server clocks are synced. Use **Check again** on the expired page after extending. There is no shared secret to match anymore.
- **POS stuck on Waiting for activation:** approve the request for this exact domain in Tools Management. Check the queue cron and `storage/logs/laravel.log`; the waiting screen also polls every 30 seconds, so approval should open the POS within about 30 seconds.
- **POS shows Activation rejected / Activation error:** rejected means the request was rejected in Tools Management — the owner can use **Re-request activation** once you are ready to approve. An activation error usually means the PHP `sodium` extension is missing or `APP_KEY` changed; enable `sodium`, restore the original `APP_KEY`, then re-request.
- **Activation request not appearing in Tools Management:** owner must log in once after `LAVERKHATA_ADMIN_URL` / `LAVERKHATA_DOMAIN` are set and config is cached; check the queue cron, the waiting screen poll, and logs. For a local test the domain must be explicit, for example `LAVERKHATA_DOMAIN=store1.localhost` with `LAVERKHATA_ADMIN_URL=http://localhost:8000`.
- **Migration error about duplicate manager email/username:** rename the duplicates first, then re-run `php artisan migrate --force`.
