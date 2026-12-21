# Installer Boundary — Laravel Agent

> **Status:** The former privileged Agent Core provisioning flow is superseded by the direct Laravel Agent installation path.

## Supported installation

```bash
composer require nadi/laravel-agent
php artisan nadi:install
```

The Laravel package does not install or configure NADI Agent Core. It does not download a Go binary, install systemd units, create a service account, modify Nginx, request sudo, or install a root-owned helper.

## Current installer behavior

1. Build the current Laravel application's registration manifest.
2. Reuse or create a stable public `agent_instance_id`.
3. Submit the server association and application registration directly to Central.
4. Set `agent.core_installed: false`.
5. Persist Central's application ID/key and producer identifier under Laravel private storage.
6. Poll Central for the application approval state.

Registration does not activate monitoring. A Central administrator must approve the application.

## Independent producer boundary

Laravel Agent collects and sends application, PHP/Laravel, database, queue, scheduler, event, and application-log telemetry directly to Central. NADI Agent Core is a separate optional product that collects host/server telemetry. Neither product is a mandatory transport for the other.

## Retired installer mechanisms

The following are not part of the Laravel Agent installation path:

- Privileged provisioning helper and sudo authorization.
- Agent Core binary download and release manifest verification.
- Enrollment token or token stdin.
- Ed25519 or signed Activation Grant bootstrap.
- Root-owned activation-state broker.
- Per-agent or per-application bearer credentials.
