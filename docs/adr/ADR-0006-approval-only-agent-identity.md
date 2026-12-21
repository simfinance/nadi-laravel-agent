# NADI Laravel Agent — Approval-Only Identity and Direct Telemetry

- Status: Accepted; governed by the cross-repository technical decision
- Date: 2026-12-21
- Scope: NADI Central, NADI Agent Core, and NADI Laravel Agent

> **Authoritative decision:** [NADI Technical Decision v1.0](../NADI-TECHNICAL-DECISION-v1.0.md). This ADR records the Laravel Agent implications and does not supersede the master decision.

## Decision

- Composer plus `php artisan nadi:install` is the supported installation path.
- Installation registers the producer but does not approve or activate monitoring.
- A Central administrator approves the Agent Core and application monitoring scopes.
- Laravel Agent is an independent telemetry producer with its own registered producer identity and application association.
- Laravel Agent sends its application telemetry directly to Central. Agent Core must not be a required relay.
- Central remains the source of truth for registration, approval, suspension, and monitoring state.
- Laravel Agent sends only when its own application scope is approved and active.
- `agent_instance_id` is a public identifier, not a secret or bearer credential.
- Agent-to-Central transport uses HTTPS/TLS and ordinary payload/scope validation.

## Explicitly excluded

- Enrollment tokens and one-time bootstrap secrets.
- Agent or application bearer credentials.
- Ed25519 or other telemetry signing.
- Signed Activation Grants.
- Credential rotation or agent key lifecycle workflows.
- Mandatory source-IP allowlists or custom challenge-response protocols.

## Consequences

- Central must distinguish Agent Core telemetry from Laravel Agent telemetry and authorize each producer/scope independently.
- Laravel Agent requires its own direct Central control/approval check and telemetry delivery path.
- The local Bridge may support application collection, but must not make Agent Core responsible for forwarding Laravel telemetry.
- Pending, rejected, suspended, or inactive application scopes do not send telemetry.
- Any legacy implementation relying on Agent-Core-mediated Bridge collection is a migration gap, not the target design.
