# <App name>

<One line: what the app does, who uses it.>

Laravel 12 (PHP 8.3+) app built on the elgiborsolution packages, started from `laravel-starter`.
Skills: Claude Code plugin `esol@elgiborsolution` (enabled in `.claude/settings.json`; run `/esol:esol-start`
first in a new session). `CLAUDE.md` only imports this file: edit here.

## Modules → packages

Remove the rows (and packages, see README "Removing a package") this app does not use; add the app's own modules.

| App module | Package (composer name) | Docs (installed version) |
|---|---|---|
| Shared contracts (envelope, tenancy, payments, `Sequence` numbers) | `elgibor-solution/laravel-support` | `vendor/elgibor-solution/laravel-support/README.md` |
| Auth, roles, permissions, menu | `elgibor-solution/laravel-authentication` | `vendor/elgibor-solution/laravel-authentication/AGENTS.md` |
| File uploads / attachments | `elgibor-solution/laravel-attachments` | `vendor/elgibor-solution/laravel-attachments/README.md` |
| Invoice / receipt / quotation print | `elgibor-solution/laravel-documents` | `vendor/elgibor-solution/laravel-documents/README.md` |
| Two-factor login | `elgibor-solution/laravel-2fa` | `vendor/elgibor-solution/laravel-2fa/AGENTS.md` |
| Accounting / GL | `elgibor-solution/laravel-accounting` | `vendor/elgibor-solution/laravel-accounting/AGENTS.md` |
| Inventory | `elgibor-solution/laravel-inventory` | `vendor/elgibor-solution/laravel-inventory/AGENTS.md` |
| Approvals | `e-solution/laravel-approval-flow` | `vendor/e-solution/laravel-approval-flow/AGENTS.md` |
| Payments BNI / BRI / BCA | `elgibor-solution/laravel-payment-bni` / `-bri` / `-bca` | `vendor/elgibor-solution/laravel-payment-*/AGENTS.md` |
| Reports | `elgibor-solution/laravel-report-builder` | `vendor/elgibor-solution/laravel-report-builder/AGENTS.md` |
| Data sources / generated CRUD | `elgibor-solution/laravel-form-builder` | `vendor/elgibor-solution/laravel-form-builder/AGENTS.md` |
| Encrypted columns | `elgibor-solution/laravel-database-encryption` | `vendor/elgibor-solution/laravel-database-encryption/AGENTS.md` |
| WhatsApp | `elgibor-solution/laravel-whatsapp-meta` | `vendor/elgibor-solution/laravel-whatsapp-meta/AGENTS.md` |
| Chatwoot / Botpress | `elgibor-solution/laravel-chatwoot` / `-botpress` | `vendor/elgibor-solution/laravel-chatwoot/AGENTS.md`, `.../laravel-botpress/AGENTS.md` |
| Delivery (GoSend) | `elgibor-solution/laravel-delivery-gosend` | `vendor/elgibor-solution/laravel-delivery-gosend/AGENTS.md` |
| Email (SendGrid) | `elgibor-solution/laravel-email` | `vendor/elgibor-solution/laravel-email/AGENTS.md` |
| Logging (Loki) | `elgibor-solution/laravel-loki-logging` | `vendor/elgibor-solution/laravel-loki-logging/AGENTS.md` |
| Module generator (dev only) | `elgibor-solution/laravel-module-kit` | `vendor/elgibor-solution/laravel-module-kit/README.md` |
| <App module> | app code (`app/<Module>`) | — |

Read the package `AGENTS.md` before using its API, and `vendor/<package>/docs/openapi.json` for package routes
(request/response shapes, required ability in `x-permission`) instead of guessing. Use only classes, methods, config keys,
commands and events that exist there or in `vendor/<package>/src`.

## Rules

- Money and quantities: DB `decimal`, PHP bcmath numeric strings (`Money` / `Decimal` helpers,
  `bcadd`, `bccomp`). Never float, `round()`, or `==` on amounts.
- Permissions: `Module.Resource.Action` (three PascalCase segments) in a config `permissions` key;
  routes guarded with `can:`; run `php artisan authentication:sync-permissions` after adding names
  (`php artisan db:seed` / `app:setup` also do it, and re-grant EVERY permission to the role named
  `Administrator` on each run: do not give that role to users who should have less).
