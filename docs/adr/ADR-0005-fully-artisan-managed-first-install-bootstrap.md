# ADR-0005: Fully Artisan-Managed First-Install Bootstrap

- Status: Proposed
- Date: 2026-12-03
- Owners: NADI project owner and maintainers
- Scope: Remove all NADI-specific host preparation from the customer installation path
- Supersedes: The infrastructure-managed first-install trust prerequisites in ADR-0004
- Authority: NADI Master Architecture Technical Specification v1.0, sections 12.1–12.3; explicit project requirement that customer installation consists only of Composer and Artisan

## Context

The approved customer workflow is exactly:

```bash
composer require nadi/laravel-agent
php artisan nadi:install
```

The current ADR-0004 implementation does not satisfy that requirement. It requires infrastructure to preinstall the NADI APT source, archive keyring, and root-owned `nadi-apt-bootstrap` executable. The current Bridge also checks those items before it can proceed. These requirements must be removed from the customer host's pre-install state.

This ADR does not authorize Composer scripts to perform privileged operations. Composer remains an unprivileged package installation step. The explicit Artisan command is the only NADI installation entry point and may request ordinary host-approved administrator authorization interactively.

## Decision proposed

Move first-install trust bootstrap into the explicit Artisan transaction while retaining independent cryptographic verification and ensuring root never executes an untrusted file from an application-writable directory.

The initial trust chain is proposed as follows:

1. Artisan fetches the signed Central release manifest and verifies it with the pinned Ed25519 release key already shipped in the Bridge.
2. Artisan fetches the host-bootstrap release bundle: architecture-specific bootstrap executable, archive public keyring, APT source definition, checksum manifest, and detached checksum signature.
3. Artisan verifies the detached checksum signature with `gpgv`, and requires the VALIDSIG fingerprint to equal the archive-signing fingerprint pinned in the Bridge. The keyring is treated as untrusted until this verification succeeds.
4. Artisan verifies the bootstrap executable, keyring, and source-definition digests against the authenticated checksum manifest.
5. Artisan requests host-approved sudo authorization using an interactive terminal. The Bridge does not read, store, or forward the administrator password.
6. Using only fixed absolute OS utilities and fixed target paths, Artisan copies the verified bootstrap executable to a root-owned location under `/usr/libexec/nadi`. It then hashes the root-owned copy and compares the digest with the authenticated checksum manifest before executing it. No executable from the Laravel application tree is ever run as root.
7. The now root-owned bootstrap executable independently validates the bounded request, the signed Central manifest, the archive signing fingerprint, the checksum signature, and every bundle digest. It installs the dedicated archive keyring and exactly one validated HTTPS APT source definition using fixed paths and atomic root-owned writes.
8. The bootstrap runs APT against only the NADI source and installs the exact helper package version selected from the independently verified Central manifest. It verifies package name, version, architecture, executable path, ownership, mode, and helper bytes.
9. Artisan invokes the fixed root-owned provisioning helper through the existing strict stdin protocol. Installation, enrollment, and service activation remain separate transaction phases with existing rollback and outcome rules.
10. Monitoring remains blocked until Central approval and a valid acknowledged Activation Grant.

The host-bootstrap release bundle must authenticate all inputs needed to establish the APT trust configuration. It must not accept arbitrary caller-supplied repository URLs, suites, package names, executable paths, APT arguments, systemd units, users, groups, or file modes. The bootstrap source definition must be included in the signed checksum set and validated against the exact supported NADI repository origin and allowed suites.

## Privilege boundary

- `composer require` must never invoke sudo, APT, dpkg, systemctl, or any root provisioning operation.
- `php artisan nadi:install` runs as a non-root application deployment account.
- Artisan may call `sudo -v` to request ordinary host-approved authorization.
- Root may copy a verified bootstrap artifact into a fixed root-owned path using fixed OS utilities, but must verify the resulting root-owned bytes before executing them.
- Root must never execute a script, binary, package maintainer script, or helper directly from a Laravel application, Composer vendor, temporary, or other deployment-user-writable directory.
- All privileged operations after bootstrap use fixed absolute executable paths, fixed argument vectors, strict bounded JSON over stdin, and fixed destinations.
- The dedicated runtime identity remains non-root `nadi-agent`.
- If host policy denies administrator authorization, Artisan fails with a clear message. It must not request manual NADI-specific OS setup or weaken trust checks.

## Required implementation work

### Laravel Bridge

- Remove APT source, APT keyring, and preinstalled bootstrap executable from preflight prerequisites.
- Retain supported OS, architecture, PHP/Laravel, systemd, sudo, required OS utilities, application runtime identity, and non-root checks.
- Add a host-bootstrap bundle client that downloads only fixed release asset names over HTTPS with redirects disabled or constrained to HTTPS.
- Verify the detached OpenPGP signature and exact pinned signing fingerprint before trusting checksum data.
- Verify every downloaded bundle asset digest and stage artifacts in a private directory.
- Add a fixed-command bootstrap installer that copies the verified bootstrap to its root-owned path, verifies the root-owned copy, and then invokes only that fixed path.
- Keep enrollment token acquisition after successful Agent installation.
- Never print or persist enrollment credentials.

### Agent

- Extend the bootstrap request schema to carry the authenticated bootstrap bundle material required to initialize APT trust.
- Independently verify all signatures, fingerprints, digests, versions, architecture, source URL, suite, and package identity.
- Create root-owned APT keyring and source files atomically with strict owner/mode/symlink checks.
- Restrict APT to the dedicated NADI source and isolated package-list/cache directories.
- Keep the helper package payload limited to the exact expected helper executable; no maintainer scripts or unexpected dependencies.
- Add rollback and idempotence behavior for partial trust-bootstrap and package-install failures.

### Central and release pipeline

- Publish a machine-readable host-bootstrap bundle index and source definition as release assets.
- Sign the checksum manifest with the separately managed OpenPGP archive-signing key.
- Ensure the bundle is published before the matching Agent release is offered.
- Preserve the separate Ed25519 Central manifest trust anchor and OpenPGP APT archive trust anchor.
- Never expose signing private keys in artifacts, logs, or application responses.

## Acceptance criteria

The change is not complete until all of the following pass:

1. On a clean supported Ubuntu VM with no NADI-specific APT source, keyring, bootstrap executable, helper, or sudoers entries, the customer needs only the two commands at the top of this ADR.
2. Artisan requests host-approved sudo interactively and fails closed when authorization is denied.
3. Composer installation performs no privileged host changes.
4. A modified bootstrap binary, keyring, source definition, checksum manifest, signature, or Central manifest is rejected before privileged execution or package installation.
5. Root never executes a file from a deployment-user-writable path.
6. Re-running Artisan is idempotent and does not downgrade a newer Agent or helper.
7. Failure at each transaction phase produces an explicit outcome and safe rollback or recovery state.
8. AMD64 and ARM64 clean-VM integration tests pass.
9. Enrollment is not attempted until Agent installation is verified.
10. Monitoring does not start until Central approval and a valid acknowledged Activation Grant are present.

## Status note

This ADR is a proposed implementation contract, not evidence that the implementation or acceptance tests are complete. ADR-0004 remains historical context until this proposal is implemented, reviewed, and accepted. The customer-facing installation requirement remains exactly Composer followed by Artisan; no Ansible, manual APT configuration, manual binary installation, or NADI-specific sudoers setup may be added to that workflow.
