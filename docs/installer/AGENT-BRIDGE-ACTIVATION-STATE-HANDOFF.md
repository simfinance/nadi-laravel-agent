# Agent-to-Bridge Approval State Handoff

Status: implemented contract for the approval-only Agent/Bridge flow.

## Purpose

The Laravel Bridge must remain inactive until the Go Agent has received a fresh Central control-poll response showing that the application is approved and monitoring is enabled. The Bridge reads a local status assertion published by the Agent through the root-owned handoff broker.

This is a local status handoff. It is not a signed Activation Grant, an enrollment token, a bearer credential, or proof based on possession of a secret.

## Authority and flow

1. The Agent registers with Central using its public `agent_instance_id`.
2. Central creates pending Agent/application registrations.
3. The Agent polls Central for Agent status plus current application registration, activation, and monitoring state.
4. A Central administrator approves an application registration. Approval of the first application also changes the parent Agent status from `pending` to `approved`; every application remains independently gated.
5. After Central reports approval and monitoring enabled, the Agent publishes the effective state through the local broker.
6. The Bridge enables only the endpoints allowed by the published capability list.

All Agent-to-Central traffic is outbound HTTPS. Central does not pull telemetry from application servers.

## Local transport and storage

The Agent publishes status through the root-owned local Unix-socket broker. The broker validates the kernel peer UID, fixed application mapping, request schema, bounded capabilities, timestamp window, and monotonic update order. It does not accept caller-supplied destination paths.

The broker writes one state file per application under:

```text
/run/nadi/bridge-state/<application-id>.json
```

The file is root-owned, readable by the registered application runtime group, and not writable by the Laravel runtime. Writes use atomic replacement. The Bridge reads only its configured application state file.

The current socket path is `/run/nadi/credential-handoff.sock`; the historical name does not indicate that credentials are transferred. The broker publishes approval state only.

## State assertion

Protocol version 1 contains:

- `protocol_version`
- `operation = publish_activation_state`
- `application_id`
- `application_key`
- `activation_state`
- `monitoring_enabled`
- `capabilities`
- `observed_at`
- `valid_until`

Allowed activation states are `pending_approval`, `pending_activation`, `active`, `suspended`, `revoked`, and `unknown`.

There is no `grant_acknowledged` field and no grant payload. The Agent publishes an active assertion only after Central reports Agent status `approved` and the exact application approved/active with monitoring enabled. A positive Bridge decision requires:

- `activation_state = active`
- `monitoring_enabled = true`
- application ID and key match the local installation
- the assertion is fresh and not expired
- the requested endpoint capability is present

The assertion validity window is bounded. A missing, malformed, stale, expired, or mismatched state denies access.

## Bridge configuration and isolation

The installer writes a root-owned configuration file under:

```text
/var/lib/nadi-bridge/config/<sha256(canonical-application-base-path)>.json
```

It contains only the application ID/key, enabled state, and fixed activation-state path. It contains no credential file, bearer token, IP allowlist, or grant payload.

Each Laravel application must have its own non-root PHP-FPM runtime UID and GID. This keeps each application's Bridge configuration readable only by its registered runtime identity. One Agent service can still manage multiple applications on the same host.

## Authorization

Bridge routes use the package-enabled check and the capability-aware activation-state reader. They do not require an Authorization header, bearer credential, source-IP allowlist, or application credential file.

Central currently approves each application as a whole and Control Poll returns the approved/active/monitoring-enabled state, not a per-capability selection. After that state is confirmed, the Agent publishes the fixed standard monitoring capability set supported by this release. The Bridge checks the exact capability required by each endpoint. Unknown or absent capabilities deny access. Granular per-capability administrator selection is not part of the current contract.

## Required tests

- Pending, suspended, revoked, disabled, stale, expired, and mismatched states deny access.
- Active state without the endpoint capability denies access.
- Active state with the required capability permits the endpoint.
- Each application's runtime identity can read only its own configuration and state.
- A broker request from an unexpected peer UID is rejected.
- Invalid mappings, symlinks, malformed JSON, oversized requests, and stale updates are rejected.
- No token, bearer credential, grant, or secret is written to the state file or response.