- Tenant: ask `app(ElgiborSolution\Support\Tenancy\TenantResolver::class)` (`current()`, `forUser()`, `allows()`),
  never read `X-Tenant` / a body `tenant_id` yourself. A named tenant is accepted only via the
  `elgibor.tenant-access` Gate (receives the tenant key string; defining it replaces the own-tenant rule, so it must
  also return true for the user's own tenant) or, without the Gate, when it equals the user's
  `tenant_id` (`ELGIBOR_TENANT_USER_ATTRIBUTE`). Jobs, queued listeners and commands have no request user: wrap the
  work in `runAs($tenantId, fn () => ...)`. Never inject `TenantResolver` into a singleton.
- Accounting (laravel-accounting 5): post through services and account roles (`journalByMapping()` with
  `service_code` + `mapping_key`s, `Accounting::taxPosting()` for PPN/PPh), never by hard-coded account codes; look
  accounts up by role (`app(AccountRoleService::class)->resolve('kas')`), see the package `docs/coa.md` / `docs/tax.md`.
  Use your own `source_type` (never `YEAR_END_CLOSING`, `MANUAL_JOURNAL`, `OPENING_BALANCE`) and a stable
  `idempotency_key` per business document. Corrections by `reverse()`, posted journals are immutable. After setup
  or mapping changes run `php artisan accounting:doctor`.
- Document numbers: `ElgiborSolution\Support\Numbering\Sequence::next('INV/{YEAR}/{MONTH}/{SEQ:4}', date: Carbon::parse($date))` inside
  the `DB::transaction` that saves the record (gapless, per tenant; jobs inside `runAs()`). Never `max()+1`, `count()+1`
  or a hand-made counter table. Inventory documents: enable `inventory.numbering.enabled` instead. Keep the transaction
  short (number + save, `DB::transaction($fn, 3)`); render/store PDFs and notify after commit (or `->afterCommit()`).
  Column: multi-tenant `tenant_id` NOT NULL + `unique(['tenant_id', 'number'])`; single-tenant `unique('number')`.
  `RefreshDatabase` hides a missing `DB::transaction` (tests pass, production throws
  `SequenceOutsideTransactionException`): check every `Sequence::next()` call site for its transaction.
- Files: `HasAttachments` on the model + `$model->attach($file, 'collection')` or `POST api/attachments` (model in
  `attachments.attachables`, Gate `attachments.create`). Disk `attachments` (private). Downloads only through
  `AttachmentManager::temporaryUrl()` (signed, tenant + Gate `attachments.view` in `AppServiceProvider`: access follows
  the record's `view` policy, no uploader shortcut; add a policy per attachable model). Authorize the record before
  `attach()`. Never the `public` disk, `Storage::url()`, or a user filename in a path. Direct S3
  upload: `POST api/attachments/presign` (presigned POST form) then `POST api/attachments/{id}/complete`.
- Invoice / receipt / quotation / delivery note / PO print: `Documents::make($type, $data)` (laravel-documents) →
  `pdf()` / `download()` / `store($model, 'invoices')` / `escpos()`. No hand-built dompdf HTML in app code.
- Menu: items in `config/authentication.php` → `menu` (or a package's `menu` key), then
  `php artisan authentication:sync-menu`; frontends read `GET api/me/menu`. Showing an item is not authorization.
- WhatsApp / email to people: a queued Laravel Notification with channels `whatsapp` (`toWhatsApp()` →
  `ESolution\WhatsApp\Notifications\WhatsAppMessage`, `->tenant($key)` when queued in a multi-tenant app) and
  `esolution-email` (`toEsolutionEmail()` → `ESolution\LaravelEmail\Notifications\EmailMessage`). Pattern:
  `app/Notifications/InvoiceIssued.php`. No direct `WhatsAppService` / SendGrid calls for notifications.
- Webhooks: verify signature first, unique external reference, repeat = no-op; listeners idempotent.
- WhatsApp: keep `whatsapp:broadcast-run` scheduled every minute (it also re-dispatches broadcast messages still
  `queued` after `whatsapp.broadcast.stuck_after_minutes`, default 30).
- Payments: the app writes its own journal in ONE queued listener on
  `ElgiborSolution\Support\Payments\PaymentReceived` (BNI `BniBillingPaid`, BRI `BrivaPaymentPaid` /
  `QrisPaymentPaid`; no bridge package): `journalByMapping()` with `idempotency_key` = `$payment->idempotencyKey()`,
  outside any outer `DB::transaction`. Use only the getters (`amount()` is a 2-decimal string, `verified()`,
  `tenant()`), not `$event->billing` (pattern: `tests/Listeners/MarkOrderPaid.php`). Event matching is by class or
  interface: string listeners and listeners on an abstract base class never fire.
- Responses: package API routes answer the legacy shape unless `ELGIBOR_RESPONSE_ENVELOPE=true`
  (`{status, message, data, errors}`, `meta` for lists). Decide once per app; clients and tests depend on it. App
  routes that should match can use `ElgiborSolution\Support\Http\ApiResponse`.
- Posted journals / inventory documents are immutable: correct with `reverse()`.
- Released migrations are never edited: new migration with `Schema::hasTable` / `hasColumn` guards.
- Publish-only package migrations (bni, bri, chatwoot, botpress): `php artisan vendor:publish --tag=<pkg>-migrations`
  after every upgrade (existing files are kept, new ones are copied), then `php artisan migrate`.
- laravel-botpress (>= 2.1.1): `botpress-migrations` publishes fixed filenames, so re-publishing after an upgrade is safe
  (existing files are kept).
- New CRUD / registration / approval module: write `modules/<name>.yaml` (format:
  `vendor/elgibor-solution/laravel-module-kit/resources/module-spec.schema.json`, example `modules/salesman.yaml`),
  `php artisan esol:make-module modules/<name>.yaml --dry-run`, then without `--dry-run` (README "Generate a module in
  5 minutes"; skill `/esol:esol-make-module`). Do not hand-edit generated files (`Generated by esol:make-module`):
  change the spec and regenerate, and put custom logic in your own listeners / observers / classes.
- Approval events reach listeners through the outbox (`approval:process-outbox`, scheduled in `routes/console.php`)
  unless `approval-flow.events.sync` is true (in-process after commit; keep the schedule as the retry path).
- Approvals: `approval-flow.default_status_field` is global (`approval_status`, `config/approval-flow.php`): every
  approvable model's table needs an `approval_status` column.
- Config: package configs are not published (defaults are merged). To change a value, add a config file
  with only the keys you override (see `config/approval-flow.php`); do not copy the whole package file. Package
  routes: `<key>.routes.{enabled,prefix,middleware}` (always keep `prefix` in an override of `routes`). A removed
  or renamed key / env var throws `LegacyConfigException` at boot: fix it as the message says (package `UPGRADE.md`).
- New or re-added package: `composer require`, then `php artisan <pkg>:install` (idempotent; publishes config and
  publish-only migrations, prints next steps; README "Install commands").
- Never commit secrets (`.env`, `storage/oauth-*.key`, bank keys). Tests generate their own keys.

## Commands

```bash
composer setup              # first run: .env, APP_KEY, migrate, Passport keys + client, permissions, admin
php artisan migrate
php artisan authentication:sync-permissions
php artisan authentication:sync-menu   # after changing a `menu` config key (db:seed / app:setup run it too)
composer test               # SQLite in memory; CI also runs MySQL 8.4 and PostgreSQL 16
```

## Before opening a PR

1. Run the full test suite; it must pass. New behaviour has feature tests (403 without ability, other
   tenant, validation, idempotent retry, exact decimals). Use the helpers in `tests/TestCase.php`
   (`userWith([...permissions])`, `as($user, ...)` with a real Passport token).
   Provider calls and callbacks use the package fakes and builders, never real hosts or hand-rolled signatures
   (`TestCase` calls `Http::preventStrayRequests()`): `BniFake`/`BniCallback`, `BriFake`/`BriCallback`, `BcaFake`,
   `WhatsAppFake`/`WhatsAppWebhook`, `GoSendFake`/`GoSendWebhook`, `SendGridFake`/`SendGridWebhook`, `LokiFake`,
   `AttachmentsFake`, `DocumentsFake`, `Sequence::fake()`, `MenuFake`; notifications via `WhatsAppFake` /
   `SendGridFake` `assertNotificationSent()` (README "Provider fakes"; patterns in `tests/Feature/Examples/`).
2. Self-review with `/esol:esol-review`.
3. No edited released migrations, no float money, no unguarded routes (`tests/Feature/RouteSurfaceTest.php`).
