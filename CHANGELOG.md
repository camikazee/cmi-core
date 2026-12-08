# Changelog

All notable changes to this package will be documented in this file.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and this project uses semantic versioning.

## [Unreleased]

### Deprecated
- Payment: `Core\Payment` is deprecated in favour of `cmi/payment` (`Cmi\Payment`), the single payment library.
  No new features land here; existing users (CMS) keep working until they migrate. Removal is planned for 2.0.

### Added
- Auth: `Core\Auth\Social` — `SocialIdentityVerifier` (Google and Apple ID tokens: JWKS signature, issuer, audience,
  expiry, verified e-mail, Apple private-relay flag) and `AppleLoginChallenge` (single-use Apple nonce). Configured by
  `core.social.google_client_ids` / `apple_client_ids`; empty = disabled (fail closed). Replaces the per-project copies
  (Meeto, Pondus, Scheduly, Ksefv, OddamBilet). Test seams `core.social.http_client` / `core.social.jwks_cache`
  let a host fake the provider keys without redefining the verifier (which hid lost client IDs in a host).
- Auth: optional `RefreshTokenIssuerInterface`. When the host binds it, `AuthTokenService::payloadFor()` returns
  `{token, refresh_token}` like a login response; without it the payload stays `{token}` (no change for existing hosts).
- Payment: `PayUPaymentProvider` accepts `reuseToken: true` — the OAuth token is kept in the process until 60 s before
  expiry instead of being requested for every call; a `401` drops it. Off by default (tests that queue one token per
  call keep working).

### Fixed
- Payment: PayU notification signature honours `algorithm` from `OpenPayu-Signature` (MD5, SHA-1, SHA-256, SHA-384,
  SHA-512; missing = MD5); an unknown algorithm is rejected instead of silently checked as MD5.
- Payment: `PayUPaymentProvider::capture()` checks the PayU response (HTTP 200 + `SUCCESS`) and throws a classified
  `PaymentGatewayException` instead of reporting `Paid` for any answer.
- Payment: `CancellablePaymentProviderInterface::cancel()`; `PayUPaymentProvider` implements it with
  `DELETE /api/v2_1/orders/{id}` (only unpaid orders; a refusal is `rejected`, a timeout `unknown`).
- Payment: `LookupPaymentProviderInterface::lookup()` reads the current operator state for reconciliation;
  `PayUPaymentProvider` implements it with `GET /api/v2_1/orders/{id}` (docs checked 2026-12-01). Unknown statuses
  such as `NEW` stay `Pending`; a response describing another order is an unknown result.
- Payment: `PaymentGatewayException` with `kind` (`rejected`, `configuration`, `transient`, `unknown`) and
  `mayHaveExecuted()`. PayU start/lookup classify HTTP 4xx/401/403/429/5xx, HTML or business errors in a 2xx body,
  a SUCCESS without `orderId` and transport timeouts. It extends `InvalidDataException`, so existing catches work.
- PayU start: optional metadata `validityTime`, `language`, `buyerFirstName`, `buyerLastName`, `buyerPhone`.

### Fixed
- `PaymentMoney::fromMinorUnits()` uses integer arithmetic (float division lost precision for large amounts) and
  rejects negative amounts.

## [1.3.1] - 2026-11-18

### Fixed
- Scheduler: a lock store failure (e.g. Redis refusing authentication or unreachable) no longer aborts the
  whole tick. The affected job is skipped with status `skipped_lock_unavailable` and an error log
  `Scheduler lock unavailable [<job>]` (`phase: lock_acquire`, `run_id`, `FailureDetails`); the remaining jobs
  run. A failed release is logged (`phase: lock_release`) and keeps the job's result; the lock expires by TTL.
  Locks are released explicitly (no auto-release), so a store failure cannot resurface from a destructor.

## [1.3.0] - 2026-11-17

### Added
- `Core\Observability\FailureDetails::from()` — safe structure of a failure for logs and error trackers
  (GlitchTip/Sentry): exception class, category (smtp_auth, dns, timeout, tls, database_schema, database,
  connection, recipient, template_or_payload, application), SQLSTATE or SMTP code, fingerprint, origin file
  and line, causes and stack frames without arguments. Never the exception message, SQL or request data.
