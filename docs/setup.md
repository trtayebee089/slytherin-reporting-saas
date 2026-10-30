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
copy .env.example .env     # mocks on by default
corepack pnpm dev          # http://localhost:3000
```

| Variable                   | Mock mode | Real API                    |
| -------------------------- | --------- | --------------------------- |
| `NUXT_PUBLIC_USE_MOCKS`    | `true`    | `false`                     |
| `NUXT_PUBLIC_API_BASE_URL` | empty     | `http://127.0.0.1:8001/api` |

Restart `pnpm dev` after changing `.env`. To keep both modes side by side, put the real-API values
in `.env.api` and run `corepack pnpm dev --port 3001 --dotenv .env.api`.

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
| `SEED_DEMO_DATA`                              | `true` to load demo clients and metrics (local only)                        |
| `IMPORT_MAX_FILE_BYTES`, `IMPORT_MAX_ROWS`    | Data Feeder upload limits (defaults 20 MB, 100,000 rows)                    |
| `AUTH_INVITE_EXPIRE_MINUTES`                  | Invitation link lifetime (default 4320 = 72 h); password resets stay 60 min |

Migrate and seed:

```powershell
php artisan migrate --seed                 # reference data (+ demo data if SEED_DEMO_DATA=true)
php artisan migrate:fresh --seed           # rebuild from scratch (drops every table)
```

Updating an existing database (for example to add the Data Feeder tables) only needs the
additive `php artisan migrate`; it does not touch existing data.

The demo seed loads three fictional clients with about three years of synthetic daily metrics,
90 days of campaign detail, inventory, goals, workspace content and 9 demo users. It takes a few
minutes on MariaDB for Windows. Demo sign-in: e.g. `admin@zonalytics.test` (admin),
`ayesha@zonalytics.test` (team lead), `tanvir@zonalytics.test` (analyst),
`founder@wavesrx.test` (client viewer). The password is `DemoSeeder::PASSWORD` in
`database/seeders/DemoSeeder.php`. Demo data is refused in production.

Without demo data, create a first admin with Tinker:

```powershell
php artisan tinker
>>> App\Models\User::create(['name' => 'Your Name', 'email' => 'you@company.com', 'password' => 'a-strong-password-1', 'role' => 'admin', 'status' => 'active']);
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

## 5. Connect the front end to the API

`saas/frontend/.env`:

```
NUXT_PUBLIC_USE_MOCKS=false
NUXT_PUBLIC_API_BASE_URL=http://127.0.0.1:8001/api
```

Restart `corepack pnpm dev`, open http://localhost:3000 and sign in with a real account. The
"Demo data" badge disappears and the role switcher in the user menu is hidden (the server
enforces roles).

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
corepack pnpm test                       # Vitest unit tests (CSV safety, mock CSV parser)
corepack pnpm build                      # production build in .output/
corepack pnpm preview                    # serve the build
```

Refresh the mock-contract fixtures after changing `frontend/app/types/api.ts` (front end running
in mock mode on port 3000):

```powershell
cd saas/backend
node tests/Fixtures/capture-mock.mjs http://localhost:3000/api/mock
```

## Troubleshooting

| Symptom                                            | Fix                                                                                         |
| -------------------------------------------------- | ------------------------------------------------------------------------------------------- |
| Front end shows "Can't reach the server"           | API not running, or the wrong `NUXT_PUBLIC_API_BASE_URL` (it must end in `/api`)            |
| Browser console shows CORS errors                  | Add the exact front-end origin (scheme, host and port) to `CORS_ALLOWED_ORIGINS` and reload |
| Everything returns 403                             | The user has no client assigned (Settings › Users), or the account is disabled              |
| `Another Nuxt dev server is already running`       | Stop the other `nuxt dev` for this folder, or set `NUXT_IGNORE_LOCK=1`                      |
| `composer install` fails with "Could not delete …" | Antivirus or Windows Search is scanning `vendor/`; run `composer install` again             |
| Tests refuse to run                                | Create `zonalytics_test`; never point tests at the app database                             |
