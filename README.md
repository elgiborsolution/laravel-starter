# laravel-starter

Template for new Laravel apps built on the [elgiborsolution](https://github.com/elgiborsolution) packages.
Every package is installed from Packagist, wired, migrated and covered by a feature test suite that passes on
SQLite, MySQL 8.4 and PostgreSQL 16, so a new app starts green and you delete what you do not need.

## What's included

- Laravel 12, PHP 8.3 or 8.4 (`config.platform.php` is pinned to 8.3.0 so the lock installs on both; CI runs both), Passport 13 bearer tokens (`auth:api`).
- `App\Models\User` with `HasApiTokens` + `HasCustomRole`, `roles_id` and a nullable `tenant_id`
  (shared-DB tenant key: every package asks `ElgiborSolution\Support\Tenancy\TenantResolver`, which reads
  `ELGIBOR_TENANT_USER_ATTRIBUTE`, default `tenant_id`).
- `nesbot/carbon` `^3.17` is required directly (security advisories on older 3.x).
- All packages, `^` the current major:

  | Package | Version | Notes |
  |---|---|---|
  | `elgibor-solution/laravel-support` | ^1.3 | shared contracts: response envelope, `TenantResolver`, `PaymentReceived`, `LegacyConfig`, `Sequence` document numbers, `HasLifecycle` status lifecycle, `IndonesianRegionCode` rule |
  | `elgibor-solution/laravel-authentication` | ^3.2 | login, `/api/me`, roles, permissions (`Gate::before` resolves `Module.Resource.Action`), menu (`/api/me/menu`, `authentication:sync-menu`), `UserProvisioner` + activation codes (`POST api/activate`) |
  | `elgibor-solution/laravel-attachments` | ^1.0 | private tenant-scoped files, signed downloads (disk `attachments`, Gate `attachments.view`) |
  | `elgibor-solution/laravel-documents` | ^1.0 | invoice / receipt / quotation / delivery note / PO to HTML, PDF (dompdf), ESC/POS |
  | `elgibor-solution/laravel-2fa` | ^2.3 | two-factor login challenge |
  | `elgibor-solution/laravel-accounting` | ^5.3 | GL (Buku Besar), Indonesian CoA templates + account roles, journals, tax (PPN/PPh, Coretax codes), SAK statements, period/year close, AR/AP subledger, bank reconciliation (reopen), fixed assets, budgets, FX, closing runs, combined reports; `accounting:install` / `accounting:doctor` |
  | `elgibor-solution/laravel-inventory` | ^4.6 | stock, costing, kits, transfers; accounting + approval bridges; opt-in auto-numbering (`inventory.numbering`) |
  | `e-solution/laravel-approval-flow` | ^2.1 | approval workflows (note the `e-solution` vendor): checklist, return for revision + resubmit, per-step permission, timeline `GET api/approval/subjects/{type}/{id}` |
  | `elgibor-solution/laravel-form-builder` | ^3.0.1 | data sources (MySQL/PostgreSQL only); 3.0.1 enforces each API Builder config's `permission` |
  | `elgibor-solution/laravel-report-builder` | ^3.0 | reports, exports (`maatwebsite/excel` installed for xlsx) |
  | `elgibor-solution/laravel-database-encryption` | ^3.0 | encrypted model attributes |
  | `elgibor-solution/laravel-payment-bni` | ^3.0 | VA + QRIS SNAP callbacks, `BniBillingPaid` implements `PaymentReceived` (publish-only migrations) |
  | `elgibor-solution/laravel-payment-bri` | ^4.0 | BRIVA + QRIS SNAP callbacks, `BrivaPaymentPaid` / `QrisPaymentPaid` implement `PaymentReceived` (publish-only migrations) |
  | `elgibor-solution/laravel-payment-bca` | ^2.4 | outbound SNAP client, no routes |
  | `elgibor-solution/laravel-whatsapp-meta` | ^3.1 | WhatsApp Cloud API + signed webhook; notification channel `whatsapp` |
  | `elgibor-solution/laravel-chatwoot` | ^3.0 | Chatwoot proxy (publish-only migrations) |
  | `elgibor-solution/laravel-botpress` | ^3.0 | Botpress client (publish-only migrations, fixed filenames) |
  | `elgibor-solution/laravel-delivery-gosend` | ^3.0 | GoSend + signed webhook |
  | `elgibor-solution/laravel-email` | ^3.1 | SendGrid sender + signed event webhook; notification channel `esolution-email` |
  | `elgibor-solution/laravel-loki-logging` | ^3.0 | `loki` log channel (config key `loki`), `loki:persist` scheduled |

- Providers are auto-discovered. Package configs are **not** published (package defaults are merged);
  `config/approval-flow.php` only overrides `default_status_field` to `approval_status` (inventory needs it;
  the setting is global, so every approvable model's table needs an `approval_status` column).
  `config/auth.php` adds the Passport `api` guard, `config/logging.php` adds the `loki` channel,
  `routes/console.php` holds the package schedules (see Production).
- Building blocks wired for app code (details in "Recipes" below): `Sequence` numbers, private attachments
  (`config/filesystems.php` disk `attachments`, `config/attachments.php`, Gate `attachments.view` in
  `AppServiceProvider`), documents (no config needed), the app menu (`config/authentication.php` → `menu`) and an
  example notification (`app/Notifications/InvoiceIssued.php`, channels `whatsapp` + `esolution-email`).
- Package conventions you get with these majors (details in each package's README / UPGRADE.md):
  - **Response envelope, opt-in:** `ELGIBOR_RESPONSE_ENVELOPE=true` makes every package API route answer
    `{status, message, data, errors}` (+ `meta` on paginated lists) and render its errors the same way. Default off:
    package responses keep their previous bodies. Host routes and webhooks never change.
  - **Tenancy:** a tenant named by `X-Tenant` / `{tenantId}` on a package route is accepted only when the
    `elgibor.tenant-access` Gate allows it, or (no Gate, the default here) when it equals the user's `tenant_id`;
    else 403. Define `Gate::define('elgibor.tenant-access', fn ($user, string $tenantId) => ...)` in
    `AppServiceProvider` if users may act in several tenants. Defining it replaces the own-tenant rule, so it must allow
    the user's own tenant too: `fn ($user, string $t) => $t === (string) $user->tenant_id || <your membership check>`.
    Jobs and commands name their tenant with `app(TenantResolver::class)->runAs($tenantId, fn () => ...)`.
  - **Routes:** each package with routes reads `config('<key>.routes')` = `enabled`, `prefix`, `middleware`
    (`webhook_middleware` for callbacks). Defaults keep the URLs used here; override with a small config file.
  - **Legacy config fails loudly:** a removed or renamed config key or env var (e.g. `config/l3.php`,
    `config/laravelDatabaseEncryption.php`, a published config without `routes.prefix`) throws
    `LegacyConfigException` at boot, `route:cache` and `migrate`; only maintenance commands and the package's own
    `<pkg>:install` merely warn, so you can fix it.
  - **`<pkg>:install`** per package (table below).
- Published migrations: Passport (`oauth_*`), and the publish-only ones of bni, bri, chatwoot and botpress.
  All other packages load their migrations from `vendor/`.
- `database/seeders/DatabaseSeeder.php`: syncs every package permission
  (`authentication:sync-permissions`) and the config menu items (`authentication:sync-menu`), creates an `Administrator` role holding all of them, and an admin user
  from `ADMIN_EMAIL` / `ADMIN_PASSWORD`. Idempotent.
- `php artisan app:setup` (in `routes/console.php`, run by `composer setup`): APP_KEY if missing, migrate,
  Passport keys if missing, Passport personal access client if missing, seed. Safe to re-run.
- `.env.example` lists every package env var (commented out, package defaults shown, no secrets).
- Tests (`tests/Feature`): route surface (no unauthenticated route except login/webhooks), permission
  denial per package, real Passport login + 2FA, BNI/BRI signed callbacks with idempotent replay, BCA signing,
  WhatsApp/GoSend/SendGrid webhook signatures, accounting close, inventory ↔ accounting/approval bridges, exact
  decimal money, reports without hidden-column leaks, encrypted columns, the setup seeder, and
  `PackageContractsTest` (every `<pkg>:install` registered, envelope off/on, foreign `X-Tenant` → 403),
  attachment upload + download authorization (`AttachmentsTest`), the menu tree, and
  `Examples/InvoiceIssueTest` (Sequence number → PDF → attachment → WhatsApp + email notification).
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

does `composer install`, copies `.env.example` to `.env` (if missing) and runs `php artisan app:setup`
(migrate, Passport client, `accounting:install`, permissions + menu + admin seed).
Set `ADMIN_EMAIL` and `ADMIN_PASSWORD` (12+ characters) in `.env` before it (or re-run `php artisan db:seed`
afterwards) to get an admin user. Default database is SQLite (`database/database.sqlite`); for MySQL/PostgreSQL
set `DB_*` in `.env` first. Note: laravel-form-builder data sources work on MySQL/PostgreSQL only.

Accounting: `app:setup` runs `php artisan accounting:install --no-interaction`, which seeds the chart of accounts
template chosen by `ACCOUNTING_COA_INDUSTRY` / `_ENTITY` / `_TIER` (default `dagang` / `pt` / `sak_ep`; set them in
`.env` before the first setup), the account roles (Pemetaan Akun), services and tax codes (insert-missing, safe to
re-run), syncs the `Accounting.*` permissions and runs `php artisan accounting:doctor` (setup fails when the doctor
reports an error; warnings such as "cache store without tags" do not fail it). The first run publishes
`config/accounting.php`; keep it only if you change values (its `permissions` block replaces the package's as a
whole, so re-copy it after each accounting upgrade). `--chart=template` is the default; an app that brings its own
chart runs `php artisan accounting:install --chart=none` instead, then `accounting:coa:import`, `accounting:roles:map`
and `accounting:doctor` (package `docs/coa.md`). Post through roles and services
(`journalByMapping()`), never hard-coded account codes; see `vendor/elgibor-solution/laravel-accounting/docs/coa.md`.

Then log in:

```bash
php artisan serve
curl -s -X POST http://127.0.0.1:8000/api/login -H 'Content-Type: application/json' \
  -d '{"email":"admin@example.com","password":"..."}'
```

After adding permissions to a config `permissions` key or menu items to a `menu` key (or upgrading packages) run
`php artisan authentication:sync-permissions` and `php artisan authentication:sync-menu` (or `php artisan db:seed`,
which runs both and re-grants Administrator).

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
- Dev only: `elgibor-solution/laravel-module-kit` ^1.1 (`php artisan esol:make-module`, see
  [Generate a module in 5 minutes](#generate-a-module-in-5-minutes)). Install it with
  `composer require --dev elgibor-solution/laravel-module-kit:^1.1`.

## Recipes

Use the package for each of these; never hand-roll them in app code.

- **Document numbers** (invoice, PO, receipt): `ElgiborSolution\Support\Numbering\Sequence::next('INV/{YEAR}/{MONTH}/{SEQ:4}', date: Carbon::parse($date))`
  (`date:` takes a Carbon instance, `?CarbonInterface`)
  inside the `DB::transaction` that saves the record (gapless; outside a transaction it throws
  `SequenceOutsideTransactionException`). Per tenant (`TenantResolver::current()`; jobs use `runAs()`). Never
  `max(number) + 1`. laravel-inventory numbers its own documents when `inventory.numbering.enabled` is true.
  - Keep that transaction short (the counter row is locked until commit): number + save only, with retries
    (`DB::transaction($fn, 3)`). Render/store the PDF and send notifications **after** it returns (or `->afterCommit()`),
    as in `tests/Feature/Examples/InvoiceIssueTest.php`.
  - Column: multi-tenant → `tenant_id` NOT NULL + `unique(['tenant_id', 'number'])` (each tenant has its own series, so
    numbers repeat across tenants; a nullable `tenant_id` gives no uniqueness because NULLs are distinct). Single-tenant
    apps: `unique('number')`.
  - Tests: `RefreshDatabase` wraps every test in a transaction, so a call **without** `DB::transaction` passes in tests
    and throws in production. Review for it; `tests/Feature/SequenceOutsideTransactionTest.php` shows the real
    behaviour on a migrated database without the wrapping transaction.
- **File uploads**: add `ElgiborSolution\Attachments\Concerns\HasAttachments` to the model, then
  `$model->attach($file, 'collection')` or the upload API (`POST api/attachments`: list the model in
  `attachments.attachables` and define the Gate `attachments.create`). Files go to the private `attachments` disk;
  downloads are signed URLs (`AttachmentManager::temporaryUrl()`) checked against the tenant and the Gate
  `attachments.view` (`AppServiceProvider`: same tenant AND the user may `view` the record the file belongs to; add a
  policy per attachable model, without one nobody can download; the uploader gets no shortcut, so losing access to the
  record removes access to its files). Authorize the record before `attach()`. Direct-to-S3 uploads: `POST api/attachments/presign` returns a presigned POST form (`fields` + `file`), then
  `POST api/attachments/{id}/complete`. Never the `public` disk.
- **Invoice / receipt print**: `ElgiborSolution\Documents\Facades\Documents::make('invoice', $data)` →
  `->pdf()`, `->download()`, `->store($model, 'invoices')` (into attachments), `->escpos()` for thermal printers.
  Totals are verified (bcmath strings). Branding from `config/documents.php` (`documents:install`) or per tenant
  (`DOCUMENTS_BRANDING_DRIVER=database`). Templates: `php artisan vendor:publish --tag=documents-views`.
- **Menu**: items in `config/authentication.php` → `menu` (`key`, `label`, `parent`, `route`/`url`, `permission`),
  `php artisan authentication:sync-menu`; frontends read `GET api/me/menu`. A hidden item is not authorization.
- **WhatsApp / email to a user or customer**: a queued Laravel Notification with `via()` → `['whatsapp',
  'esolution-email']`, `toWhatsApp()` returning `WhatsAppMessage` (pass `->tenant($key)` for queued multi-tenant
  sends) and `toEsolutionEmail()` returning `EmailMessage` (`app/Notifications/InvoiceIssued.php`). Notifiables route
  with `routeNotificationForWhatsApp()` / `routeNotificationForEsolutionEmail()` (or the `email` attribute).

## Generate a module in 5 minutes

A CRUD + approval + lifecycle module (like a "Pendaftaran Salesman Baru" registration) comes from one YAML spec:
`php artisan esol:make-module` (laravel-module-kit, dev dependency) writes the migration, model, factory,
FormRequests, controller, API resource, policy, routes, config (permissions + menu), notifications, approval
listener, workflow seeder, feature tests and an OpenAPI fragment. The generated code is plain Laravel on the
package primitives and is committed and reviewed like any other code. `modules/salesman.yaml` is a complete
example. The full spec format and the generated HTTP contract are in
`vendor/elgibor-solution/laravel-module-kit/README.md`. The JSON Schema is
`vendor/elgibor-solution/laravel-module-kit/resources/module-spec.schema.json`.

1. **Spec.** Copy `modules/salesman.yaml` to `modules/<name>.yaml` and edit it: `module`/`resource` (permission
   segments), `model`, `table`, `fields`, `attachments`, `workflow.stages`, `lifecycle`, `on_approved.provision_user`,
   `notifications`, `menu`. Every `type: lookup` model must exist and have a factory (`HasFactory`) before you
   generate. The example needs `App\Models\Company` and `App\Models\Branch`, which this starter does not ship: write
   your own, or copy laravel-module-kit's `fixture/app` and `fixture/database` folders (from the GitHub repository;
   they are not in the Composer package).
2. **Check, then generate.** `provision_user` is checked against the `users` table, so migrate first:

   ```bash
   php artisan migrate
   php artisan esol:make-module modules/salesman.yaml --dry-run   # validates the whole spec, lists files, writes nothing
   php artisan esol:make-module modules/salesman.yaml             # writes the files, registers the provider in bootstrap/providers.php
   ```

   Spec errors carry their path (`fields[7].lookup.depends_on: ...`). A second run writes nothing. A file you have
   edited is only overwritten with `--force`.
3. **Migrate, permissions, menu, workflow.**

   ```bash
   php artisan migrate
   php artisan authentication:sync-permissions
   php artisan authentication:sync-menu
   php artisan db:seed --class=SalesmanWorkflowSeeder   # only when the spec has a workflow
   ```

   `menu.parent` must name an existing menu item key (`Team` becomes `team`). Otherwise `sync-menu` warns and shows the item at
   the top level. Grant the new permissions (`DataSales.Salesmen.View`, `...ApproveHrd`, `...Idle`, ...) to roles.
   A `requester_superior` stage needs `ESolution\ApprovalFlow\ApprovalFlow::resolveSuperiorUsing(fn (string
   $requesterId, ...) => ...)` in `AppServiceProvider::boot()` (the command reminds you).
4. **Tests.** `php artisan test tests/Feature/Modules` (or `--filter=SalesmanTest`). The generated test covers auth,
   403 per permission, cross-tenant 404, validation, per-tenant unique, filters, the query-count guard, export,
   attachments, lifecycle and the whole approval flow. CI generates `modules/salesman.yaml` and runs these tests
   on SQLite, MySQL and PostgreSQL.
5. **Frontend.** `@elgiborsolution/ui` 0.5.0 adds an Angular schematic that reads the same spec. In the
   Angular workspace, with the spec copied there:
   `ng generate @elgiborsolution/ui:module --spec modules/salesman.yaml --path src/app/salesmen`. It generates
   the list (a tab per status), form, detail with the approval panel and lifecycle actions, API service, routes,
   guard and specs.

**Approval events: outbox or `events.sync`.** The generated approval listener (lifecycle start, user
provisioning, notifications) receives approval-flow events. By default (`approval-flow.events.sync` = false)
they go through the outbox, so the scheduler must run `approval:process-outbox` (already in `routes/console.php`,
every minute). Until it runs, an approved record stays without lifecycle state or user account. Set `'events' =>
['sync' => true]` in `config/approval-flow.php` to dispatch them in-process right after the commit. The outbox
row is still written and retried by the worker if a listener throws, so keep the schedule either way.

**Customising.** Put business rules the spec cannot express in your own classes: listeners on the package events
(`ElgiborSolution\Support\Lifecycle\LifecycleTransitioned`, `ESolution\ApprovalFlow\Events\ApprovalCompleted` /
`ApprovalRejected` / `ApprovalReturned`, `ElgiborSolution\Authentication\Events\UserProvisioned`), observers, or extra routes in your own files. Generated files carry a
`Generated by esol:make-module` line. Regenerating with `--force` rewrites them whole, so any edit you make in
one is yours to carry forward (review `git diff`). After a migration has shipped, change the schema with a new
migration, not by regenerating.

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
| Attachments | `ElgiborSolution\Attachments\Testing\AttachmentsFake::fake()` → `assertStored()`, `assertDownloaded()` | — |
| Documents | `ElgiborSolution\Documents\Testing\DocumentsFake::fake()` → `assertRendered('invoice', fn ($data) => ...)` | — |
| Sequence | `ElgiborSolution\Support\Numbering\Sequence::fake()` → `assertIssued('INV/2026/12/0001')` (or the real table, as in `InvoiceIssueTest`) | — |
| Menu | `ElgiborSolution\Authentication\Testing\MenuFake::fake($tree)` | — |
| Notifications | `WhatsAppFake` → `assertNotificationSent(Notif::class, $to)`, `SendGridFake` → `assertNotificationSent(Notif::class, $to)` | — |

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
| attachments | `AttachmentsTest`, `ElgiborSolution\Attachments`, `config/attachments.php`, the `attachments` disk and Gate (`AppServiceProvider`), `tests/Models/Order.php`, `tests/Policies/OrderPolicy.php` |
| documents | `ElgiborSolution\Documents`, `Examples/InvoiceIssueTest`, `AuthTest::adminRoutes()` row |

laravel-authentication (and Passport) is the base of the permission model and `tests/TestCase.php`; keep it.

## Install commands

Each package has an idempotent `<pkg>:install` command: it publishes the package's config (and its publish-only
migrations / views), never migrates, never edits `.env`, keeps files you already have unless `--force`, and prints
the remaining steps (permissions, env vars, schedules). This template already did those steps, but keeps **no**
published package configs (defaults are merged; see `config/approval-flow.php`), so after running a command here
delete the copied `config/<key>.php` again unless you change values, and keep only the keys you override.
Use the command when you add a package back to an app, or to get fresh publish-only migrations after an upgrade.

| Package | Command | Publishes |
|---|---|---|
| authentication | `authentication:install` | config, migrations; also sets up Passport, the `api` guard and the `User` traits (done here) |
| 2fa | `2fa:install` | config |
| accounting | `accounting:install` | config, then migrates, seeds the CoA template + roles + services + tax codes, syncs permissions and runs `accounting:doctor` (run by `app:setup`) |
| inventory | `inventory:install` | config (then `inventory:validate-config`) |
| approval-flow | `approval:install` | config (schedules: `routes/console.php`) |
| form-builder | `datasources:install` | config, `app/Runtime/AppRuntimeVariableRegistry.php` if missing |
| report-builder | `advanced-reports:install` | config, views |
| database-encryption | `database-encryption:install` | config |
| payment-bni | `bni:install` | config, migrations |
| payment-bri | `bri:install` | config, migrations |
| payment-bca | `bca:install` | config |
| whatsapp-meta | `whatsapp:install` | config |
| chatwoot | `chatwoot:install` | config |
| botpress | `botpress:install` | config, migrations |
| delivery-gosend | `gosend:install` | config |
| email | `laravel-email:install` | config |
| attachments | `attachments:install` | config (this template keeps only `config/attachments.php` with the disk) |
| documents | `documents:install` | config (branding defaults), prints the permissions |
| loki-logging | `loki:install` | config (prints the `loki` channel snippet, wired in `config/logging.php` here) |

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
re-publishing it is safe.) A new major (or Laravel 13) is a deliberate change: read each package's `UPGRADE.md`,
bump the constraint, and run the tests on all three databases (CI does).

### Apps started from an older version of this template

**laravel-accounting 4 -> 5 (template of 2026-12-30):**

1. `composer require elgibor-solution/laravel-accounting:^5.0 -W`, then `php artisan migrate` (non-destructive; one
   migration backfills `acc_daily_balances` from every posted journal, and on MySQL/PostgreSQL the ledger triggers need
   the TRIGGER privilege, else set `ACCOUNTING_DATABASE_GUARDS=false` first).
2. A 4.x chart is not replaced: classify it and map the account roles with `php artisan accounting:coa:migrate
   --map=vendor/elgibor-solution/laravel-accounting/database/seeders/data/coa/legacy-4x-map.csv --dry-run` (then
   without `--dry-run`), then `php artisan accounting:install --no-interaction` (adds tax codes and `TAX_*` services)
   until `php artisan accounting:doctor` reports no error.
3. `php artisan authentication:sync-permissions` (new `Accounting.*` permissions), `composer test`.
4. Behaviour to check (package `UPGRADE.md`): reversed journals get status `reversed`; reusing an idempotency key with
   another payload is 409; `source_type` `YEAR_END_CLOSING` / `MANUAL_JOURNAL` / `OPENING_BALANCE` are reserved; new
   messages are Indonesian by default (`ACCOUNTING_LOCALE=en`); tests that look up 4.x account codes (`1001`, `4001`,
   ...) must use roles (`AccountRoleService::resolve('kas')`).

**laravel-accounting 5.0 -> 5.3 (template of 2026-12-31):** no PHP API or route break.

1. `composer require elgibor-solution/laravel-accounting:^5.3 elgibor-solution/laravel-inventory:^4.6 -W`.
2. `php artisan migrate` (stancl: also `tenants:migrate`): 5.1 subledger / bank reconciliation / fixed assets /
   budgets / exchange-rate tables, 5.2 `acc_period_reopen_histories` and `acc_closing_runs` (central), 5.3
   `acc_bank_reconciliation_reopen_histories`. All rerun-safe.
3. `php artisan accounting:install --no-interaction`: adds the 5.1 FX template accounts and roles, syncs the new
   permissions and backfills AR/AP open items (up to 5000 journals; above that run
   `php artisan accounting:open-items:backfill` off-hours).
4. A published `config/accounting.php` keeps its `permissions` block as a whole: copy the new keys from the package
   config (`receivables`, `payables`, `open_items`, `bank_reconciliations` incl. `reopen`, `fixed_assets`, `budgets`,
   `exchange_rates`, `fx`, `closing_runs`, `consolidated_reports`) or those routes deny. Multi-tenant apps set
   `exports.tenants` and `consolidation.tenants` (package `UPGRADE.md`).
5. `FX_REVALUATION` / `FX_REVALUATION_REVERSAL` are now reserved `source_type`s; `composer test`.

**From the 2026-12-27 template (Phase E module generator, 2026-12-28):**

1. `composer require e-solution/laravel-approval-flow:^2.1 elgibor-solution/laravel-support:^1.3
   elgibor-solution/laravel-authentication:^3.2 elgibor-solution/laravel-form-builder:^3.0.1 -W`. Then, for the generator,
   `composer require --dev elgibor-solution/laravel-module-kit:^1.1`.
2. `php artisan migrate` (approval-flow `options` columns and the `returned` state, `elgibor_lifecycle_history`,
   `user_provisions` / `user_activations`, form-builder `api_permissions` index), then
   `php artisan authentication:sync-permissions`.
3. Allow-list `POST api/activate` and `POST api/activate/resend` (public, rate-limited) if you keep a route-surface
   test like `tests/Feature/RouteSurfaceTest.php`.
4. Behaviour changes to check: form-builder API Builder configs with a `permission` now require it at runtime;
   approval-flow gives no task to approvers of another tenant and answers stale actions with 409; login refuses
   users with a pending activation. Each package's `UPGRADE.md` has the details.

**From the 2026-12-26 template (Phase D building blocks, 2026-12-27):**

1. `composer require elgibor-solution/laravel-support:^1.2 elgibor-solution/laravel-authentication:^3.1
   elgibor-solution/laravel-inventory:^4.5 elgibor-solution/laravel-whatsapp-meta:^3.1 elgibor-solution/laravel-email:^3.1
   elgibor-solution/laravel-attachments:^1.0 elgibor-solution/laravel-documents:^1.0 -W`
2. `php artisan migrate` (`elgibor_sequences`, `menu_items`, `attachments`, `document_brandings`, `document_templates`).
3. Copy the `attachments` disk (`config/filesystems.php`), `config/attachments.php` and the `attachments.view` Gate
   (`AppServiceProvider`); add `authentication:sync-menu` next to `sync-permissions` in your seeder / deploy.
4. `php artisan authentication:sync-permissions && php artisan authentication:sync-menu`, `composer test`.
5. Notes:
   - inventory 4.5's migration adds `inv_documents.document_no` with a unique index per organization. PostgreSQL builds
     it `CONCURRENTLY` (re-runnable after an interruption); on MySQL/MariaDB it is online but takes a brief metadata lock
     that waits for open transactions, and can be slow on a big `inv_documents`: run it outside peak hours.
   - laravel-documents caches fonts in `storage/fonts/documents` (`DOCUMENTS_FONT_CACHE`): it must be writable by the
     web and queue users; add `/storage/fonts` to `.gitignore`.
   - The menu config is optional: without `menu` items `sync-menu` stores nothing and `api/me/menu` returns an empty tree.

**From templates before 2026-12-26:**

The template moved to the coordinated majors of 2026-12-26 (versions in the table above; `laravel-support` ^1.1,
PHP ^8.3). In an app started earlier:

1. Bump the constraints in `composer.json` as in this repo, drop the `approval-flow` VCS repository (it is on
   Packagist now), require `nesbot/carbon` `^3.17`, then `composer update -W`.
2. Boot the app (`php artisan about`). A `LegacyConfigException` lists every removed key or env var still set, with
   the fix. Typical ones: `config/l3.php` → `config/loki.php`, `config/laravelDatabaseEncryption.php` →
   `config/database-encryption.php`, `config/laravel_email.php` → `config/esolution_email.php`, a published config
   whose `routes` array has no `prefix`, `ACCOUNTING_TENANCY_REQUIRE_GATE`, `WHATSAPP_TENANT_ATTRIBUTE`,
   `ADVANCED_REPORTS_API_ROUTES`, `BRI_SNAP_PRIVATE_KEY_PATH`. Republish a whole package config with
   `php artisan <pkg>:install --force` only if you keep full copies.
3. Tenancy: replace the Gates `accounting-tenant-access` and `datasources.select-tenant` with one
   `elgibor.tenant-access` Gate (receives the tenant key string), or rely on the `tenant_id` attribute rule.
4. Events: listen to `ElgiborSolution\Support\Payments\PaymentReceived` (BNI `BniBillingPaid`, BRI
   `BrivaPaymentPaid` / `QrisPaymentPaid`) and key your journal on `$payment->idempotencyKey()`;
   `BrivaPaymentNotified` / `BrivaPaymentTenantNotified` / `QrisPaymentTenantNotified` are gone and
   `BniPaymentReceived` is now `BniVaNotificationReceived`. WhatsApp and approval-flow string events became classes
   (`TokenVerified`, `CallPermissionUpdated`, `ApprovalSubmitted`, ...): string listeners stop firing.
5. `php artisan migrate`, `php artisan authentication:sync-permissions`, `composer test` on every database.

Each package's `vendor/<package>/UPGRADE.md` has the complete list.

## License

Apache-2.0, see [LICENSE](LICENSE).
