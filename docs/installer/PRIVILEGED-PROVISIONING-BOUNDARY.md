# Privileged Provisioning Boundary

Status: Accepted for the Composer + Artisan installation flow.

## Customer installation

The customer runs only:

```bash
composer require nadi/laravel-agent
php artisan nadi:install
```

Composer performs an ordinary unprivileged PHP package installation. It must not run sudo, APT, dpkg, systemctl, or any host provisioning command.

The explicit Artisan command runs as the application deployment user. It may request the host's normal sudo authorization interactively. No NADI-specific sudoers rule, APT source, keyring, bootstrap package, or preinstalled helper is required.

## Installation flow

1. Artisan checks the supported Ubuntu/systemd host and resolves the Laravel PHP-FPM runtime identity.
2. Artisan downloads the Agent release manifest over HTTPS and verifies its Ed25519 signature using the public key shipped in this Composer package.
3. Artisan downloads the matching AMD64 or ARM64 Agent binary and verifies its SHA-256 digest against the signed manifest.
4. Artisan requests ordinary sudo authorization with `sudo -v`.
5. Artisan copies the verified Agent binary to the fixed root-owned path `/usr/libexec/nadi/nadi-provision`, then verifies the root-owned copy against the digest in the signed release manifest.
6. Artisan invokes that fixed helper using a fixed argument vector and a bounded JSON request on standard input.
7. The helper creates the NADI service account and directories, installs the Agent binary and systemd units, and writes the required application inventory.
8. The helper performs enrollment using the one-time token supplied through standard input, then enables and starts the Agent services.
9. Artisan reports the installed Agent version and enrollment result.

The same verified Agent binary is installed at `/opt/nadi/bin/nadi-agent` and `/usr/libexec/nadi/nadi-provision`. The helper entry point is selected by its fixed executable name.

## Fixed privileged boundary

The only privileged executable invoked by Artisan for NADI provisioning is:

```text
/usr/bin/sudo -n -- /usr/libexec/nadi/nadi-provision --request-stdin
```

The helper accepts only the existing fixed operations:

- `install_agent`
- `enroll_agent`
- `start_agent`

Requests are passed on standard input. Enrollment tokens are not passed in argv or environment variables. The helper independently verifies the signed release manifest and Agent artifact before installation.

## Runtime behavior

The Agent runs as the dedicated non-root `nadi-agent` account under systemd. The Laravel Bridge remains disabled unless its installer-managed application configuration and credentials are available.

Starting the Agent enables its control plane. Application telemetry remains gated by Central approval and a valid acknowledged Activation Grant. This installation simplification does not bypass the existing monitoring activation behavior.

## Removed customer-host prerequisites

The installation path no longer requires:

- A NADI APT repository or APT keyring.
- A NADI-specific APT bootstrap executable.
- A separately packaged provisioning-helper .deb.
- A manually preinstalled root-owned helper.
- A NADI-specific sudoers file.
- An Ansible or other pre-install host preparation step.

The legacy APT publication assets may remain available for maintainers, but they are not part of the customer installation path.
