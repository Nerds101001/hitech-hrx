# HRX — Remaining issues (excluding git/Azure/repo-file findings)

Scope note: at your instruction, this list drops every finding whose core issue is "a secret, PII file, or script sits in the git repository / Azure DevOps history" (slice 07's Table A, the committed `.env`/`.env.live`, the tracked KYC documents and `live_data_export.json` as *git* objects, `run_sql.sh`'s committed password, `build_backup.ps1`/`obfuscate_backup.py`, the Azure pipeline's trigger/branch/packaging configuration, `.gitignore` gaps, repo size, and the three git remotes). Those are left exactly as they are, by your decision, because the repository is private and you've accepted that risk. Full detail on all of them is still in [07-config-secrets-infra.md](07-config-secrets-infra.md) if you ever want it.

## Status as of 2026-11-10 (updated after deploy)

**Deployed to production and verified live** — all 9 security-fix commits (038a04a5a..055605ed4) plus two bugfixes found during this deploy:
- Onboarding auto-save field whitelist + status guard (was CRITICAL #3 below)
- 6 upload endpoints validated: leave/expense/visit documents, chat files, asset bills, attendance attachments (was CRITICAL #4 below, partially)
- Login throttle dead-code fix (verified live: `auth.loginPost` now shows exactly one route, carrying `ThrottleRequests:login`), TrustProxies wiring (inert until `TRUSTED_PROXIES` is set), super-delegate audit trail + tightened exemption
- 4 EmployeeController role-self-escalation paths closed
- HR-can-edit-admin-account gap closed
- Probation evaluation now authorization-checked
- Setu customer-mapping ownership scope (mirrors the Tally fix from 2026-10-28)
- Attendance edit/adjust now validated
- `serveDocument`: manager no longer bypasses ownership for every document, only their own reports'
- 6 destructive commands/seeders refuse to run in production without explicit opt-in
- Fixed an unrelated pre-existing crash on `/digital-library` (unclosed `@if`, introduced in an earlier unrelated commit) found and patched during this deploy
- Fixed the deploy script's own drift-check (it compared obfuscated prod bytes against plain-text git bytes, which falsely flags every obfuscated file as "drifted" — now decodes and compares token streams)
- Removed the duplicate unthrottled `auth.loginPost` route directly from production's own `routes/tenant.php` copy (hand-patched, not uploaded wholesale, to avoid clobbering prod's known Setu-route drift)
- **2026-11-11:** payroll-write-routes restructuring (`generate`/`bulkApprove`/`publishSingle`/`destroyAjax`/salary-import now nested under their own `payroll.process` group) hand-patched onto production's own `routes/tenant.php` the same way as the login-route fix: exact-match substring located once in the decoded file, wrapped in the new middleware group, token-stream diff confirmed only the intended 18 tokens (the new `Route::middleware([...])->group()` wrapper) were added, re-obfuscated, uploaded, route cache cleared. Verified the file still loads (no 500s on home/login/payroll). Note: `php artisan route:list` is broken on prod independent of this change — it reflects every route's controller class to decide vendor-route status, and `App\Http\Controllers\Api\BiometricAuthController` (referenced somewhere in prod's own API routes) doesn't exist on disk, so any `route:list` call throws. Pre-existing prod drift, not caused by this fix — see [hrx-prod-baseline-drift.md] in memory; use curl/compile checks for verification instead until that class gap is resolved.
- **2026-11-11:** investigated `TRUSTED_PROXIES` and found it's not actually needed. `hrx.hitechgroup.in` resolves directly to the origin server (89.117.188.10 — the same IP used for SSH deploys), not to any CDN/edge IP range — confirmed via DNS lookup and by triggering one harmless failed-login probe (bogus email, no real account/OTP touched) and checking the logged IP in `auth_login_logs`: it matched my real public IP exactly, with no `X-Forwarded-For`/`CF-Connecting-IP` rewriting in between. So PHP already receives the true client IP directly today — there is no reverse proxy in front to trust. Leaving `TRUSTED_PROXIES` unset is correct; `ConfigureTrustedProxies` remains a no-op until/unless Hostinger ever puts this app behind an actual CDN, at which point this should be re-checked the same way before setting the var.

**Still open:**
- `SEED_ALLOW_IN_PRODUCTION` — still unset by design; only ever set it transiently if you need to deliberately run one of the now-guarded seeders on prod, then unset it again.

**Already deployed and verified live on production (separate from the above, earlier this session):**
- `live_data_export.json` deleted from the production app root
- `storage/app/public/uploads/onboardingDocuments/.htaccess` added — confirmed closes the public KYC-document exposure
- `security/backups/*` and revoking someone else's session now require `admin` in production

**Explicitly deferred at your instruction — not fixed, no action planned:**
- PayPal `success()` callback (CRITICAL) — you said you're not using PayPal
- SaaS admin screens with no role gate (CRITICAL) — you said you don't need this yet
- `SalesPipelineController::destroy` lets the sales floor delete customers directly — its own code comment documents this as a deliberate decision from 2026-08-01, so it was left alone rather than reverted unasked

Everything below is **still fully open** — not fixed in code, not deployed. Counts are from the original audit; de-duplicated across slices where the same bug was found twice.

---

## HIGH (≈34 remaining)

**Mobile API**
- Chat API has zero participant checks on all 10 endpoints — read any conversation, inject messages into any chat, add yourself to any group, re-share any file.
- ~~Leave/expense "cancel" endpoints: an ownership check is missing *and* the existing status-guard has a missing `return`~~ **FIXED 2026-11-12, committed, not yet deployed:** both now scope to `auth()->id()`, and the leave guard's `Error::response()` calls are actually `return`ed.
- Mobile directory endpoints (`Api/UserController`) dump email/phone/DOB/joining date of every active employee to any valid token, with an uncapped page size.
- Agora App ID + App Certificate are hard-coded in `Api/CallController.php:118-119` — anyone with access to the source can mint call tokens for any channel.
- Telephony recording proxy fetches a vendor-pushed, unvalidated URL server-side and streams it to the browser — an SSRF read primitive.

**Payments**
- Razorpay callback never checks that the payment belongs to the order, the amount matches, the order belongs to the caller, or the Razorpay signature — a single cheap payment can be replayed to activate any expensive order.
- Razorpay currency and user-count are taken from the client with no validation.
- PayPal client secret is written to `storage/logs/laravel.log` on every add-user attempt.

**Business logic / data integrity — FIXED 2026-11-12, committed, not yet deployed:**
- ~~Payroll draft generation deletes one-time adjustments and marks loans "repaid" as a side effect of *generating* the draft, before it's approved — regenerating a draft loses that money.~~ Draft generation now only records which adjustment/loan IDs *would* be consumed; the actual delete/mark-repaid happens once, via `PayrollService::finalizeConsumption()`, at approval (`bulkApprove`/`publishSingle`). Migration adds `pending_consumed_adjustment_ids`/`pending_consumed_loan_ids` to `payroll_records`.
- ~~The scheduled `leave:accrue` job runs before `leave:reset-yearly` on 1 April~~ Reset now scheduled before accrue (`bootstrap/app.php`); `resetYearlyCarryForward()` also filters to active, non-deleted users only.
- ~~The nightly leave/attendance reconciler compares calendar days against a working-day deduction~~ `LeaveAttendanceReconciler::paidDaysOf()` now uses the same `calculateWorkingDays()` approval itself uses; the main loop skips non-working days entirely, so a Sunday punch is no longer double-/triple-credited.
- ~~No row locking or transactions anywhere in the leave/payroll balance code; no unique database constraint on `attendances` or `payroll_records`~~ `LeaveRequest`'s approval and cancellation-refund balance writes, `LeaveAttendanceReconciler::credit()`, and both `LeaveAccrualService` jobs now run inside `DB::transaction()` + `lockForUpdate()`. Added a unique `(user_id, period)` constraint to `payroll_records` (verified 0 existing duplicates first) and fixed `leave_balances`' unique key, which had never actually fired (its `tenant_id` is NULL on every row — TenantTrait's own scope was disabled 2026-08-01 — and MySQL treats NULL as distinct from NULL in a unique index); replaced with `(user_id, leave_type_id)`. `destroyAjax` now force-deletes instead of soft-deleting so it can't collide with the new payroll_records constraint on regeneration.
  - **Not done — `attendances` still has no uniqueness constraint.** It has no dedicated date column (only a full `check_in_time` datetime) and is a large, actively-written table; adding one needs a generated/stored date column plus a maintenance window, not a blind migration. Flagged for a dedicated follow-up, not attempted here.

**Other authorization**
- A customer delete-request route (`DELETE sales-report/{id}`) still soft-deletes any customer directly, bypassing the approval-gated delete-request flow. *(Deliberately left — see "explicitly deferred" above.)*

**Attribute-context XSS on HR pages — FIXED 2026-11-12, committed, not yet deployed:**
- ~~a lowest-privilege employee's free-text document number / bank account number is echoed inside an `onclick="...('{{ $x }}')"` handler~~ `addslashes()` applied before interpolation at every remaining occurrence (`employees/view.blade.php`, `onboarding/review.blade.php`, `employee-self-profile.blade.php`, `my-profile.blade.php`), matching the pattern already in use at `employees/view.blade.php:2353`. The MEDIUM CRM-contact-phone instance of the same bug (`crm-clients/profile.blade.php`) is a separate, lower-severity finding and was left untouched — not "HR pages."

**Still-open production/infra items (config, not git files)**
- Backup encryption: `spatie/laravel-backup` is already wired for it (`config/backup.php:167` reads `BACKUP_ARCHIVE_PASSWORD`) — no code change needed, it just needs a real password value set in prod's `.env` when you're ready. I didn't invent one myself, same as `TRUSTED_PROXIES`.
- `app/Console/Commands` / cron: full production DB dumps are also written in plaintext elsewhere on the server (outside the deployment scripts you asked me to leave alone).
- Laravel 11.55.0 is past its security-support window; `composer audit` reports 47 advisories across 17 packages. **Not attempted** — a framework major/minor bump needs its own dedicated pass (changelog review + full regression testing), not something to do inside a batch of targeted fixes.
- `npm audit` reports 54 vulnerabilities (3 critical: `swiper`, `protobufjs`, `websocket-driver`). **Not attempted**, same reasoning.

## MEDIUM (≈80 remaining)

Grouped by theme — full file:line detail in the per-slice files linked:

- **IDOR / missing ownership scope** (~15 endpoints): notification mark-as-read, customer domain-request cancel, dashboard timeline `attendanceLogId`, travel-claim detail view, sales-visit cancel, outdoor-duty cancel, KPI "manage" read, asset assign/unassign, recruitment job/application mutators, digital-library over-broad `vault.chat` permission, biometric device `testConnection` (also an SSRF/port-scan oracle). See [02](02-tenant-controllers-A-K.md), [03](03-tenant-controllers-L-Z.md), [04](04-core-api-payment.md).
- **Validation gaps that become bad data or 500s**: travel-claim amounts/distances unbounded, loan `approved_amount` unbounded, leave-policy-profile editor has no validation and rebuilds rules non-atomically, shift editor persists `$request->all()`, bulk onboarding import trusts client-supplied "is_valid" flags, asset warranty-bill upload has no type/size validation and keeps the client extension on the public disk, attendance-adjustment attachment likewise. See [02](02-tenant-controllers-A-K.md), [03](03-tenant-controllers-L-Z.md), [08](08-files-exports-ssrf.md).
- **Information disclosure**: `DocumentRequestController::getByIdAjax` returns the full `User` model (salary, CTC, PF/ESI/UAN numbers); `exportEmployees` dumps the entire directory, including terminated staff, to anyone with any `employees.*` permission; ~35 DataTables/AJAX endpoints echo raw `$e->getMessage()` to the browser; production exceptions are emailed — with full stack trace and request URL — to an external address; OTP codes are stored in plaintext.
- **Upload/exposure pattern repeated elsewhere**: the same "public disk, client filename, no validation" pattern that was fixed today for onboarding KYC documents is still present for employee bank-account documents, asset warranty bills, attendance attachments, leave/expense/visit proofs (mobile), and chat file uploads. The onboarding folder is now blocked at the web server; **these others are not** and should get the same `.htaccess`-deny treatment (or move to a private disk) once you're ready.
- **Webhook / replay hygiene**: the legacy telephony webhook accepts its shared secret in the query string with no replay protection; the newer telephony-v1 nonce guard runs on the default (non-persistent) cache store, so a cache flush or `CACHE_STORE=array` reopens the replay window.
- **Session / response hygiene**: cookie `Secure` flag is off unless an env var is explicitly set; the script Content-Security-Policy is Report-Only with `unsafe-inline`/`unsafe-eval` and no report endpoint; several state-changing actions are wired to `GET` routes; changing your password does not invalidate your other active sessions or mobile JWTs.
- **Front-end**: `pdf.js` 3.11.174 loaded from a CDN (known CVE-2024-4367) renders HR-policy PDFs on every page via a mandatory popup; ~45 third-party script/style tags, only 2 with Subresource Integrity; a CRM contact phone number is echoed into an `onclick` handler (stored XSS between salespeople); training content body is sanitised only at write time, not at render time.
- **Correctness**: payroll's professional-tax threshold comparison looks inverted and ESIC eligibility is tested against a pro-rated figure (needs Accounts to confirm the intended rule); several scheduled jobs have idempotency gaps (short-leave grants keyed on `updated_at`, accrual audit rows get split across increments).

## LOW (≈110 remaining) and INFO (≈55 remaining)

These are mostly: null-dereferences on `find()` without a null check, unvalidated DataTable sort column/direction, dead or duplicate routes and middleware, hard-coded email addresses or user IDs used as access checks, N+1 queries, a few "fetch 1,000,000 rows" pagination defaults, leftover `.bak` files sitting in `app/`, and a long tail of front-end nits (console.log leaking data, `href="#"` placeholder links, 15 views that call `$(document).ready` before jQuery has loaded so their handlers silently never bind). Every one of them is listed with file:line and a suggested fix in the eight slice files; nothing here needs prioritizing ahead of the HIGHs and MEDIUMs above.

---

## Where to look next

The slice files have the full evidence for everything summarized above:

- [01-routes-middleware-auth.md](01-routes-middleware-auth.md) — routing, middleware, auth, session
- [02-tenant-controllers-A-K.md](02-tenant-controllers-A-K.md) / [03-tenant-controllers-L-Z.md](03-tenant-controllers-L-Z.md) — the 103 tenant-area controllers
- [04-core-api-payment.md](04-core-api-payment.md) — core controllers, payments, mobile API, webhooks, backups (now partially fixed)
- [05-models-services-jobs.md](05-models-services-jobs.md) — models, services, scheduled jobs, seeders
- [06-views-frontend.md](06-views-frontend.md) — Blade views, JS, front-end libraries
- [08-files-exports-ssrf.md](08-files-exports-ssrf.md) — uploads, downloads, exports, SSRF, integrations
- [07-config-secrets-infra.md](07-config-secrets-infra.md) — kept for reference; the git/Azure-specific items in it are excluded from this list per your decision, but the production-config items (dependency versions, headers, backup encryption, logging) are folded into the sections above.
