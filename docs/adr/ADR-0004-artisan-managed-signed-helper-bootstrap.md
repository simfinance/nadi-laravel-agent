# ADR-0004: Artisan-Managed Installation of the Signed Provisioning Helper

> **Superseded historical decision.** This ADR describes the former signed manifest, APT repository, bootstrap package, enrollment-token, and Activation Grant design. It is not the current installation contract. The current design is defined by [ADR-0006](ADR-0006-approval-only-agent-identity.md) and [the privileged provisioning boundary](../installer/PRIVILEGED-PROVISIONING-BOUNDARY.md).

- Status: Superseded
- Date: 2026-12-02
- Owners: NADI project owner and Laravel Bridge maintainers
- Scope: First-install bootstrap of the root-owned NADI provisioning helper
- Supersedes: The administrator-manual helper package installation described in the previous privileged provisioning boundary
- Authority: NADI Master Architecture Technical Specification v1.0, sections 12.1–12.3; NADI Agent-side Monitoring Specification v1.0

## Context

The current installer requires the root-owned helper at `/usr/libexec/nadi/nadi-provision` to exist before `php artisan nadi:install` can proceed. The Agent repository already produces an architecture-specific Debian package containing the signed Agent/helper executable, but its current bootstrap procedure requires an administrator to download, verify, and install that package manually.

That manual package installation conflicts with the approved customer-facing workflow: Composer installation followed by one Artisan installer command. At the same time, allowing sudo to execute a package file or bootstrap script from the writable Laravel application tree would create a privilege-escalation path.

The Master Architecture explicitly permits the installer to request narrowly scoped sudo authorization for required OS provisioning, while prohibiting Composer scripts from performing privileged provisioning. Infrastructure remains responsible for host trust anchors and sudo policy.

A direct sudoers rule for `apt-get install nadi-provision-helper` is insufficient: it cannot bind the requested package version to the exact signed Central manifest selected by Artisan. A sudoers entry with omitted command arguments would permit arbitrary APT arguments; a wildcard version argument would permit caller-selected package versions. Installing by package name and checking the version afterward can leave an unintended helper version installed even though enrollment is stopped.

## Decision

The Artisan installer may bootstrap the NADI provisioning helper through the host's trusted APT package manager, but only through a small, fixed, root-owned bootstrap executable provisioned by infrastructure. It must never run `apt-get`, `dpkg`, a shell, a downloaded script, or a package-local executable directly through sudo.

The bootstrap executable is installed at:

```text
/usr/libexec/nadi/nadi-apt-bootstrap
```

It must be root-owned, mode `0755`, non-writable by group/other, non-symlinked, and outside every application/package-writable directory. It is an infrastructure-managed trust component, not a Composer package payload. It accepts exactly one invocation form:

```text
/usr/libexec/nadi/nadi-apt-bootstrap --request-stdin
```

The request is one bounded JSON document on standard input containing the exact signed Central release manifest and detached signature. The bootstrap executable independently verifies the manifest using the NADI release public key and fingerprint embedded in its trusted binary build. It validates the product, trusted key ID/fingerprint, manifest schema, release version, and supported architecture before using the version. It must not trust a caller-supplied package name, version, repository, APT option, path, command, service name, user, group, or file mode.

The bootstrap executable then invokes only fixed absolute APT commands through an argument vector (never a shell):
- `/usr/bin/apt-get update`
- `/usr/bin/apt-get install -y --no-install-recommends --no-remove nadi-provision-helper=<version-from-verified-manifest>`

The exact package version is derived only from the independently verified manifest. The bootstrap executable validates the root-owned NADI APT source and dedicated archive keyring before invoking APT. The source is one HTTPS binary-repository entry and uses `Signed-By` to bind the NADI repository to that dedicated OpenPGP archive keyring. The bootstrap overrides APT source, preference, package-list, and cache paths so only this NADI source is visible to the helper bootstrap; unrelated host repositories cannot satisfy the package name. The repository publishes signed `InRelease` metadata and architecture-specific `nadi-provision-helper` packages. The APT archive key is a separate trust anchor from the raw Ed25519 Agent manifest-signing key.

The helper package is constrained to the expected package name and exact version from the signed manifest. It contains exactly the fixed helper executable, with no maintainer scripts or dependencies. The package version and architecture must match the selected Agent release. If the exact package version is unavailable from the isolated NADI repository, bootstrap stops without installing a different version.

