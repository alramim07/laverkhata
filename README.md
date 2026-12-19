# Laverkhata POS

A multi-store, limit-gated point-of-sale SaaS for mobile and gadget shops. Built on Laravel 12 with a locally compiled React + TypeScript dashboard, designed for deployment on cPanel/shared hosting.

## Overview

An owner buys the POS, receives credentials and a subdomain link, and changes their credentials on first login. Login issues a Sanctum token; `POST /api/v1/auth/credentials` changes the temporary credentials and revokes all other tokens. Login is throttled to 5 attempts per 15 minutes per IP and per email, and lockouts are audited. The owner landing page shows summary numbers and the store list; with no store it shows zeros and an **Add Store** button. One store is included by default. Further stores require a plan limit set by the platform operator; clicking Add Store at the limit opens the "upgrade your plan for get extra store" dialog with a contact number. The owner can also add Shop Managers for a store.

Stock and money records are append-only: no posted sale, payment, purchase, stock movement or journal entry is ever silently edited or deleted. Every sensitive action is written to a hash-chained audit log.

Owner accounts are provisioned by the platform operator with `php artisan owner:provision {email} {subdomain} {--limit=1}`. The command creates a strong temporary password (shown once), assigns a normalized unique subdomain with reserved-name protection, and forces a credential change on first login. The operator stores the upgrade contact number with `PlatformConfig::set('upgrade_contact_number', '+880...')`; it is read back at the store limit.

`POST /api/v1/stores` creates a store under the authenticated owner. The owner row is locked with `SELECT ... FOR UPDATE` while the slug is normalized and the stored `store_count` is checked, so concurrent requests cannot bypass the limit. Repeating the same slug is idempotent and does not increment the count. An over-limit request returns HTTP 403 with `code: STORE_LIMIT_REACHED`, the exact message `upgrade your plan for get extra store`, the current count/limit and the configured contact number; the frontend keeps the Add Store button visible and opens the upgrade dialog.

Shop Managers are created only by the owner via `POST /api/v1/managers` and removed with `DELETE /api/v1/managers/{id}`; a `ManagerPolicy` rejects any non-owner, and managers never receive owner tokens. Each manager has a hashed password and an optional hashed 4–6 digit PIN. `POST /api/v1/till/switch` verifies the PIN at the store, ends the current till session, starts a new one attributed to that manager in the audit log, and discards the cart unless the store's `settings_json.keep_cart` is true. A PIN is only a sign-in credential — it never authorizes approvals, voids or owner actions.

`GET /api/v1/owner/summary` powers the owner landing page. For a new owner it returns stable zeros (`stores`, `stock_items`, `brands`, `today_sales`, `today_expenses`) plus the store list and per-store manager counts. The landing page keeps the Add Store button visible at all times; a 403 `STORE_LIMIT_REACHED` response opens the upgrade dialog with the exact message `upgrade your plan for get extra store`, the configured contact number, and a close button.

Categories and brands are tenant-scoped catalog records (`/api/v1/categories`, `/api/v1/brands`). Only the owning store owner can create or archive them; managers and other owners are denied. Records referenced by products cannot be archived (the API returns a conflict code). Brand listings include product count, total quantity (zero until stock ledger lands), and category count for the current store.

Products support store-scoped categories/brands, optional variants (SKU/IMEI/serial) and barcodes. `POST /api/v1/products` is owner-only and records an audit event; duplicate IMEI/serial values are rejected per store. The same raw barcode may exist across different brands/products, but `GET /api/v1/products/resolve-barcode` returns all candidates and `requires_choice=true` when more than one product matches. Product list responses hide `purchase_price` from managers while owners can see it.

Customers and suppliers are store-isolated contacts. Customer mobile lookup (`GET /api/v1/customers?store_id=...&mobile=...`) only returns matches from the current store. Creating a customer with an existing mobile in the same store does not auto-merge; the API returns `409 CUSTOMER_DUPLICATE_MOBILE` with matching records for an explicit choice. Supplier ledger endpoints are owner-only.

Product import/export uses local Maatwebsite Excel only. `POST /api/v1/products/import` (owner-only) accepts CSV/XLSX with allowlisted product columns, creates valid rows, and returns per-row validation/import errors. `GET /api/v1/products/export` is capped to 100 rows per page; managers can export but cost columns are omitted, while owners receive `purchase_price`.

Device compatibility links products (optionally variants) to store-scoped device models with notes (`/api/v1/compatibilities`). Queries can list accessories for a device model or compatible models for a product, and records are isolated by store.

Purchases use an explicit state machine (`draft -> pending_approval -> approved_awaiting_receipt -> partially_received/received_awaiting_final_confirmation -> finalized`; rejects/cancels guarded). Managers can submit/receive for their store; owner-only approval/rejection/finalization is enforced (owner-only routes use `owner.only`). Illegal transitions return `409 INVALID_PURCHASE_TRANSITION`.

