# ADR-0005: Composer + Artisan Two-Command Installation

> **Superseded historical decision.** This ADR records an intermediate signed-release, enrollment-token, and Activation Grant design. Its installation-flow simplification remains historical context, but those trust mechanisms are not current. See [ADR-0006](ADR-0006-approval-only-agent-identity.md) and [the current privileged provisioning boundary](../installer/PRIVILEGED-PROVISIONING-BOUNDARY.md).

- Status: Superseded
- Date: 2026-12-08
- Owners: NADI project owner and maintainers
- Scope: Make first installation require only Composer and Artisan
- Supersedes: The host APT bootstrap and preinstalled-helper requirements in ADR-0004

## Context

The customer installation workflow is exactly:

```bash
composer require nadi/laravel-agent
php artisan nadi:install
```

The prior installer required a signed host-bootstrap bundle, an APT trust bootstrap, a separately published helper package, and additional host preparation. These steps delayed installation without adding value to the core monitoring workflow.

The project owner explicitly permits ordinary host-approved sudo access during the Artisan command. Composer must remain unprivileged.

## Decision

Use the signed Agent binary already downloaded by the Artisan installer as the provisioning helper. Do not install an APT repository, keyring, bootstrap executable, or helper .deb on the customer host.

The installation sequence is:

1. Composer installs the Laravel Bridge package without privileged scripts.
2. Artisan validates the supported Ubuntu/systemd host and Laravel PHP-FPM runtime identity.
3. Artisan fetches and verifies the signed Central release manifest.
4. Artisan downloads the matching Agent binary and checks its SHA-256 digest against the signed manifest.
5. Artisan obtains normal sudo authorization interactively using `sudo -v`.
6. Artisan copies the verified binary to `/usr/libexec/nadi/nadi-provision` using fixed paths and arguments.
7. Artisan verifies the root-owned helper copy against the digest in the signed manifest.
8. Artisan invokes the helper through the existing fixed stdin protocol for installation, enrollment, and service activation.
9. The helper installs the Agent runtime and systemd units. The Agent runs as the non-root `nadi-agent` account.

The existing Agent provisioning transaction, enrollment flow, local identity, credential handling, rollback behavior, and monitoring activation gate remain in place. This ADR simplifies how the helper reaches the host; it does not rewrite Agent runtime behavior.

## Privilege boundary

- `composer require` never invokes sudo, APT, dpkg, or systemctl.
- `php artisan nadi:install` runs as a non-root application deployment user.
- Artisan may request ordinary host-approved sudo authorization.
- Root executes only the fixed helper at `/usr/libexec/nadi/nadi-provision`.
- The helper is copied from the verified Agent artifact and its root-owned bytes are checked against the signed manifest before execution.
- No helper is executed directly from the application-writable Composer vendor directory or temporary staging directory.
- The enrollment token is supplied through standard input, not argv or environment variables.
- The Agent runtime remains non-root.

## Acceptance criteria

1. A clean supported Ubuntu host needs only the two commands shown above.
2. No NADI-specific APT source, keyring, bootstrap package, preinstalled helper, Ansible step, or sudoers entry is required.
3. Composer performs no privileged host operation.
4. Artisan requests normal sudo authorization and reports a clear failure if authorization is denied.
5. A modified Agent artifact or root-owned helper copy is rejected before provisioning.
6. Re-running Artisan follows the existing idempotent provisioning and identity-recovery behavior.
7. Enrollment is not repeated automatically when its outcome is unknown.
8. Agent services run as the non-root `nadi-agent` account.
9. Monitoring remains subject to Central approval and a valid acknowledged Activation Grant.
10. CI and clean-VM acceptance cover AMD64 and ARM64 before production release.

## Implementation note

The accepted workflow is implemented in the Laravel Bridge installer. The legacy APT/bootstrap publication code is not part of the customer installation path and may be removed separately after its release and operational dependencies are confirmed.