The bootstrap trust chain is:

1. Infrastructure provisions the root-owned NADI APT source definition and dedicated OpenPGP archive keyring. Infrastructure also installs the root-owned bootstrap executable through its trusted host-management channel; the executable embeds the pinned raw Ed25519 release-verification public key and fingerprint.
2. The deployment account obtains host-approved sudo authorization. Artisan requests interactive authentication with `sudo -v`; a restricted host may instead provision exact-command sudoers entries for the two fixed NADI executables below.
3. Artisan downloads and verifies the signed Central Agent release manifest and stages the matching Agent artifact as it does today.
4. Artisan passes the exact manifest bytes and detached signature to the fixed bootstrap executable through standard input. The executable independently verifies the signature and extracts the exact release version/architecture.
5. The bootstrap executable validates the dedicated APT source and keyring, prepares isolated package-list/cache directories, runs the fixed APT update against only the NADI source, then installs only `nadi-provision-helper=<verified-version>`.
6. APT verifies repository metadata and package checksums using the dedicated archive key. CI verifies that the package contains only the exact helper executable and has no maintainer scripts or dependencies.
7. Artisan verifies the installed Debian package identity/version/architecture and the helper's root-owned path, mode, and protocol compatibility before submitting any provisioning request.
8. The existing three-operation helper protocol remains unchanged: `install_agent`, `enroll_agent`, and `start_agent`.

The APT repository must publish the helper package for each supported Agent release and architecture before that Agent release is offered to customers.

## Fixed sudo authorization

Artisan first runs `sudo -v` to request host authorization. On an interactive terminal, sudo prompts directly through the terminal; the Bridge never reads or stores the password. After authorization, the Bridge invokes only the two fixed NADI executables with `sudo -n`, relying on the sudo timestamp. A deployment account that already has ordinary host-approved sudo access does not need NADI-specific sudoers entries.

A host may instead grant a restricted deployment account only these two exact NOPASSWD commands:

```sudoers
<installer-user> ALL=(root) NOPASSWD: /usr/libexec/nadi/nadi-apt-bootstrap --request-stdin
<installer-user> ALL=(root) NOPASSWD: /usr/libexec/nadi/nadi-provision --request-stdin
```

Replace `<installer-user>` with the exact non-root Unix account that runs Artisan. The sudoers file must be root-owned, mode `0440`, and pass `visudo -cf`. These entries are an alternative for restricted accounts, not a prerequisite for accounts that already have ordinary sudo rights.

No direct sudo authorization is requested by the Bridge for `apt-get`, `apt`, `aptitude`, `dpkg`, a shell, or a caller-selected executable. No wildcard or caller-selected command argument is permitted. The bootstrap executable accepts only the fixed `--request-stdin` invocation and a bounded, strict request schema.

The APT source file, OpenPGP archive keyring, bootstrap executable, and sudoers policy must be root-owned and not writable by the deployment user. The bootstrap uses a dedicated source-list file and isolated package-list/cache directories, so no unrelated configured repository can satisfy the package name. The APT archive signing key must be held under separate protected custody; it must not be derived from or substituted with the existing raw Ed25519 manifest-signing key.

The package is intentionally installed without dependencies or maintainer scripts. CI must fail if the package contains any maintainer script, additional file, dependency, or unexpected owner/mode. The only payload is:

- `/usr/libexec/nadi/nadi-provision` — root:root, mode `0755`

The helper remains the same release binary whose bytes are covered by the signed Central Agent manifest. The APT package must be built from that exact artifact and must not contain an independently built or unsigned executable.

## Installer behavior and fail-closed sequence

