# NADI Laravel Agent Bridge

Private Composer package that integrates a Laravel application with NADI Central and the NADI Agent installed on the same host.

## Package

- Composer name: `nadi/laravel-agent`
- Source repository: private GitHub VCS repository `simfinance/nadi-laravel-agent`
- Laravel auto-discovery provider: `Nadi\\LaravelAgent\\NadiAgentServiceProvider`
- Installer command: `php artisan nadi:install`
- PHP baseline: PHP 8.2+
- Supported application framework constraints: Laravel 10, 11, 12, and 13
- Agent targets: Linux AMD64 and ARM64

## Installation

The package is distributed directly from the private GitHub repository through Composer's VCS driver. It does not use Private Packagist or GitHub Packages. Configure the deployment user's GitHub read-only Composer authentication and add the VCS repository to the Laravel application's root `composer.json` once; see `docs/distribution/GITHUB-VCS-SETUP.md`.

From the Laravel application directory, run:

```bash
composer require nadi/laravel-agent
php artisan nadi:install
```

The installer runs as the non-root application deployment user. It performs platform and PHP-FPM preflight, verifies the signed Central release manifest and the matching Agent binary, requests ordinary host-approved sudo authorization when needed, installs the verified Agent binary as the fixed root-owned provisioning helper, provisions the Agent, registers the application, and submits the one-time enrollment token. No NADI-specific APT repository, bootstrap package, preinstalled helper, or sudoers file is required.

The installer starts the Agent control plane after successful enrollment. Application monitoring remains gated: collectors and telemetry must not start until Central approval and a valid Activation Grant are received and verified.

Do not run Artisan as root. Do not upload this repository or its ZIP archive to a customer application server. The Agent binary is delivered from an immutable HTTPS release asset described by the signed Central manifest and reused as the provisioning helper during installation.

## Host and application requirements

- Ubuntu Linux host with systemd.
- PHP 8.2 or newer with sodium and POSIX extensions.
- A supported Linux AMD64 or ARM64 architecture.
- The application must have an HTTPS `APP_URL`.
- A readable PHP-FPM pool configuration with a verifiable non-root runtime identity.
- The application deployment user must have ordinary host-approved sudo rights for the installer to perform the required root-owned provisioning. The installer requests authorization through the interactive terminal; no NADI-specific sudoers file is required.

The installer fails closed when preflight, trust verification, artifact verification, or privileged provisioning checks fail. It does not silently modify Nginx, firewall, or network configuration.

## Multi-application hosts

One NADI Agent is installed per server. Additional Laravel applications on the same server are supplied through the package's `nadi-agent.additional_applications` configuration and are enrolled with distinct application identities and PHP-FPM runtime identities. Do not install a second Agent for another application on the same host.

## Package layout

- `src/`: Laravel Bridge, installer, security verifier, and monitoring integration.
- `config/nadi-agent.php`: package configuration.
- `routes/api.php`: private Bridge API routes.
- `resources/agent/`: embedded public trust anchors and versioned package assets.
- `tests/`: package tests (excluded from Composer dist).
- `docs/distribution/`: maintainer-only GitHub VCS and release procedures.

## Release and operational status

A successful Composer installation only installs the Laravel package. A successful `nadi:install` provisions and enrolls the server Agent; it does not mean an application has been approved or that telemetry is active.

Do not enable monitoring manually. Central approval and a valid, correctly scoped Activation Grant remain mandatory. Release publication and CI validation do not replace end-to-end installation, enrollment, activation-gating, multi-application, update, repair, rollback, and uninstall tests on supported hosts.

Never commit release-signing private keys, activation credentials, enrollment tokens, Agent credentials, or customer secrets to this repository.

## Maintainer validation

```bash
composer validate --no-check-publish
bash scripts/verify-package-artifacts.sh
composer update --prefer-dist --no-interaction
composer lint
composer test
composer archive --format=zip
```

See `docs/distribution/GITHUB-VCS-SETUP.md` and `docs/distribution/RELEASE-PROCESS.md` for publisher operations.