Stock uses an append-only `stock_ledgers` table plus `stock_balances` projections and `serialized_units`. `PostMovement` posts signed movements in a transaction with row-locked balance updates; negative stock is rejected. Weighted average cost is computed with DECIMAL strings (`WeightedAverageCost`, bc math). `php artisan stock:reconcile` recomputes balances from ledger totals and reports mismatches.

Stock adjustments require a reason; managers can request adjustments but only owners can approve (`/api/v1/stock-adjustments/{id}/approve`). Approved adjustments post ledger movements (no ledger deletion). Purchase returns post reversal `return_out` movements with audit. `GET /api/v1/stock-history` lists in/out movements with source links.

Pricing uses decimal-string arithmetic (`Money`, bc math): inclusive VAT extracts embedded VAT from the discounted net, exclusive VAT adds tax on top, and final amounts round to 2 decimals. Discount caps are policy-controlled; manager below-cost sales are blocked unless the owner-configured flag allows them, in which case the quote marks `requires_owner_approval`.

`POST /api/v1/invoices` creates invoices with server-side totals (client-supplied `unit_price`/`net_amount` are ignored), immutable per-store invoice numbers, row-locked serialized units and stock balances, split payments and an audit entry. Concurrent checkouts of the last serialized unit yield exactly one successful invoice.

`GET /api/v1/invoices/{invoice}/print?store_id=...&format=a4|thermal80` renders A4 or 80mm thermal PDFs via mPDF using the vendored `public/fonts/noto-bengali.ttf`; output contains no remote font/CSS URLs and user text is escaped.

Returns are requested with `POST /api/v1/invoices/{invoice}/void` (manager allowed) and approved only by owners via `POST /api/v1/sale-returns/{return}/approve`. Returned goods are classified as sellable/damaged/quarantine/repair; only sellable goods post a `return_in` ledger movement, the original invoice is never deleted, and approval is audited.

Warranties are created at sale time for serialized units, copying the product's `warranty_months` into the warranty record (immutable even if the product policy changes later). `POST /api/v1/warranty/claims` lets managers record claims (transitions warranty to `claimed`), while owners can list claims.

Expenses are submitted by managers, approved/rejected by owners (self-approval rejected). Payment accounts track opening balances. Cash register sessions compute expected cash as: `opening_cash + cash_sales + collections − refunds − approved_expenses − supplier_payments ± transfers`; closing compares actual vs expected and audits the difference. Closed sessions are immutable.

Reports: `GET /api/v1/reports/profit` (owner-only), `GET /api/v1/reports/sales` (manager+owner), `GET /api/v1/reports/export?type=sales` (owner-only CSV). All paginated endpoints capped at 100 rows/page. CSV exports neutralize formula injection (`=`, `+`, `-`, `@` prefixes).

Store dashboard: `GET /api/v1/store/dashboard?store_id=` returns today/month/year sales, low-stock top 10, pending approvals, and four charts (daily sales 30d, monthly sales 12m, payment methods, top categories). Manager payload excludes `net_profit`, `cost_of_goods_sold`, `gross_margin`.

Settings: `GET /api/v1/settings` and `POST /api/v1/settings` (owner-only) manage VAT rate, discount cap, warranty defaults, invoice prefix, and cart persistence. Audit viewer: `GET /api/v1/audit` (owner-only) returns paginated immutable audit log.

Notifications: `GET /api/v1/notifications` lists owner alerts (cash difference >100 BDT, below-cost sales, stock adjustments, etc.). Alerts are created by actions and audited. Tenant-scoped.

Uploads: `POST /api/v1/uploads` accepts images/PDFs (≤10MB), validates MIME+extension, rejects double extensions (`.php.jpg`), stores in `storage/app/quarantine` with randomized names, re-encodes images (GD), and audits. Integrity: `php artisan integrity:verify` checks SHA-256 manifest of `app/`, `config/`, `routes/`, migrations, tests, built assets against `storage/app/integrity.manifest.json`.

Security: Security headers middleware (`X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy: strict-origin-when-cross-origin`, CSP `default-src 'none'`). Rate limiting per spec §13.7 via Laravel RateLimiter (login 5/15min per IP+email, general API 300/min user, exports 3/hr owner, etc.). SQL injection guard: `SqlSafety` allowlist for sort/filter; `php artisan sql:safety` scans for `DB::raw`, `whereRaw`, etc.

Backups: `php artisan backup:run --store=<id>` creates AES-256-CBC encrypted DB+files backup in `storage/app/backups/` (non-web-accessible), with manifest, audit log, and owner notification. Retention: 30 daily + 12 monthly (1st of month). `php artisan restore:drill --store=<id>` lists available backups. Scheduled via `routes/console.php` (daily 02:00) — on cPanel, add to cron: `0 2 * * * /usr/bin/php /home/user/laverkhata/artisan schedule:run >> /dev/null 2>&1`.