- Preflight rejects UID 0 and validates the deployment account, supported Ubuntu/Debian OS, sudo, APT/dpkg binaries, the non-root `_apt` sandbox account, root-owned NADI APT source/keyring configuration, root-owned bootstrap executable, supported architecture, disk space, and network access.
- The signed Central manifest and selected Agent artifact are verified before the helper package is installed.
- Artisan invokes only `/usr/bin/sudo -n -- /usr/libexec/nadi/nadi-apt-bootstrap --request-stdin`, passing the exact signed manifest and detached signature on standard input.
- The bootstrap executable independently verifies the signed manifest, validates the NADI APT trust configuration and package origin, and installs the exact package version derived from that manifest using fixed APT argument vectors.
- Artisan verifies the installed package name, exact version, architecture, fixed helper path, root ownership, exact mode, non-symlink ancestry, and helper protocol compatibility. The bootstrap also hashes the installed helper executable and requires its bytes to match the selected artifact SHA-256 in the signed Central manifest.
- Only then may Artisan invoke `/usr/bin/sudo -n -- /usr/libexec/nadi/nadi-provision --request-stdin` with one bounded JSON request per fixed operation.
- If bootstrap authorization, manifest signature, repository signature, isolated repository source, package identity/version, helper trust, or protocol validation fails, Artisan stops. It must not fall back to direct `apt-get`, `dpkg`, shell commands, manual installation instructions, or an alternate helper path.
- Composer scripts never invoke sudo or APT. Only the explicit Artisan command performs the bootstrap.
- Enrollment remains a separate one-use operation. No token is requested or sent until `install_agent` confirms successful installation.
- Monitoring remains blocked until Central approval, a valid signed Activation Grant, and accepted grant acknowledgement are present.

## Infrastructure prerequisites

The trusted APT source uses the signed static repository published by the Agent repository's GitHub Pages deployment:

```text
deb [signed-by=/usr/share/keyrings/nadi-archive-keyring.gpg] https://simfinance.github.io/nadi-agent/apt rc main
```

Use `stable` instead of `rc` for stable installations. The repository is generated and served through GitHub Actions and GitHub Pages; no separately managed domain, DNS zone, object storage, or CDN is required for the current distribution design.

The only remaining host-level prerequisites are:

- NADI APT repository source configured with a dedicated `Signed-By` keyring.
- The matching NADI archive public key installed through a trusted infrastructure channel.
- Root-owned `/usr/libexec/nadi/nadi-apt-bootstrap` executable installed through a trusted infrastructure channel; it embeds the pinned raw Ed25519 release-verification public key and fingerprint.
- Host-approved sudo access for the deployment account, either ordinary administrator authorization or the restricted exact-command sudoers policy above.
- Supported Ubuntu/Debian release and architecture, with APT and systemd available.
- Network access to the configured NADI APT repository and NADI Central.

These are trust-policy provisions owned by infrastructure; they are not manual Agent installation steps. The developer's installation workflow remains:

```bash
composer require nadi/laravel-agent
php artisan nadi:install
```

## Upgrade, rollback, and uninstall

- The helper package is upgraded only through the same signed APT repository and exact fixed bootstrap command.
- The helper version must match the Agent release version before the helper handles that release's provisioning protocol.
- APT package rollback is not automatic. If package installation or verification fails, Artisan stops before enrollment and reports the package state without attempting to replace the helper through an untrusted path.
- The helper package is a system-wide prerequisite for one Agent per server and multiple Laravel applications. Removing one Laravel Bridge application must not remove the helper or shared Agent.
- Full Agent uninstall must first use a separately specified fixed helper operation to stop/remove only NADI-owned Agent resources, preserve application data and Central history, and verify transaction ownership. Helper package removal is a final explicit step and is not part of this bootstrap ADR.

## Security consequences

Positive:
- Restores the Composer + Artisan customer installation flow.
- Binds the exact helper package version to the independently verified signed Central release manifest before root installation.
- APT verifies signed repository metadata and package hashes before root installation.
- Sudo is limited to the fixed NADI bootstrap executable and the existing fixed provisioning-helper invocation.
- No root process executes files from the writable Laravel application tree.
- The helper binary is the same artifact covered by the signed Agent release manifest.
- The non-root deployment user, non-root `nadi-agent` runtime, enrollment boundary, and Activation Gate remain unchanged.

Costs and release gates:
- NADI must operate a signed APT repository for AMD64 and ARM64, with a separately managed OpenPGP archive-signing key.
- Infrastructure must install the APT trust anchor, root-owned bootstrap executable, and exact sudoers policy once.
- The package release pipeline must publish and verify the APT repository metadata and package version before publishing the matching Agent manifest.
- The Laravel Bridge needs dedicated bootstrap adapter, manifest verification, package identity, sudo policy, failure, and rollback tests.
- End-to-end testing is required on disposable supported Ubuntu hosts before production use.

## Approval record

The project owner approved the change to Artisan-managed signed helper installation and the narrowly scoped APT bootstrap mechanism on 2026-12-02. This ADR approves the architecture and implementation direction; it does not claim that the APT repository, host trust components, sudoers deployment, installer implementation, or end-to-end validation are already complete.
