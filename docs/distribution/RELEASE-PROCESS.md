# NADI Composer package release process

## Source and artifact release flow

1. Merge reviewed Laravel Bridge source changes into `main` in `simfinance/nadi-laravel-agent`.
2. Build and approve the Go Agent release in `simfinance/nadi-agent`, then publish immutable Linux AMD64/ARM64 release assets.
3. Verify the published Agent SHA-256 values against the approved release checksums.
4. Publish the Central release manifest. It must refer only to immutable HTTPS Agent artifact URLs and actual published assets.
5. Keep the Ed25519 release-signing private key under Central-side custody. It must never enter Git, GitHub Actions secrets, Composer archives, or customer servers.
6. Ensure the package's embedded public key and configured key ID match the Central release-signing key.
7. Complete package CI and host integration release gates before creating an immutable Composer Git tag.
8. Verify the tag is present in the private GitHub repository and that an authorized deployment identity can resolve and install it directly through Composer VCS.

## Central manifest contract

The Bridge retrieves the manifest using:

`GET https://nadi.pesantrenalirsyad.org/api/v1/nadi/releases/manifest`

Central returns the exact JSON manifest body and a detached Ed25519 signature, Base64 encoded, in the `X-NADI-Manifest-Signature` response header. The signature is calculated over the exact response-body bytes. The Bridge verifies those bytes before parsing or trusting manifest fields.

The manifest contains schema version, product, key ID, semantic version, protocol version, UTC release timestamp, and Agent artifact entries containing OS, architecture, filename, HTTPS URL, and lowercase SHA-256 digest.

The Bridge supports Linux `amd64` and `arm64`. PHP architecture names `x86_64` and `aarch64` are normalized to the corresponding manifest architecture identifiers.

## Release trust anchor

The package contains only the Ed25519 release public key at `resources/agent/release-signing-public.pem`. The matching private key remains under Central-side custody. The configured key ID is `nadi-agent-release-2026-01`; CI checks the public key's SHA-256 DER fingerprint against the approved value.

The Bridge verifies the detached signature before parsing JSON, then validates the manifest schema, release identity, timestamp, artifact metadata, HTTPS URLs, and SHA-256 format. The Agent artifact downloader verifies its digest before the file is used by the provisioning flow.

## Installer and provisioning flow

The `nadi:install` command is executed from the Laravel application directory as the non-root application deployment user. It:

1. Builds the current and configured additional-application inventory.
2. Performs platform, PHP, systemd, and PHP-FPM runtime identity preflight.
3. Verifies the signed Central release manifest and selects the matching Linux Agent artifact.
4. Downloads the Agent binary into private application staging and verifies its SHA-256 digest.
5. Requests the deployment user's host-approved sudo authorization.
6. Installs the verified Agent binary as the fixed root-owned provisioning helper.
7. Invokes the helper through the restricted stdin JSON protocol to provision the Agent and application mappings.
8. Submits the one-time enrollment token for Central registration.
9. Starts the Agent control plane after successful enrollment.

The Agent runtime must run as the dedicated non-root `nadi-agent` user under systemd. The installer must not run Artisan as root and must not silently modify Nginx, firewall, or network configuration.

Starting the Agent after enrollment is not application activation. The Agent must continue limited control polling while an application awaits approval. No operational collector, probe, spool, heartbeat, or telemetry may run for that application until Central approval and a valid, verified Activation Grant authorize it.

## Failure and recovery boundaries

- Manifest signature or artifact digest failure is a hard stop; unverified artifacts must not execute.
- Privileged provisioning is restricted to the root-owned helper protocol.
- Enrollment tokens must not be logged or persisted in plaintext beyond the immediate issuance/handoff boundary.
- A failed or ambiguous enrollment outcome must not trigger blind token reuse.
- Existing Agent identity and enrollment state must be verified before an install retry proceeds.
- Provisioning failures must preserve enough state for safe diagnosis and recovery; do not claim rollback unless the relevant operation and tests prove it.
- No install path may bypass approval or Activation Grant gating.

## Composer package release gates

A Composer tag is production-ready only after all are true:

- Package CI passes, including Composer metadata, PHP lint, PHPUnit, trust-anchor fingerprint, packaged artifact hashes, and dist-content checks.
- Both Agent architectures are available and match the signed Central manifest.
- The manifest signature verifies against the embedded public key and expected key ID.
- Agent artifact URLs are HTTPS and downloadable by customer servers without private GitHub package-source credentials.
- The provisioning helper and Agent runtime are installed with the intended root/non-root ownership boundaries.
- Enrollment, control polling, Activation Grant verification and acknowledgement, expiry/revoke behavior, and per-application isolation pass end-to-end tests.
- No operational telemetry is emitted before approval and a valid Activation Grant.
- Install, retry/recovery, update, repair, rollback, multi-application, and uninstall tests pass on supported targets.
- An authorized deployment identity can install the immutable Git tag directly from the private GitHub VCS repository using the documented Composer setup.

## Composer distribution

The package source is distributed directly from the private GitHub repository using Composer's VCS driver. No Private Packagist subscription or GitHub Packages registry is required. Deployment hosts need a read-only GitHub credential for the package repository. The setup is documented in `docs/distribution/GITHUB-VCS-SETUP.md`.

Use immutable Git tags for production package releases. Do not rely on a moving `dev-main` reference for a production deployment.
