# NADI Laravel Agent Checkpoint

This file is append-only. Add new work records at the end; do not rewrite or remove earlier entries.

## 2026-12-21 — Direct Laravel Agent implementation

- **Status:** COMPLETED — implementation, tests, and documentation committed to `main`.
- **Completed at:** 2026-12-21 19:47:49 WIB (UTC+07:00).
- **Repository:** `simfinance/nadi-laravel-agent`
- **Main commit:** `672c2997fe12d13975ed459e0149525c5f1e6bb6`
- **CI:** PASS — [GitHub Actions run 50803827002](https://github.com/simfinance/nadi-laravel-agent/actions/runs/50803827002), PHP 8.2 and PHP 8.3 jobs both successful.

### Implemented

1. Replaced the old Agent Core binary provisioning installer with direct Laravel application enrollment from `php artisan nadi:install`.
2. Enrollment explicitly sends `agent.core_installed: false` and registers only the current Laravel application.
3. Persisted a stable public `agent_instance_id` before enrollment and stored Central's application identity in Laravel private storage.
4. Added `php artisan nadi:poll` to retrieve the application's approval state directly from Central.
5. Replaced signed/root-broker activation assertions with a short-lived local state derived from Central Control Poll. Missing, stale, mismatched, or inactive state denies telemetry.
6. Added `php artisan nadi:push` to collect Laravel/PHP, database, queue, scheduler, application event, and application-log matrices and send them directly to Central.
7. Added bounded pending-batch persistence, stable batch/record UUIDs, per-stream sequences, retry-on-next-run behavior, and acknowledgement-based spool clearing.
8. Registered polling and push commands with Laravel's scheduler at one-minute intervals.
9. Removed unused Agent Core provisioning, release-manifest downloader, enrollment-token helper, privileged broker/configuration, and their obsolete tests.
10. Removed the unused sodium and Symfony Process package requirements.
11. Updated README, Bridge contract, installer docs, release process, and added `docs/LARAVEL-AGENT-DIRECT-TELEMETRY.md`.

### Validation

- Composer metadata validation: PASS.
- PHP lint: PASS.
- PHPUnit: PASS on PHP 8.2 and PHP 8.3.
- Composer distribution archive validation: PASS.

### Operational note

The Laravel host must run the standard Laravel scheduler (`php artisan schedule:run` from cron) for automatic polling and telemetry delivery. Production end-to-end verification against the deployed Central instance has not been performed by this repository CI run.
