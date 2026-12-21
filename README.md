# NADI Laravel Agent

> **Authoritative architecture:** [NADI Technical Decision v1.0](docs/NADI-TECHNICAL-DECISION-v1.0.md). This package's application collection and delivery behavior must remain consistent with it.

NADI Laravel Agent is the application-level collector for Laravel applications. It is an independent telemetry producer and sends its own application matrices directly to NADI Central. It is not merely a data source that Agent Core must poll and relay.

## Package

- Composer: `nadi/laravel-agent`
- Provider: `Nadi\\LaravelAgent\\NadiAgentServiceProvider`
- Installer: `php artisan nadi:install`
- PHP: 8.2+
- Laravel: 10–13

## Installation

```bash
composer require nadi/laravel-agent
php artisan nadi:install
```

The Artisan installer performs the required first-install provisioning and registration. Installation does not approve or activate monitoring. A Central administrator must approve the relevant application scope.

## Collection and direct delivery

Laravel Agent collects available:

- Laravel and PHP runtime/application health and metrics.
- Database probes and metrics.
- Queue and scheduler status/metrics/events.
- Application events and application logs.

Laravel Agent sends these matrices directly to Central over HTTPS/TLS after Central reports that its application scope is approved and active. Agent Core must not be required to forward this telemetry.

The package may expose local Bridge interfaces to support collection integration, but those interfaces are not the Central telemetry transport.

## Security model

Use HTTPS/TLS, public producer identification, Central approval checks, and ordinary payload validation. No enrollment token, per-agent/per-application bearer credential, Ed25519 signing, signed Activation Grant, or complex key lifecycle is required.

## Compatibility

- PHP 8.2+
- Laravel 10–13
- Linux host with systemd for the Agent Core provisioning path

See [Bridge Monitoring Contract](docs/BRIDGE-MONITORING-CONTRACT-v1.md), [ADR-0006](docs/adr/ADR-0006-approval-only-agent-identity.md), and [NADI Technical Decision v1.0](docs/NADI-TECHNICAL-DECISION-v1.0.md).
