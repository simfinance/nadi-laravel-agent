# ADR-0004: Artisan-Managed Installation of the Signed Provisioning Helper

- Status: Accepted
- Date: 2026-12-02
- Owners: NADI project owner and Laravel Bridge maintainers
- Scope: First-install bootstrap of the root-owned NADI provisioning helper
- Supersedes: The administrator-manual helper package installation described in the previous privileged provisioning boundary
- Authority: NADI Master Architecture Technical Specification v1.0, sections 12.1–12.3; NADI Agent-side Monitoring Specification v1.0

## Context

The current installer requires the root-owned helper at `/usr/libexec/nadi/nadi-provision` to exist before `php artisan nadi:install` can proceed. The Agent repository already produces an architecture-specific Debian package containing the signed Agent/helper executable, but its current bootstrap procedure requires an administrator to download, verify, and install that package manually.

That manual package installation conflicts with the approved customer-facing workflow: Composer installation followed by one Artisan installer command. At the same time, allowing sudo to execute a package file or bootstrap script from the writable Laravel application tree would create a privilege-escalation path.

The Master Architecture explicitly permits the installer to request narrowly scoped sudo authorization for required OS provisioning, while prohibiting Composer scripts from performing privileged provisioning. Infrastructure remains responsible for host trust anchors and sudo policy.

## Decision

The Artisan installer may bootstrap the NADI provisioning helper through the host's trusted APT package manager. It must never run `dpkg`, a shell, a downloaded script, or a package-local executable as root.

The bootstrap trust chain is:

1. Infrastructure provisions a root-owned NADI APT source definition and a dedicated NADI archive keyring through its trusted host-management channel.
2. The APT source uses `Signed-By` to bind the NADI repository to that dedicated OpenPGP archive keyring. This APT archive key is a separate trust anchor from the existing raw Ed25519 Agent manifest-signing key. The repository publishes signed `InRelease` metadata and architecture-specific `nadi-provision-helper` packages.
3. Infrastructure provisions sudoers authorization for the exact deployment account and the fixed APT/helper commands below.
4. Artisan downloads and verifies the signed Central Agent release manifest and stages the matching Agent artifact as it does today.
5. Artisan invokes only the fixed, non-interactive APT update and package-install commands through `/usr/bin/sudo -n`.
6. APT verifies repository metadata and package checksums using the dedicated archive key. The helper package is constrained to the expected package name and contains exactly the fixed helper executable, with no maintainer scripts or dependencies.
7. Artisan verifies the installed Debian package identity/version/architecture and the helper's root-owned path, mode, and protocol compatibility before submitting any provisioning request.
8. The existing three-operation helper protocol remains unchanged: `install_agent`, `enroll_agent`, and `start_agent`.

The package version installed by APT must match the Agent version selected from the signed Central manifest. If the exact version is not the APT candidate, the installer stops before enrollment. The APT repository must therefore publish the helper package for each supported Agent release and architecture before that Agent release is offered to customers.

## Fixed sudo authorization

The deployment user invokes only these fixed commands:

```sudoers
<installer-user> ALL=(root) NOPASSWD: /usr/bin/apt-get update
<installer-user> ALL=(root) NOPASSWD: /usr/bin/apt-get install -y --no-install-recommends --no-remove nadi-provision-helper
<installer-user> ALL=(root) NOPASSWD: /usr/libexec/nadi/nadi-provision --request-stdin
```

Replace `<installer-user>` with the exact non-root Unix account that runs Artisan. The sudoers file must be root-owned, mode `0440`, and pass `visudo -cf`.

The package must use the exact argument vectors above. It must not accept a caller-selected package name, version, repository, APT option, command, service name, path, user, group, or file mode. No wildcard, shell, `dpkg`, `apt`, `aptitude`, general root command, or interactive sudo authorization is permitted.

The APT source file, OpenPGP archive keyring, and APT pinning policy must be root-owned and not writable by the deployment user. The installer validates the expected source configuration, dedicated keyring path, and candidate package origin before invoking APT. The NADI package origin must be pinned so an unrelated configured repository cannot satisfy the package name. The APT archive signing key must be held under separate protected custody; it must not be derived from or substituted with the existing raw Ed25519 manifest-signing key.

