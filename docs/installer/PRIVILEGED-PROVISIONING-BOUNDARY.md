# Privileged Provisioning Boundary

Status: current Composer + Artisan installation contract.

## Customer installation

The supported customer workflow is:

```bash
composer require nadi/laravel-agent
php artisan nadi:install
```

Composer installs the Laravel Bridge package without privileged scripts. It does not run sudo, APT, dpkg, systemctl, or host provisioning commands.

The explicit Artisan command may run as root or as a deployment user with ordinary sudo authorization. A non-root deployment user obtains normal host authorization through sudo; no NADI-specific sudoers file or preinstalled bootstrap package is required.

## Installation flow

1. Artisan validates the supported Ubuntu/systemd host, application path, and actual PHP-FPM runtime identity.
2. Artisan downloads the plain JSON Agent release manifest over HTTPS.
3. Artisan validates product/version identity, manifest schema, supported architecture, HTTPS artifact URL, and bounded artifact size.
4. Artisan downloads the matching Agent binary over HTTPS.
5. Artisan installs the same binary as the root-owned provisioning helper at `/usr/libexec/nadi/nadi-provision`.
6. Artisan invokes the fixed helper operation with a bounded JSON request on standard input.
7. The helper creates the Agent service account/directories, installs the Agent runtime and systemd units, and writes one Bridge mapping per Laravel application.
8. The helper registers the server and application metadata with Central using the public `agent_instance_id`.
9. The helper starts the Agent services. The Agent remains pending and performs only Control Poll until administrator approval.

The installer does not verify a release signature or publisher checksum. HTTPS/TLS certificate validation remains enabled. There is no NADI APT repository, APT keyring, signed bootstrap package, detached signature, enrollment token, Agent/application bearer credential, source-IP allowlist, or Activation Grant in this flow.

## Privileged boundary

The fixed helper path is:

```text
/usr/libexec/nadi/nadi-provision
```

When Artisan runs as root, it invokes the helper directly. When Artisan runs as a non-root deployment user, it invokes the fixed helper through:

```text
/usr/bin/sudo -n -- /usr/libexec/nadi/nadi-provision --request-stdin
```

The helper accepts only its fixed operations:

- `install_agent`
- `enroll_agent`
- `start_agent`

Requests are passed on standard input. The helper does not accept arbitrary commands, caller-supplied destination paths, enrollment tokens, bearer credentials, signed manifests, or release checksums.

The helper is installed from the exact Agent binary downloaded by Artisan. The Agent runtime itself runs under the dedicated non-root `nadi-agent` service account.

## Root and sudo behavior

- Root execution skips sudo lookup and invokes the helper directly.
- Non-root execution uses the host's ordinary sudo authorization.
- No NADI-specific sudoers rule is required for an account that already has ordinary sudo rights.
- Composer remains unprivileged.
- The explicit Artisan installer is the only customer-facing host provisioning entry point.

## Agent and application approval

A new Agent is registered with Central as `pending`; each application registration is also pending. The Agent polls Control Poll every 30 seconds.

The Central administrator approves application registrations. Approval of the first application changes the parent Agent status to `approved`; every application remains independently gated. The Agent starts operational collection only after Central reports Agent status approved and the exact application registration, activation, and monitoring states are active.

All Central communication is outbound HTTPS initiated by the Agent. Central does not pull telemetry from application servers.

## Multi-application isolation

One Agent is installed per server and can manage up to 20 Laravel applications. Each application receives its own Bridge mapping and activation-state file. Distinct non-root PHP-FPM runtime UID/GID pairs are required for OS-level isolation between applications.

## Removed customer-host prerequisites

The supported path does not require:

- A NADI APT repository or APT keyring.
- A separate APT bootstrap executable or helper .deb.
- A manually preinstalled root-owned helper.
- A NADI-specific sudoers file.
- An Ansible or other pre-install host preparation step.
- Enrollment tokens, bearer credentials, signed Activation Grants, or signed release manifests.

## Acceptance boundary

CI covers the installer, helper protocol, root/non-root invocation, enrollment, approval gate, and Bridge mapping logic. CI does not prove a production-host install. A real supported Ubuntu host must still validate root and sudo installation, service ownership, pending state, administrator approval, first Control Poll after approval, and Central telemetry persistence.