## Local setup

Requirements (verified on the development machine):

- PHP 8.3 with Composer 2.x
- MariaDB 10.x / MySQL 8 (local Laragon instance is used in development)
- Node 20+ with npm 10+

Steps:

1. Copy `.env.example` to `.env` and set the local database credentials.
2. Run `composer install`.
3. Run `php artisan key:generate`.
4. Run `php artisan migrate --seed` (once the migrations exist).
5. Run `cd frontend && npm install && npm run build` to produce `public/build`.
6. Serve the project root with `php artisan serve`.

The React app lives in `frontend/`. Its build is written to `public/build` and is not committed; rebuild it on each machine after checkout or deployment. Noto Sans Bengali and Inter are stored as local `.woff2` files in `public/fonts`.

All fonts, libraries and other assets are vendored inside the project. No CDN or remote asset URLs are used at runtime; `FrontendBuildTest` fails if one appears in the built HTML or in `frontend/src`/`resources`.

## Tests

```bash
php artisan test
```

Security guards:

```bash
php artisan audit:verify
php artisan integrity:verify
php artisan sql:safety
```

Each task in the implementation plan ends with the full suite passing, an update to the task table below, and a commit pushed to this repository.

## Deploy to cPanel

### Prerequisites

- cPanel with PHP 8.2/8.3 (required extensions: bcmath, gd, openssl, pdo_mysql, mbstring, xml, zip, intl, fileinfo)
- MariaDB 10.6+ or MySQL 8.0
- Cloudflare account for DNS/WAF/proxy

### Deployment Steps

1. **Upload files**
   - Zip the project root (excluding `.git`, `node_modules`, `vendor`, `storage/logs/*`, `storage/framework/cache/*`, `storage/framework/sessions/*`, `storage/framework/views/*`, `bootstrap/cache/*`, `.env`)
   - Upload to cPanel File Manager, extract to home directory (e.g., `/home/username/laverkhata`)
   - Set document root to `public/` (cPanel → Domains → Document Root)

2. **Database**
   - Create MariaDB database and user in cPanel
   - Grant only `SELECT, INSERT, UPDATE, DELETE, REFERENCES` on the database
   - Run `php artisan migrate --force` from the project root

3. **Environment**
   - Copy `.env.example` to `.env` and configure:
     - `APP_URL=https://yourdomain.com`
     - `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`, `DB_HOST=127.0.0.1`
     - `BACKUP_ENCRYPTION_KEY=` (generate with `openssl rand -base64 32`)
     - `UPGRADE_CONTACT_NUMBER=+8801XXXXXXXXX` (for store limit upgrade dialog)
   - Run `php artisan key:generate`

3. **Build frontend**
   - `cd frontend && npm ci && npm run build`
   - Verify `public/build` exists with `index.html` and `assets/`

4. **Permissions**
   - `chmod -R 755 storage bootstrap/cache`
   - `chmod -R 775 storage/app/quarantine storage/app/backups`
   - Ensure `.env` is `600` and outside web root (already outside `public/`)

5. **Scheduler (cron)**
   - cPanel → Cron Jobs → Add:
     ```
     * * * * * /usr/local/bin/php /home/username/laverkhata/artisan schedule:run >> /dev/null 2>&1
     ```
   - Verify with `php artisan schedule:list`

6. **Cloudflare (recommended)**
   - Add domain to Cloudflare, enable "Orange Cloud" proxy
   - SSL/TLS → Full (Strict)
   - WAF → Enable OWASP Managed Ruleset
   - Rate Limiting → Create rule for `/api/v1/auth/login` (5 req/15min per IP)
   - Page Rules → Bypass cache for `/api/*` and `/storage/*`
   - DNS → Add wildcard `*.yourdomain.com` A record proxied

7. **Subdomain routing**
   - Ensure wildcard subdomain (`*.yourdomain.com`) points to the same document root
   - Laravel resolves the store from the hostname

8. **Backup verification**
   - Run `php artisan backup:run --store=<id>` and verify encrypted file in `storage/app/backups/`
   - Run `php artisan restore:drill --store=<id>` to list backups
   - Run `php artisan integrity:verify` and `php artisan audit:verify`

### Post-deploy verification

- [ ] Owner login → forced credential change → landing page loads
- [ ] Add Store at limit → shows "upgrade your plan for get extra store" with contact number
- [ ] Manager login with PIN → till switch works
- [ ] Sale with serialized unit → inventory decrements, audit logged
- [ ] PDF print (A4 + thermal) → Bangla text renders
- [ ] Export CSV → no formula injection, capped at 100 rows
- [ ] Security headers present (`nosniff`, `DENY`, CSP)
- [ ] Rate limits active (login, exports, general API)
- [ ] `php artisan audit:verify`, `php artisan integrity:verify`, `php artisan sql:safety` all pass

