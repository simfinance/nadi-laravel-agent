# ADR-0006: Approval-only Agent identity and HTTPS release delivery

- Status: Accepted
- Date: 2026-12-17
- Scope: NADI Central, NADI Go Agent, and NADI Laravel Agent

## Context

The earlier enrollment and activation design included one-time enrollment tokens, Agent/application bearer credentials, signed Activation Grants, and signed release manifests. Those mechanisms added operational complexity and were not required for the agreed deployment model.

The agreed model is one Agent per server, multiple Laravel applications per Agent, Agent-initiated outbound HTTPS, and explicit administrator approval in Central before telemetry begins.

## Decision

- `agent_instance_id` is the public Agent identifier; it is not a secret or bearer token.
- Enrollment creates pending Agent and application registrations without an enrollment token.
- Control polling and telemetry submission identify the Agent by `agent_instance_id`; they do not use Agent or application bearer credentials.
- Central administrator approval is the activation gate for the Agent and each application.
- The Agent polls Central and starts operational collection only after approval and monitoring-enabled state are reported.
- Release manifest and Agent artifact delivery use HTTPS. No release signature or publisher checksum is required.
- The Agent initiates all connections to Central. Central never pulls telemetry from application servers.
- The local root-owned broker publishes only the current approval/activation state to each Bridge. It does not transfer application credentials.
- Per-application PHP-FPM runtime UID/GID separation remains required for local Bridge configuration isolation.

## Consequences

- Central must rate-limit and validate the public Agent-facing enrollment, control-poll, and telemetry endpoints.
- Central must verify Agent/server/application ownership and enforce approval on every telemetry ingestion.
- Agent and Bridge must fail closed when approval state is missing, stale, disabled, or mismatched.
- HTTPS/TLS protects release and telemetry transport; the design does not claim cryptographic Agent identity or signed payload authenticity.
- The accepted public-identifier model permits spoofing tradeoffs; this is an explicit design decision, not a secret-based authentication scheme.
- Administrative login remains authenticated independently of the Agent-facing API.
