> **Authoritative architecture:** [NADI Technical Decision v1.0](docs/NADI-TECHNICAL-DECISION-v1.0.md). This document governs the cross-repository roles, independent direct telemetry delivery by Agent Core and Laravel Agent, Central approval, installation, and the intentionally simple security model. If any statement below conflicts with it, the technical decision takes precedence.

# NADI Laravel Agent Bridge

Private Composer package connecting Laravel applications to the NADI Agent installed on the same host.

## Package

- Composer: `nadi/laravel-agent`
- Provider: `Nadi\\LaravelAgent\\NadiAgentServiceProvider`
- Installer: `php artisan nadi:install`
- PHP: 8.2+
- Laravel: 10–13
- Agent: Linux AMD64 and ARM64

## Installation

Configure read-only GitHub Composer authentication and add the private VCS repository to the application's root `composer.json`. See `docs/distribution/GITHUB-VCS-SETUP.md`.

```bash
composer require nadi/laravel-agent
php artisan nadi:install
```

The installer checks the host and PHP-FPM configuration, downloads the release manifest and Agent binary over HTTPS, installs the Agent and its root-owned provisioning helper, registers the server and applications with Central, and starts the Agent service.

The command can run as root or as a deployment user with ordinary sudo authorization. No NADI-specific sudoers file, APT repository, preinstalled helper, enrollment token, bearer token, source-IP allowlist, release signature, or release checksum is required.

## Approval and telemetry

1. The Agent registers the server and Laravel applications with Central.
2. Registration leaves applications pending; telemetry does not start.
3. The Agent polls Central using its public `agent_instance_id`.
4. A Central administrator approves the Agent and each application.
5. The Agent sends telemetry only after Central reports approval and monitoring enabled.

All telemetry connections are initiated outbound by the Agent over HTTPS. Central does not pull data from application servers. There is no Activation Grant or per-application bearer credential in this flow.

## Host and multi-application requirements

- Supported Ubuntu Linux with systemd; PHP 8.2+ with POSIX support.
- HTTPS `APP_URL`.
- Readable PHP-FPM pool configuration.
- A non-root PHP-FPM runtime identity per application, with distinct UID and GID values to preserve per-application Bridge configuration isolation.
- Root access or ordinary sudo rights for installation and service provisioning.

Install one Agent per server. Add further Laravel applications through `nadi-agent.additional_applications`; each application is registered separately and receives its own Bridge configuration. Do not install a second Agent for another application on the same host.

## Application metrics, events, and custom metrics

The Bridge collects application health, HTTP request and error metrics, database probes, queue and scheduler metrics, and bounded application events. Event records contain only a fixed event type, timestamp, and severity; they do not include exception messages or request payloads.

Custom metrics are opt-in. Add allowed names to `nadi-agent.metrics.custom_metric_names`, then inject `Nadi\\LaravelAgent\\Monitoring\\MetricsRecorder` and call `setCustomMetric('active_subscriptions', $value)`. Only allowlisted names and finite numeric values are accepted. Labels are not accepted, which bounds metric cardinality. A custom metric retains its latest value until updated.

## Operational status

Composer installation only installs the package. `nadi:install` registers the Agent and applications; it does not approve them or activate telemetry. CI covers package, provisioning, approval gating, and telemetry components. A real-host installation and Central approval test is still required in the target environment.

Never commit customer secrets, GitHub credentials, or Central administrator credentials.

## Maintainer validation

```bash
composer validate --no-check-publish
composer update --prefer-dist --no-interaction
composer lint
composer test
composer archive --format=zip
```

See `docs/distribution/GITHUB-VCS-SETUP.md` and `docs/distribution/RELEASE-PROCESS.md`.
