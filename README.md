# laravel-starter

Template for new Laravel apps built on the [elgiborsolution](https://github.com/elgiborsolution) packages.
Every package is installed from Packagist, wired, migrated and covered by a feature test suite that passes on
SQLite, MySQL 8.4 and PostgreSQL 16, so a new app starts green and you delete what you do not need.

## What's included

- Laravel 12, PHP 8.3 or 8.4 (`config.platform.php` is pinned to 8.3.0 so the lock installs on both; CI runs both), Passport 13 bearer tokens (`auth:api`).
- `App\Models\User` with `HasApiTokens` + `HasCustomRole`, `roles_id` and a nullable `tenant_id`
  (shared-DB tenant key read by approval-flow and whatsapp-meta).
- All packages, `^` the current major:

  | Package | Version | Notes |
  |---|---|---|
  | `elgibor-solution/laravel-authentication` | ^2.2 | login, `/api/me`, roles, permissions (`Gate::before` resolves `Module.Resource.Action`) |
  | `elgibor-solution/laravel-2fa` | ^2.2 | two-factor login challenge |
  | `elgibor-solution/laravel-accounting` | ^3.3 | GL, journals, fiscal close |
  | `elgibor-solution/laravel-inventory` | ^4.3 | stock, costing, kits, transfers; accounting + approval bridges |
  | `e-solution/laravel-approval-flow` | ^1.2 | not on Packagist: VCS repository in `composer.json` |
  | `elgibor-solution/laravel-form-builder` | ^2.2 | data sources (MySQL/PostgreSQL only) |
  | `elgibor-solution/laravel-report-builder` | ^2.2 | reports, exports (`maatwebsite/excel` installed for xlsx) |
  | `elgibor-solution/laravel-database-encryption` | ^2.1 | encrypted model attributes |
  | `elgibor-solution/laravel-payment-bni` | ^2.3 | VA + QRIS SNAP callbacks (publish-only migrations) |
  | `elgibor-solution/laravel-payment-bri` | ^3.3 | BRIVA + QRIS SNAP callbacks (publish-only migrations) |
  | `elgibor-solution/laravel-payment-bca` | ^2.2 | outbound SNAP client, no routes |
  | `elgibor-solution/laravel-whatsapp-meta` | ^2.3 | WhatsApp Cloud API + signed webhook |
  | `elgibor-solution/laravel-chatwoot` | ^2.1 | Chatwoot proxy (publish-only migrations) |
  | `elgibor-solution/laravel-botpress` | ^2.1 | Botpress client (publish-only migrations, fixed filenames) |
  | `elgibor-solution/laravel-delivery-gosend` | ^2.1 | GoSend + signed webhook |
  | `elgibor-solution/laravel-email` | ^2.3 | SendGrid sender + signed event webhook |
  | `elgibor-solution/laravel-loki-logging` | ^2.2 | `loki` log channel, `loki:persist` scheduled |

- Providers are auto-discovered. Package configs are **not** published (package defaults are merged);
  `config/approval-flow.php` only overrides `default_status_field` to `approval_status` (inventory needs it;
  the setting is global, so every approvable model's table needs an `approval_status` column).
  `config/auth.php` adds the Passport `api` guard, `config/logging.php` adds the `loki` channel,
  `routes/console.php` holds the package schedules (see Production).
- Published migrations: Passport (`oauth_*`), and the publish-only ones of bni, bri, chatwoot and botpress.
  All other packages load their migrations from `vendor/`.
- `database/seeders/DatabaseSeeder.php`: syncs every package permission
  (`authentication:sync-permissions`), creates an `Administrator` role holding all of them, and an admin user
  from `ADMIN_EMAIL` / `ADMIN_PASSWORD`. Idempotent.
- `php artisan app:setup` (in `routes/console.php`, run by `composer setup`): APP_KEY if missing, migrate,
  Passport keys if missing, Passport personal access client if missing, seed. Safe to re-run.
- `.env.example` lists every package env var (commented out, package defaults shown, no secrets).
- Tests (`tests/Feature`): route surface (no unauthenticated route except login/webhooks), permission
  denial per package, real Passport login + 2FA, BNI/BRI signed callbacks with idempotent replay, BCA signing,
  WhatsApp/GoSend/SendGrid webhook signatures, accounting close, inventory ↔ accounting/approval bridges, exact
  decimal money, reports without hidden-column leaks, encrypted columns, the setup seeder.
  Passport keys are generated in memory per test run; nothing secret is committed.
- `AGENTS.md` (project instructions for coding agents; `CLAUDE.md` imports it) and `.claude/settings.json`
  enabling the `esol@elgiborsolution` Claude Code plugin.
- GitHub Actions: tests on SQLite (PHP 8.3 and 8.4), MySQL 8.4 and PostgreSQL 16 (PHP 8.4), `composer validate --strict`,
  `composer audit`.

## Start a new app from this template

GitHub: **Use this template → Create a new repository**, then clone it. Or without GitHub's template feature:

```bash
git clone --depth 1 https://github.com/elgiborsolution/laravel-starter my-app
cd my-app && rm -rf .git && git init -b main
```

Then make it yours:

1. `composer.json`: set `name`, `description`, `license` (and `keywords`).
2. `AGENTS.md`: replace `<App name>` and the one-line description, drop the package rows you do not use.
3. `.env.example`: set `APP_NAME`; uncomment the package variables the app needs.
4. Remove the packages you do not need (below), then run the tests.
5. Replace `LICENSE` if the app is not Apache-2.0.

## Setup

Requirements: PHP 8.3 or 8.4 with `bcmath`, `intl`, `gd`, `zip`, `pdo_sqlite` / `pdo_mysql` / `pdo_pgsql`; Composer 2.

```bash
composer setup
```

does `composer install`, copies `.env.example` to `.env` (if missing) and runs `php artisan app:setup`.
Set `ADMIN_EMAIL` and `ADMIN_PASSWORD` (12+ characters) in `.env` before it (or re-run `php artisan db:seed`
afterwards) to get an admin user. Default database is SQLite (`database/database.sqlite`); for MySQL/PostgreSQL
set `DB_*` in `.env` first. Note: laravel-form-builder data sources work on MySQL/PostgreSQL only.

Then log in:

```bash
php artisan serve
curl -s -X POST http://127.0.0.1:8000/api/login -H 'Content-Type: application/json' \
  -d '{"email":"admin@example.com","password":"..."}'
```

After adding permissions to a config `permissions` key (or upgrading packages) run
`php artisan authentication:sync-permissions` (or `php artisan db:seed`, which also re-grants Administrator).

### Production

- `.env`: `APP_ENV=production`, `APP_DEBUG=false`, and an explicit `APP_KEY` (generate it once, keep it in your
  secret store: losing it makes encrypted data unreadable). With `APP_ENV=production`, `app:setup` refuses to
  generate `APP_KEY` or Passport keys and exits with an error instead.
- Passport keys: `PASSPORT_PRIVATE_KEY` / `PASSPORT_PUBLIC_KEY` (PEM contents) or both `storage/oauth-private.key`
  and `storage/oauth-public.key` (never in git).
- Run `php artisan app:setup` **before** `php artisan config:cache`, or export `ADMIN_*` as real environment
  variables: the seeder reads them with `env()`, which returns null once the config is cached.
- Run the scheduler (`php artisan schedule:run` every minute) and a queue worker. `routes/console.php` schedules:

  | Command | When | Package |
  |---|---|---|
  | `loki:persist` | every minute | loki-logging |
  | `approval:process-outbox --batch=50 --recover` | every minute | approval-flow |
  | `approval:check-sla` | every 5 minutes | approval-flow |
  | `approval:metrics-snapshot` | hourly | approval-flow |
  | `approval:anchor-audit`, `approval:purge-retained` | daily | approval-flow |
  | `whatsapp:broadcast-run` | every minute | whatsapp-meta |
  | `bni:reconcile` | `BNI_SCHEDULE_CRON` when `BNI_SCHEDULE_ENABLED=true` | payment-bni |
  | `advanced-reports:run-schedules` | every minute (registered by the package itself) | report-builder |

  Remove the lines of packages you remove.

## Tests

```bash
composer test                 # SQLite in memory
```

Against MySQL / PostgreSQL, point `DB_*` at an empty database (the env vars win over `phpunit.xml`):

```bash
DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_DATABASE=app_test DB_USERNAME=root DB_PASSWORD=secret php artisan test
DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_DATABASE=app_test DB_USERNAME=postgres DB_PASSWORD=secret php artisan test
```

Expected on SQLite: 4 form-builder tests skipped (MySQL/PostgreSQL only) and 1 encryption search test
incomplete (`whereEncrypted` is MySQL-only). On PostgreSQL the same encryption test is incomplete.

`tests/TestCase.php` helpers: `userWith(['Module.Resource.Action', ...])` (user with a role holding exactly those
permissions), `as($user, 'GET', 'api/...')` (request with a real Passport token). Test-only tables live in
`tests/database/migrations`. `TestCase::setUp()` calls `Http::preventStrayRequests()`: a test that would reach a real
host fails instead.

### Provider fakes

Never hit a real provider host or hand-roll signatures in app tests: each integration ships a fake (outbound calls,
real package code runs) and a builder for its signed inbound requests. All of them throw outside the `testing` env.

| Integration | Outbound fake | Inbound builder (`->send($this)`, `->toRequest()`) |
|---|---|---|
| BNI | `ESolution\BNIPayment\Testing\BniFake::fake()` | `BniCallback::vaPaid($billing)`, `qrisPaid($billing)` |
| BRI | `ESolution\BriPayments\Testing\BriFake::fake()`, `BriFake::client()` | `BriCallback::brivaPaid($log)`, `qrisPaid($log)` |
| BCA (outbound only) | `ESolution\BCAPayment\Testing\BcaFake::fake()` | — |
| WhatsApp | `ESolution\WhatsApp\Testing\WhatsAppFake::fake()` | `WhatsAppWebhook::delivered($message)`, `inboundText(...)` |
| GoSend | `ESolution\GoSend\Testing\GoSendFake::fake()` | `GoSendWebhook::delivered($delivery)`, ... |
| Email (SendGrid) | `ESolution\LaravelEmail\Testing\SendGridFake::fake()` | `SendGridWebhook::bounce($recipient)`, ... |
| Loki | `ESolution\LaravelLokiLogging\Testing\LokiFake::fake()` → `assertLogged()` | — |

Factories: `WhatsappAccount::factory()`, `WhatsappMessage::factory()`, `GoSendDelivery::factory()`,
`EmailTemplate::factory()`, `Broadcast::factory()`, `BroadcastRecipient::factory()`. Copy the pattern from
`tests/Feature/Examples/` (paid callback → app listener, WhatsApp send + delivered webhook, email send + webhook,
GoSend booking + webhook, Loki `assertLogged`); the full API is in each package's README "Testing" / AGENTS.md.
Rejection tests: `->withSecret('wrong')` / `->unsigned()` (WhatsApp), `->withToken('wrong')` / `->withoutToken()`
(GoSend), `->withInvalidSignature()` / `->unsigned()` (SendGrid), or tamper the `toRequest()` body (BNI/BRI).

## Removing a package

1. `composer remove <package>`
2. Delete its tests: `grep -rlE '<Namespace>|<route prefix>' tests/` (table below). Some files cover several
   packages: delete only the affected test methods. Remove its entries from `RouteSurfaceTest::PUBLIC_ALLOW`
   and the webhook list in `test_unsigned_webhooks_are_rejected`, and its row in `AuthTest::adminRoutes()`.
3. Published migrations (bni, bri, chatwoot, botpress): delete them only if they never ran in a shared
   environment; otherwise keep them, or add a new migration that drops the tables.
4. Remove its block from `.env.example`, its row from `AGENTS.md`, and any wiring listed above
   (`config/approval-flow.php`, `loki` channel, its schedule lines in `routes/console.php`).
5. `composer test`.

| Package | Namespace / routes in tests |
|---|---|
| 2fa | `ESolution\Laravel2FA`, `AuthTest::test_two_factor_*` |
| accounting | `ESolution\LaravelAccounting`, `api/accounting` (also used by `SetupSeederTest` and the 2FA test as a guarded route: swap for another) |
| inventory | `ESolution\Inventory`, `tests/Concerns/InventoryFixtures.php` |
| approval-flow | `ESolution\ApprovalFlow`, `api/approval-admin`, `config/approval-flow.php` |
| form-builder / report-builder | `ReportBuilderFormBuilderTest`, `api/data-source`, `api/advanced-reports`, `maatwebsite/excel` |
| database-encryption | `DatabaseEncryptionTest`, `tests/Models/Customer.php`, test migration `create_test_customers_table` |
| payment-bni / payment-bri | `ESolution\BNIPayment`, `ESolution\BriPayments` (`PaymentsTest`), `bni/`, `bri/` |
| payment-bca | `BcaPaymentTest` |
| whatsapp-meta | `WhatsAppTest`, `whatsapp/` |
| chatwoot / botpress | `ChatwootBotpressTest` |
| delivery-gosend / email / loki-logging | `GoSendEmailLokiTest` (one method each), `gosend/`, `laravel-email/` |

laravel-authentication (and Passport) is the base of the permission model and `tests/TestCase.php`; keep it.

## Upgrade policy

Package constraints are `^` the current major, so `composer update` takes minor and patch releases only.

```bash
composer update
php artisan vendor:publish --tag=bni-migrations --tag=bri-migrations --tag=chatwoot-migrations --tag=botpress-migrations   # new publish-only migrations; existing files are kept
php artisan migrate
php artisan authentication:sync-permissions
composer test
```

Commit `composer.lock` only when the suite passes. (botpress >= 2.1.1 publishes fixed filenames, so
re-publishing it is safe.) A new major (or Laravel 13) is a deliberate change: read each package's CHANGELOG "Upgrading"
section, bump the constraint, and run the tests on all three databases (CI does).

## License

Apache-2.0, see [LICENSE](LICENSE).
