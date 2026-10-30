# ZONALYTICS API (Laravel)

REST API for the ZONALYTICS dashboard in `../frontend`. It implements the contract in
`../frontend/app/types/api.ts` with Sanctum bearer-token authentication, role permissions,
strict client (tenant) isolation and MySQL persistence.

- Setup and commands: [../docs/setup.md](../docs/setup.md)
- Architecture, auth model, tenancy, data model: [../docs/architecture.md](../docs/architecture.md)
- Every endpoint and its status: [../docs/api-contract.md](../docs/api-contract.md)
- Data Feeder (imports, COGS, fees): [../docs/data-feeder.md](../docs/data-feeder.md)
- Audit findings and remaining risks: [../docs/audit-2026-10-29.md](../docs/audit-2026-10-29.md)

```powershell
composer install
copy .env.example .env
php artisan key:generate
php artisan migrate --seed
php artisan serve --host=127.0.0.1 --port=8001
php artisan test
```

Where things live:

| Path                              | Contents                                                                                    |
| --------------------------------- | ------------------------------------------------------------------------------------------- |
| `routes/api.php`                  | All endpoints with their permission middleware                                              |
| `app/Http/Requests`               | Validation; `ClientScopedRequest` / `ReportRequest` resolve and authorize `?client=`        |
| `app/Http/Controllers/Api`        | Thin controllers                                                                            |
| `app/Services`                    | Response builders per domain (Reporting/*, Collaboration/*, Settings, Meta)                  |
| `app/Support/Reporting`           | Period maths, SQL aggregation (`MetricsRepository`), derived metrics (`Facts`), `ReportQuery` |
| `app/Enums/Role.php`              | Role → permission map (mirrors `frontend/app/config/permissions.ts`)                        |
| `app/Policies/UserPolicy.php`     | Who may manage whom                                                                         |
| `app/Actions/EvaluateAlerts.php`  | Alert rule engine (`php artisan alerts:evaluate`)                                           |
| `database/seeders/DemoSeeder.php` | Local-only synthetic demo data                                                              |
| `tests/Feature/MockContractTest.php` | Real responses vs captured mock responses                                                |
| `config/data_feeder.php`          | Import types, source aliases, markets, fee categories, upload limits                       |
| `app/Services/DataFeeder`         | `ImportService` (upload → preview → confirm), `CostService` (effective-dated COGS), `FeeService`, `AuditLogger` |
| `app/Support/Import`              | `UploadInspector` (file safety), `SheetReader` (OpenSpout), `ValueParser` (strict parsing)  |