The package is intentionally installed without dependencies or maintainer scripts. CI must fail if the package contains any maintainer script, additional file, dependency, or unexpected owner/mode. The only payload is:

- `/usr/libexec/nadi/nadi-provision` — root:root, mode `0755`

The helper remains the same release binary whose bytes are covered by the signed Central Agent manifest. The APT package must be built from that exact artifact and must not contain an independently built or unsigned executable.

## Installer behavior and fail-closed sequence

- Preflight rejects UID 0 and validates the deployment account, sudo, APT binary, root-owned APT source/keyring configuration, supported OS/architecture, disk space, and network access.
- The signed Central manifest and selected Agent artifact are verified before the helper package is installed.
- The installer runs `sudo -n -- /usr/bin/apt-get update`, then `sudo -n -- /usr/bin/apt-get install -y --no-install-recommends --no-remove nadi-provision-helper`.
- It verifies the installed package name, exact version, architecture, fixed helper path, root ownership, exact mode, non-symlink ancestry, and helper protocol compatibility.
- Only then may it invoke `sudo -n -- /usr/libexec/nadi/nadi-provision --request-stdin` with one bounded JSON request per fixed operation.
- If APT authorization, repository signature, package identity, package version, helper trust, or protocol validation fails, Artisan stops. It must not fall back to direct `dpkg`, shell commands, manual installation instructions, or an alternate helper path.
- Composer scripts never invoke sudo or APT. Only the explicit Artisan command performs the bootstrap.
- Enrollment remains a separate one-use operation. No token is requested or sent until `install_agent` confirms successful installation.
- Monitoring remains blocked until Central approval, a valid signed Activation Grant, and accepted grant acknowledgement are present.

## Infrastructure prerequisites

The only remaining host-level prerequisites are:

- NADI APT repository source configured with a dedicated `Signed-By` keyring.
- The matching NADI archive public key installed through a trusted infrastructure channel.
- Exact sudoers entries above for the deployment account.
- Supported Ubuntu/Debian release and architecture, with APT and systemd available.
- Network access to the configured NADI APT repository and NADI Central.

These are trust-policy provisions owned by infrastructure; they are not manual Agent installation steps. The developer's installation workflow remains:

```bash
composer require nadi/laravel-agent
php artisan nadi:install
```

## Upgrade, rollback, and uninstall

- The helper package is upgraded only through the same signed APT repository and exact fixed package command.
- The helper version must match the Agent release version before the helper handles that release's provisioning protocol.
- APT package rollback is not automatic. If package installation or verification fails, Artisan stops before enrollment and reports the package state without attempting to replace the helper through an untrusted path.
- The helper package is a system-wide prerequisite for one Agent per server and multiple Laravel applications. Removing one Laravel Bridge application must not remove the helper or shared Agent.
- Full Agent uninstall must first use a separately specified fixed helper operation to stop/remove only NADI-owned Agent resources, preserve application data and Central history, and verify transaction ownership. Helper package removal is a final explicit step and is not part of this bootstrap ADR.

## Security consequences

Positive:
- Restores the Composer + Artisan customer installation flow.
- APT verifies signed repository metadata and package hashes before root installation.
- Sudo is limited to two fixed APT commands and one fixed helper invocation.
- No root process executes files from the writable Laravel application tree.
- The helper binary is the same artifact covered by the signed Agent release manifest.
- The non-root deployment user, non-root `nadi-agent` runtime, enrollment boundary, and Activation Gate remain unchanged.

Costs and release gates:
- NADI must operate a signed APT repository for AMD64 and ARM64, with a separately managed OpenPGP archive-signing key.
- Infrastructure must install the APT trust anchor and exact sudoers policy once.
- The package release pipeline must publish and verify the APT repository metadata and package version before publishing the matching Agent manifest.
- The Laravel Bridge needs dedicated APT bootstrap, package identity, sudo policy, failure, and rollback tests.
- End-to-end testing is required on disposable supported Ubuntu hosts before production use.

## Approval record

The project owner approved the change to Artisan-managed signed helper installation and the narrowly scoped APT bootstrap mechanism on 2026-12-02. This ADR approves the architecture and implementation direction; it does not claim that the APT repository, sudoers deployment, installer implementation, or end-to-end validation are already complete.
