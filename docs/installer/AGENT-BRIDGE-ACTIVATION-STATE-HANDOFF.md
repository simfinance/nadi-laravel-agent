# Laravel Agent Central Approval State

> **Architecture authority:** [NADI Technical Decision v1.0](../NADI-TECHNICAL-DECISION-v1.0.md).

## Current flow

1. `php artisan nadi:install` registers the Laravel application directly with Central and sends `agent.core_installed: false`.
2. Central returns the public `agent_instance_id`, server association, application ID, and application key.
3. Laravel Agent persists those registration identifiers in its private application storage.
4. `php artisan nadi:poll` asks Central for the current application approval and monitoring state.
5. The latest control response is stored locally with a short validity window.
6. The Bridge and direct telemetry sender permit only approved capabilities while that state remains fresh.
7. `php artisan nadi:push` refreshes approval before delivery and sends application telemetry directly to Central.

Agent Core is not required to publish this state, run a local broker, or relay application telemetry.

## Local state

Registration and control state are stored under:

```text
storage/app/private/nadi/
    agent-instance-id
    registration.json
    control-state.json
    sequences.json
    pending-batch.json
```

The public agent instance identifier is stable across reinstall attempts. The local control state contains the application ID/key, approval boolean, allowed capabilities, observation timestamp, and expiry. It is not a signed grant or credential.

Missing, malformed, mismatched, expired, or inactive state denies Bridge access and telemetry delivery. A fresh Central control poll is required to restore access after expiry.

## Capability mapping

- `application_metrics`: health, metrics, info, and application event collection where log ingestion is enabled.
- `database_monitoring`: database endpoint and database telemetry.
- `queue_monitoring`: queue endpoint and queue telemetry.
- `scheduler_monitoring`: scheduler endpoint and scheduler telemetry.
- `application_logs`: bounded application log summaries and application event delivery when Central enables log ingestion.

Central currently reports application monitoring as a whole plus the global log-ingestion setting. The Laravel Agent maps that response to the supported capability set; it does not invent per-capability administrator approval.

## Security boundary

- Agent-to-Central requests use HTTPS/TLS.
- The public `agent_instance_id` is an identifier only.
- No bearer token, enrollment token, signed Activation Grant, signature verification, root-owned broker, or per-application secret is used.
- Local state is stored with restrictive file permissions as an operational safeguard, not as cryptographic sender authentication.
