# Laravel Agent Direct Telemetry

> **Authority:** [NADI Technical Decision v1.0](NADI-TECHNICAL-DECISION-v1.0.md) and Central's [Telemetry Ingestion Contract](https://github.com/simfinance/nadi-central/blob/main/docs/api/telemetry-ingestion-security-contract-v1.1.md).

## Installation and registration

The supported package workflow is:

```bash
composer require nadi/laravel-agent
php artisan nadi:install
```

The installer registers the current Laravel application with Central and explicitly sends `agent.core_installed: false`. The stable public `agent_instance_id` is persisted locally before enrollment so a retry reuses the same producer identity.

No Agent Core binary is downloaded or installed by this package. The installer does not use sudo, a privileged helper, enrollment token, bearer credential, signing key, or signed activation grant.

## Approval polling

`php artisan nadi:poll` posts the public `agent_instance_id` to:

```text
POST /api/v1/nadi/agent/control/poll
```

The Laravel Agent selects its own `application_id` from Central's response and stores the returned monitoring state in private application storage. The state has a short validity window. A missing, stale, disabled, or mismatched state blocks collection and delivery.

The package schedules `nadi:poll` every minute through Laravel's scheduler.

## Direct telemetry

`php artisan nadi:push` refreshes approval first, then collects only approved capabilities from the package's local collection services. It sends records directly to:

```text
POST /api/v1/nadi/agent/telemetry/batches
```

The batch envelope contains:

- `protocol_version`
- `batch_id`
- `agent_instance_id`
- `sent_at`
- `records`

Each record contains a UUID `record_id`, stream, per-stream sequence, observation and collection timestamps, `application_id`, and data.

Implemented application streams:

| Stream | Collection |
|---|---|
| `application_metrics` | PHP/Laravel runtime, application, and filesystem metrics |
| `database_metrics` | Database connectivity and bounded database probe metrics |
| `queue_metrics` | Queue worker visibility, heartbeat, and job metrics |
| `scheduler_metrics` | Scheduler heartbeat and scheduled task metrics |
| `application_events` | Bounded application event summaries, when Central enables log ingestion |
| `application_logs` | Bounded exception summaries, when Central enables log ingestion |

The package does not send host/server/Nginx streams. Those belong to Agent Core.

## Retry behavior

Before sending a new batch, the package retries the locally persisted pending batch. It clears that batch and advances sequence state only after Central acknowledges a successful response. A failed request leaves the pending batch in place for the next scheduled run.

The spool is bounded by the Central batch contract (maximum 500 records and 1 MiB). Local files are stored under `storage/app/private/nadi` with restrictive permissions.

## Scheduling

The service provider registers polling and push commands every minute. The host must run Laravel's scheduler:

```cron
* * * * * cd /path/to/application && php artisan schedule:run >> /dev/null 2>&1
```

If the scheduler is not running, the operator can invoke `nadi:poll` and `nadi:push` manually.

## Scope isolation

- Central approves each Laravel application independently.
- Agent Core approval or installation does not authorize or block Laravel application telemetry.
- Laravel application approval does not authorize host telemetry.
- Central remains the source of truth and validates producer/application association, stream scope, payload size, and log sanitization.