- `app:deploy:check` (`Core\Command\DeploymentCheckCommand`) with `DeploymentCheckRunner`: read-only checks
  from host services implementing `DeploymentCheckProviderInterface` (autoconfigured, tag
  `core.deployment_check`), console report first, then one report mail through the host's
  `DeploymentReportMailerInterface`; `--no-email`, `--report-to`, `--json`. Opt-in: without a bound mailer the
  command is not registered. Ported from PokazSie's local copy (2026-11-06).

### Changed
- Scheduler failures log `Scheduler job failed [<job>]` (job in the title so trackers group per job) with
  `job`, `phase`, `run_id` and `FailureDetails`; the audit entry stores `error: scheduler_job_failed` and the
  run id instead of the exception message.

### Fixed
- Entity-change audit reads identifiers (target and related entities) from Doctrine's unit of work, so
  entities whose getter is not `getId()` (e.g. `id()`) and composite keys get their ids; a database-generated
  id of a new entity is read after the flush. `getId()` stays the fallback for unmanaged objects.

## [1.2.1] - 2026-11-13

### Fixed
- PayU webhook reports `paidMoney` from the signed notification (`order.totalAmount` + `currencyCode`), so the
  host can reject settlement when the paid amount or currency differs from the expected payment.
- PayU refund notifications (`refund.status = FINALIZED`) map to `Refunded` with the refunded amount; pending
  refunds stay `Pending`. Previously they were rejected as malformed and retried by PayU.

## [1.2.0] - 2026-09-25

### Added
- Entity-change audit: mark Doctrine entities with `#[Core\Audit\Attribute\Auditable]` and
  `EntityChangeAuditListener` records `<resource>.created|updated|deleted` events with a before/after diff
  through `AuditLogger`. Credential-like fields are always redacted, `redactedFields`/`ignoredFields` refine it
  per entity, relations are stored as identifiers. Recording happens after a successful flush and is best
  effort (a failing persister is logged, never breaking the business write). Enabled only when the host binds
  `AuditPersisterInterface`.
- `core.scheduler.audit_runs` option (default `true`) to stop writing a `scheduler.job.executed` audit event
  for every run.

## [1.1.1] - 2026-09-25

### Fixed
- Host services implementing `SchedulerRunListenerInterface` are now auto-tagged `core.scheduler.run_listener`
  (registered for autoconfiguration in `CoreExtension`); in 1.1.0 only the bundle's own services were tagged,
  so application listeners were never called.

## [1.1.0] - 2026-09-25

### Added
- `SchedulerRunListenerInterface` and `SchedulerJobRun`: optional hook called after every executed job
  (auto-tagged `core.scheduler.run_listener`). Consumers without listeners are unaffected; a failing
  listener is logged and does not stop the remaining jobs.
- `app:scheduler:tick` alias of `core:scheduler:tick` for projects migrating from embedded copies.
- Features needing a host adapter are opt-in (`OptionalHostContractsPass`): without bindings for
  `AuditPersisterInterface`, `DictionaryPersisterInterface` or `TokenIssuerInterface` the dependent services
  are removed instead of breaking container compilation; `SchedulerRunner` then runs without audit logging.

### Changed
- Scheduler logs no longer include exception messages, only the exception class, so user data from
  failing jobs does not leak into logs.

### Fixed
- `DeletedFilter` imports the correctly cased `ClassMetadata` and compares with a boolean literal, so it
  works on PostgreSQL.


### Added
- Public package shape for reusable Symfony core utilities.
- Audit logger contracts and DTO model.
- Lightweight scheduler runner with optional locks and audit logging.
- Dictionary seeder contracts and runner.
- File-based notification template loading and Twig rendering helpers.
- Metadata traits for Doctrine/API Platform entities.

### Removed
- Application-specific auth flows coupled to `App\\*` classes.
- Refresh-token entity tied to Gesdinet JWT refresh-token bundle.
- Concrete payment gateway integrations.
- Legacy test helpers coupled to a host application.
