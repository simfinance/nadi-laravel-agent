# NADI Laravel Agent

> **Authoritative architecture:** [NADI Technical Decision v1.0](docs/NADI-TECHNICAL-DECISION-v1.0.md).

NADI Laravel Agent is an independent application telemetry producer. It registers each Laravel application with NADI Central, polls its own approval state, collects application-level monitoring data, and sends its own telemetry directly to Central. It does not install, depend on, or relay telemetry through NADI Agent Core.

## Installation

```bash
composer require nadi/laravel-agent
php artisan nadi:install
```

The installer registers the current Laravel application with Central using `core_installed: false`. It does not require root, sudo, a Go binary, enrollment token, signing key, or bearer credential. Registration remains pending until a Central administrator approves the application.

## Direct application telemetry

The package collects available:

- Laravel and PHP runtime/application metrics.
- Database probes and metrics.
- Queue and scheduler status and metrics.
- Application events and bounded application log summaries.

The delivery path is:

```text
NADI Laravel Agent --------------------> NADI Central
  application/database/queue/scheduler
  event and application-log matrices
```

The package polls Central approval before each push. Pending, rejected, suspended, inactive, or stale approval state prevents telemetry delivery. Batches use public producer identity, application identity, stable record identifiers, per-stream sequence numbers, and a bounded local pending batch for retry.

## Scheduling

The package registers `nadi:poll` and `nadi:push` with Laravel's scheduler at one-minute intervals. Ensure the Laravel scheduler is running on the application host:

```cron
* * * * * cd /path/to/application && php artisan schedule:run >> /dev/null 2>&1
```

You can also run the commands manually:

```bash
php artisan nadi:poll
php artisan nadi:push
```

## Runtime requirements

- PHP 8.2+
- Laravel 10–13
- HTTPS connectivity to NADI Central
- Writable Laravel private storage for registration, approval state, and pending telemetry

## Approval and security

Central is the source of truth for application approval. `agent_instance_id` is a public identifier, not a secret. Transport uses HTTPS/TLS and ordinary Central payload/scope validation. No signed Activation Grant, enrollment token, bearer credential, Ed25519 signature, or agent key lifecycle is used.

The local Bridge endpoints remain available for local collection integration and are gated by the latest Central approval state. They are not a Central telemetry relay.

See [Direct Telemetry Implementation](docs/LARAVEL-AGENT-DIRECT-TELEMETRY.md), [Bridge Monitoring Contract](docs/BRIDGE-MONITORING-CONTRACT-v1.md), and [NADI Technical Decision v1.0](docs/NADI-TECHNICAL-DECISION-v1.0.md).
