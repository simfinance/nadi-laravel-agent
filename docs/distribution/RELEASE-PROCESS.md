# NADI Composer package release process

## Release flow

1. Merge reviewed Laravel Bridge changes into `main` in `simfinance/nadi-laravel-agent`.
2. Build and validate Linux AMD64 and ARM64 Agent binaries in `simfinance/nadi-agent`.
3. Publish immutable Agent release assets to the HTTPS artifact location used by Central.
4. Update Central's plain JSON release manifest to reference the exact published HTTPS artifacts.
5. Run CI for Central, Go Agent, and Laravel Bridge.
6. Create an immutable Composer Git tag only after the package and Agent release checks pass.
7. Verify that a read-only deployment identity can resolve and install the tag directly through Composer VCS.

## Release manifest contract

The Bridge retrieves the manifest from Central over HTTPS. The manifest contains release identity, version, protocol version, release timestamp, and artifact entries with operating system, architecture, filename, HTTPS URL, and size.

The installer validates the manifest schema, product/version identity, HTTPS artifact URLs, and size bounds. There is no detached signature, signing key, publisher checksum, or checksum file in this release flow. HTTPS/TLS protects the transport.

The Laravel Composer package does not bundle Agent binaries. The installer downloads the correct Agent artifact from the Central manifest.

## Installer flow

Run `php artisan nadi:install` from the Laravel application directory. It:

1. Performs platform, PHP, systemd, and PHP-FPM runtime preflight.
2. Downloads the Central manifest and matching Agent binary over HTTPS.
3. Installs the Agent and root-owned provisioning helper.
4. Provisions the Agent service and per-application Bridge mappings.
5. Registers the server and applications with Central.
6. Starts the Agent control plane in pending-approval mode.

The installer can run as root or through ordinary sudo authorization. It does not request an enrollment token, bearer token, Central source-IP allowlist, release signature, or release checksum. It does not install a NADI APT repository or modify Nginx, firewall, or network configuration.

## Approval gate

Registration is not activation. The Agent polls Central and keeps operational collection stopped while the Agent/application is pending. A Central administrator must approve the Agent and each application. The Agent starts sending the approved telemetry matrix only after Central reports the application approved and monitoring enabled.

The Agent initiates all telemetry connections outbound over HTTPS. Central does not pull data from application servers.

## Release checks

A Composer tag is ready only after:

- Central PHP tests and telemetry backend integration pass.
- Go Agent unit, race, vet, and AMD64/ARM64 build checks pass.
- Laravel package lint, unit/feature tests, and Composer archive checks pass.
- Approval gating and per-application Bridge configuration tests pass.
- The release manifest references real HTTPS artifacts.
- A real-host install and Central approval test has been performed for the supported target environment.

CI does not replace a real-host installation test. Do not claim live installation, repair, update, rollback, or uninstall validation unless those operations have been exercised on a target host.

## Composer distribution

The package is distributed directly from the private GitHub repository using Composer's VCS driver. No Private Packagist subscription or GitHub Packages registry is required. Deployment hosts need a read-only GitHub credential for the package repository. See `docs/distribution/GITHUB-VCS-SETUP.md`.

Use immutable Git tags for production deployments; do not rely on a moving `dev-main` reference.