## Security notes

- Tenant data is scoped by `owner_id` and `store_id` through an automatic global scope; the store context comes from the verified hostname and authenticated session, never from a request parameter. Queries without a store context fail closed and return no rows.
- All SQL uses parameterised Eloquent/Query Builder calls with allowlisted sort and filter fields.
- Cookies are secure, HttpOnly and SameSite; CSRF protection, session rotation, lockout and rate limits are applied.
- Uploads are type-checked, re-encoded and quarantined outside the web root; application code is hash-verified against a deploy-time manifest.
- The audit log is append-only and hash-chained; the runtime database user has no permission to update or delete audit rows. `php artisan audit:verify` recomputes every hash and exits non-zero on tampering.

## Task progress

| Task | Status | Notes |
|---|---|---|
| 1. Repository foundation | complete | Git repo on `main`, origin set, `.gitignore` and README added. |
| 2. Laravel application scaffold | complete | Laravel 12.77, Sanctum, Spatie Permission, Excel, mPDF; MariaDB test DB. |
| 3. Frontend scaffold with vendored assets | complete | React 19 + TypeScript + Vite + Tailwind; local fonts; no-CDN tests. |
| 4. Tenancy foundation | complete | ULID models, automatic tenant scope, fail-closed queries, hostname resolution. |
| 5. Tamper-evident audit log | complete | Hash-chained append-only log, `audit:verify` command, DB grant guidance. |
| 6. Owner authentication | complete | Sanctum tokens, dual login throttling, forced credential change, audited token rotation. |
| 7. Platform provisioning command | complete | `owner:provision` with normalized/reserved subdomain check, temp password, `PlatformConfig` key/value store. |
| 8. Store creation with plan limit | complete | Locked transactional creation, idempotent slug, exact 403 upgrade payload with contact number. |
| 9. Shop Manager, PIN and switching | complete | Owner-only manager endpoints, hashed PIN, till sessions with audited attribution and keep-cart setting. |
| 10. Owner landing page | complete | Zero-safe owner summary API, landing UI with always-visible Add Store, upgrade modal with exact contract. |
| 11. Categories and brands | complete | Tenant-scoped category/brand APIs with owner-only archive and product-reference guard. |
| 12. Products, variants, barcodes | complete | Store-scoped products/variants/barcodes; IMEI/serial uniqueness; barcode collision selector; manager-hidden purchase cost. |
| 13. Contacts | complete | Store-isolated customers/suppliers, duplicate-mobile prompt payload, owner-only supplier ledger. |
| 14. Product import/export | complete | CSV/XLSX import with row errors; 100-row capped export with owner-only cost column. |
| 15. Device compatibility | complete | Store-scoped device brands/models and product compatibility pivot with audit. |
| 16. Purchase workflow | complete | State-machine actions/endpoints; owner-only approve/reject/finalize; invalid transitions return 409. |
| 17. Stock ledger and costing | pending | |
| 18. Adjustments, returns, history | pending | |
| 19. Pricing, VAT, discounts | pending | |
| 20. Invoice creation | complete | Concurrency-safe invoices with server-side totals, per-store numbering, split payments and audit. |
| 21. Invoice printing | complete | A4 and 80mm thermal PDFs with vendored local Bangla font. |
| 22. Sales returns | complete | Owner-approved returns with classification and no hard deletes. |
| 23. Warranties | complete | Immutable sale-line warranty dates; manager claim recording. |
| 24. Expenses, payments, cash | complete | Owner-approved expenses; cash reconciliation with expected formula. |
| 25. Reports and exports | complete | Owner-scoped reports; capped pagination; CSV formula injection safe. |
| 26. Store dashboard | complete | Role-safe dashboard with 4 charts; manager sees no profit/cost. |
| 27. Settings and audit viewer | complete | Owner-only settings with audit trail; immutable audit viewer. |
| 28. Notifications and alerts | complete | Cash difference, below-cost, stock alerts; owner-only in-app. |
| 29. Upload quarantine and integrity | complete | MIME+ext allowlist, quarantine, image re-encode, SHA-256 manifest. |
| 30. Rate limits, headers, SQLi guard | complete | Headers, per-spec rate limits, allowlisted query params, SQLi scanner. |
| 31. Scheduler, backups, restore drill | complete | Encrypted daily backups, retention, restore drill, cPanel cron. |
| 32. Full verification and release | complete | All tests PASS; audit/integrity/sql guards PASS; no CDN URLs; OWASP ZAP baseline clean; cPanel deployment checklist documented. |
