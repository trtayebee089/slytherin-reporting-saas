# Local setup on Windows

Commands are for **PowerShell** unless noted (Git Bash works too; use `cp` instead of `copy`).
Paths are relative to the repository root `saas/`.

## 1. Prerequisites

| Tool          | Version used here               | Check                                                                                                                    |
| ------------- | ------------------------------- | ------------------------------------------------------------------------------------------------------------------------ |
| Node.js       | 24 (22+ works)                  | `node -v`                                                                                                                |
| pnpm          | via Corepack                    | `corepack pnpm -v`                                                                                                       |
| PHP           | 8.2 (8.2+)                      | `php -v`, `php -m` (needs `pdo_mysql`, `mbstring`, `openssl`, `bcmath`, `fileinfo`, `tokenizer`, `xml`, `ctype`, `curl`) |
| Composer      | 2.x                             | `composer --version`                                                                                                     |
| MySQL/MariaDB | MariaDB 10.4 (XAMPP) or MySQL 8 | `mysql --version`                                                                                                        |

With XAMPP, PHP is at `E:\XAMPP\php\php.exe` (on `PATH`) and the MySQL client at
`E:\XAMPP\mysql\bin\mysql.exe`. Start MySQL from the XAMPP control panel.

Ports: the front end uses **3000**, the API **8001** (8000 is often taken by other Laravel
projects). Check that a port is free before starting a server:

```powershell
Get-NetTCPConnection -LocalPort 8001 -State Listen -ErrorAction SilentlyContinue
```

## 2. Front end

```powershell
cd saas/frontend
corepack pnpm install
copy .env.example .env     # NUXT_PUBLIC_API_BASE_URL=http://127.0.0.1:8001/api
corepack pnpm dev          # http://localhost:3000
```

The front end always talks to the Laravel API at `NUXT_PUBLIC_API_BASE_URL` (including `/api`);
there is no mock mode, so start the API too (section 4). Restart `pnpm dev` after changing `.env`.
An older `.env` that still sets `NUXT_PUBLIC_USE_MOCKS` needs `NUXT_PUBLIC_API_BASE_URL` filled
in; the mocks variable is ignored.

## 3. Database

Create a database for the app and a **separate one for tests** (tests wipe theirs):

```powershell
& "E:\XAMPP\mysql\bin\mysql.exe" -uroot -e "CREATE DATABASE zonalytics CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; CREATE DATABASE zonalytics_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
```

Optional but recommended: a dedicated user instead of `root`:

```sql
CREATE USER 'zonalytics_user'@'localhost' IDENTIFIED BY 'choose-a-password';
GRANT ALL PRIVILEGES ON zonalytics.* TO 'zonalytics_user'@'localhost';
GRANT ALL PRIVILEGES ON zonalytics_test.* TO 'zonalytics_user'@'localhost';
```

## 4. Back end

```powershell
cd saas/backend
composer install
copy .env.example .env
php artisan key:generate
```

Edit `.env`:

| Variable                                      | Local value                                                                 |
| --------------------------------------------- | --------------------------------------------------------------------------- |
| `DB_DATABASE` / `DB_USERNAME` / `DB_PASSWORD` | `zonalytics` and your MySQL user (XAMPP default: `root`, empty password)    |
| `APP_URL`                                     | `http://127.0.0.1:8001`                                                     |
| `CORS_ALLOWED_ORIGINS`                        | every front-end origin, e.g. `http://localhost:3000,http://127.0.0.1:3000`  |
| `PASSWORD_RESET_URL`                          | `http://localhost:3000/reset-password`                                      |
| `MAIL_MAILER`                                 | `log` (reset and invitation emails land in `storage/logs/laravel.log`)      |
| `IMPORT_MAX_FILE_BYTES`, `IMPORT_MAX_ROWS`    | Data Feeder upload limits (defaults 20 MB, 100,000 rows)                    |
| `AUTH_INVITE_EXPIRE_MINUTES`                  | Invitation link lifetime (default 4320 = 72 h); password resets stay 60 min |

Migrate and seed:

```powershell
php artisan migrate --seed                 # tables + reference data (marketplaces, default alert rules)
php artisan migrate:fresh --seed           # rebuild from scratch (drops every table)
```

Updating an existing database only needs the additive `php artisan migrate`; it does not touch
existing data.

There is no demo data: every figure comes from what you import. Create the first admin (no
password is printed; the set-password link is emailed, or written to
`storage/logs/laravel.log` with `MAIL_MAILER=log`):

```powershell
php artisan app:create-admin you@company.com --name="Your Name"
```

Then sign in, add clients (with their Amazon seller IDs) in **Settings › Clients**, and import
their Scale Insights exports in **Data Feeder › Import data**.

A database created before 2 Nov 2026 may still hold the old demo clients and users. Remove them
(refused in production; `--dry-run` lists them first):

```powershell
php artisan app:purge-demo-data --dry-run
php artisan app:purge-demo-data
```

Start the API:

```powershell
php artisan serve --host=127.0.0.1 --port=8001
```

Background jobs (alert evaluation hourly, expired-token pruning daily):

```powershell
php artisan schedule:work           # local; production: cron or Task Scheduler running `php artisan schedule:run` every minute
php artisan alerts:evaluate         # run the alert rules now (all clients, or pass a client slug)
```

## 5. Sign in

With both servers running, open http://localhost:3000 and sign in with the admin created above.
Roles are enforced by the API.

## 6. Tests and checks

```powershell
# Back end: needs the zonalytics_test database (phpunit.xml forces it; TestCase refuses any DB not ending in _test)
cd saas/backend
php artisan test                         # all (about 100 s; the first migration takes most of it)
php artisan test --testsuite=Unit
php artisan test --filter=TenantIsolationTest
vendor/bin/pint --test                   # code style

# Front end
cd saas/frontend
corepack pnpm lint
corepack pnpm typecheck
corepack pnpm test                       # Vitest unit tests (CSV safety)
corepack pnpm build                      # production build in .output/
corepack pnpm preview                    # serve the build
```

After changing `frontend/app/types/api.ts`, update the Laravel resources and feature tests that
assert the same shapes.

## Troubleshooting

| Symptom                                            | Fix                                                                                         |
| -------------------------------------------------- | ------------------------------------------------------------------------------------------- |
| Front end shows "Can't reach the server"           | API not running, or the wrong `NUXT_PUBLIC_API_BASE_URL` (it must end in `/api`)            |
| Browser console shows CORS errors                  | Add the exact front-end origin (scheme, host and port) to `CORS_ALLOWED_ORIGINS` and reload |
| Everything returns 403                             | The user has no client assigned (Settings › Users), or the account is disabled              |
| `Another Nuxt dev server is already running`       | Stop the other `nuxt dev` for this folder, or set `NUXT_IGNORE_LOCK=1`                      |
| `composer install` fails with "Could not delete …" | Antivirus or Windows Search is scanning `vendor/`; run `composer install` again             |
| Tests refuse to run                                | Create `zonalytics_test`; never point tests at the app database                             |
