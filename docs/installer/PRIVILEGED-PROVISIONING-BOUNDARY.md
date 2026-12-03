# Privileged Provisioning Boundary

Status: Three-operation protocol implemented in the current Agent/Bridge integration. First-install trust bootstrap is governed by [ADR-0005](../adr/ADR-0005-fully-artisan-managed-first-install-bootstrap.md): Artisan downloads and verifies the signed host-bootstrap bundle, installs the verified bootstrap executable at its fixed root-owned path, and invokes it to install the APT trust configuration and exact helper package. Clean-VM acceptance and complete release publication remain pending.

## Security boundary

The NADI APT repository is published as a signed static site by the `simfinance/nadi-agent` GitHub Pages deployment. The infrastructure-owned source file points to `https://simfinance.github.io/nadi-agent/apt` and uses the dedicated OpenPGP `Signed-By` keyring. GitHub Pages is the selected distribution endpoint; no separate domain, DNS provider, or object-storage account is part of the current design.

The Laravel application and Composer package run as the application deployment user. They must never execute the Laravel application, Composer scripts, or package-owned writable files as root.

System provisioning is performed only by a separately installed, root-owned helper at:

```text
/usr/libexec/nadi/nadi-provision
```

The helper is distributed as a signed, architecture-specific Debian package containing only the helper executable at the fixed path. During the explicit Artisan installation transaction, the Bridge obtains the architecture-specific bootstrap executable, archive public keyring, and APT source definition from the signed host-bootstrap bundle. It verifies the OpenPGP checksum signature and pinned signer fingerprint before trusting those assets. The bootstrap executable is copied to `/usr/libexec/nadi/nadi-apt-bootstrap` and independently verifies the signed Central manifest, bundle digests, source definition, and keyring. It installs the root-owned APT source and keyring, isolates APT to the NADI source/list/cache, derives the exact helper package version from the signed manifest, and verifies the installed helper bytes. Artisan must never invoke apt-get or dpkg directly through sudo, or execute package-local files as root. Composer scripts must never perform privileged provisioning.

The only supported Artisan caller is the application deployment user. Do not run Composer or `php artisan nadi:install` as root: Laravel bootstrap, service providers, and package code execute before the command handler can perform its preflight.

Before the first privileged operation, Artisan runs `sudo -v`. When attached to an interactive terminal, sudo prompts directly on that terminal; the Bridge does not read, capture, store, forward, or log the sudo password. The command then invokes only the fixed APT bootstrap executable and fixed provisioning helper through `/usr/bin/sudo -n`, using the authenticated sudo timestamp. No direct APT, dpkg, shell, or other root command is invoked by the Bridge.

A deployment account that already has ordinary host-approved sudo authorization does not need NADI-specific sudoers entries or a manually entered NADI sudo password configuration. For non-interactive execution, the caller must already have a valid sudo timestamp or exact non-interactive command authorization; the installer never blocks waiting for a password when no terminal is attached.

A host administrator may instead choose a restricted sudoers policy for a deployment account that does not have general sudo access. In that case, authorize only these exact commands (replace `<installer-user>` with the verified account; do not copy the placeholder literally):

```sudoers
<installer-user> ALL=(root) NOPASSWD: /usr/libexec/nadi/nadi-apt-bootstrap --request-stdin
<installer-user> ALL=(root) NOPASSWD: /usr/libexec/nadi/nadi-provision --request-stdin
```

The sudoers file must be root-owned, mode `0440`, and validated with `visudo -cf`. Do not grant direct APT/dpkg execution, a wildcard, shell, general root command, or arbitrary helper argument. These restricted entries are an alternative host policy, not a prerequisite for an account that already has normal sudo rights. The package must reject UID 0 before downloading a release or invoking the helper.

The explicit Artisan transaction establishes these trust components from the authenticated host-bootstrap bundle after requesting ordinary host-approved sudo authorization. No preinstalled NADI APT source, archive keyring, bootstrap executable, Ansible run, or NADI-specific sudoers entry is a customer installation prerequisite.

The helper must be owned by root, must not be writable by group or other users, and must not resolve through a symbolic link. The sudoers policy must authorize only this exact helper invocation, without a shell, wildcard command, or arbitrary executable argument.

## Invocation protocol

For a fresh install, the Artisan command runs `install_agent` first and prompts for the one-time enrollment token only after that operation confirms a fresh installation. If the helper confirms a matching existing enrollment/completion record, the installer must not request or send a new token; it proceeds directly to the fixed service activation operation. This preserves idempotent recovery without consuming a second enrollment token.

The Bridge may invoke the helper only through a fixed executable argument vector equivalent to:

```text
/usr/bin/sudo -n -- /usr/libexec/nadi/nadi-provision --request-stdin
```

No shell is used. The request is one bounded JSON document on standard input. The helper must reject unknown fields, unknown operations, duplicate JSON keys, trailing JSON values, oversized input, and unsupported protocol versions.

Protocol version 1 uses three operation-specific request envelopes over the same fixed helper invocation. Each request is a separate bounded JSON document on standard input. The helper rejects unknown fields, unknown operations, duplicate JSON keys, trailing JSON values, oversized requests, and unsupported protocol versions.

### `install_agent` — install only

```json
{
    "protocol_version": 1,
    "operation": "install_agent",
    "release": {
        "manifest_base64": "<exact signed manifest bytes>",
        "signature_base64": "<detached Ed25519 signature>",
        "artifact_path": "<private staging file path>"
    },
    "applications": [
        {
            "application_key": "<stable application key>",
            "base_path": "<canonical Laravel application path>",
            "runtime_uid": 1001,
            "runtime_gid": 1001
        }
    ]
}
```

This operation never receives the enrollment token or enrollment manifest. It installs trusted assets and a root-owned, non-secret application inventory, then runs `systemctl daemon-reload`. It does not enroll, enable, or start services.

### `enroll_agent` — one enrollment for the complete inventory

```json
{
    "protocol_version": 1,
    "operation": "enroll_agent",
    "enrollment": {
        "manifest_base64": "<base64 JSON manifest containing all 1-20 applications>",
        "token": "<one-time enrollment token>"
    }
}
```

The token is present only in the request standard input and is forwarded only to the fixed Agent binary's standard input. The helper persists a root-owned non-secret enrollment-attempt marker before invoking Agent. An uncertain attempt without a verified completion record is non-retryable and requires reconciliation.

### `start_agent` — fixed service activation

```json
{
    "protocol_version": 1,
    "operation": "start_agent"
}
```

No caller-selected service, unit, path, command, user, group, or file mode is accepted. The helper verifies the root-owned enrollment/broker completion record and Agent state file metadata, then enables and starts only the fixed NADI broker and Agent units.

The Bridge preflight discovers PHP-FPM pool identities from `/etc/php/*/fpm/pool.d/*.conf` and resolves one non-root UID/GID pair for each application target. The current application may infer its identity only when all discovered pools use one unique identity; otherwise its `nadi-agent.runtime_user` and optional `runtime_group` must be configured. Every additional application must declare `base_path`, `base_url`, `application_name`, `environment`, `runtime_user`, and `runtime_group` under `nadi-agent.additional_applications`. Each application must resolve to a distinct non-root runtime UID when per-application credential isolation is required. Shared UIDs represent a shared trust boundary, not isolated credentials. The example UID/GID 1001 is illustrative only. The helper must independently verify that each supplied runtime UID/GID still matches a PHP-FPM pool before registering the Bridge destination.

The helper must independently verify the exact manifest bytes, detached Ed25519 signature, trusted release key ID and fingerprint, selected Linux architecture, artifact SHA-256, and release version before installing any binary. It must open the staged artifact without following symlinks, copy it into a root-owned temporary file, and verify the copied bytes before atomic installation. It must not trust a digest supplied independently of the signed manifest.

The Activation Grant public key and systemd unit are trust-sensitive resources. The helper must install known-good copies from its own root-owned build, not copy these files from the writable Laravel package tree.

## Allowed provisioning effects

The helper's `install_agent` operation may only:

- Create the dedicated `nadi-agent` system user and group if absent, after validating that any existing account matches the expected non-login service-account policy.
- Create and secure the canonical Agent directories `/opt/nadi`, `/etc/nadi`, `/var/lib/nadi`, `/var/log/nadi`, and `/run/nadi`, as required by Master Architecture section 10.4. The Bridge credential root `/var/lib/nadi-bridge/{application_id}` remains a separate per-application security boundary.
- Install the independently verified Agent binary atomically as `/opt/nadi/bin/nadi-agent`.
- Install the helper-bundled Activation Grant public key and systemd unit.
- Write a strictly validated Agent environment file containing only non-secret configuration.
- Run `systemctl daemon-reload`.
- Return a bounded machine-readable result without credentials or secret material.

The helper must not accept arbitrary destination paths, arbitrary usernames, arbitrary unit names, arbitrary commands, shell fragments, or caller-selected file modes/ownership.

This operation must not enroll the Agent, start monitoring, collect telemetry, or enable automatic remediation.

## Enrollment and service lifecycle

Enrollment must execute as the dedicated `nadi-agent` user, never as root. The one-time enrollment token must be delivered over standard input, must not appear in argv or environment variables, and must not be logged or persisted by the helper.

After enrollment, the Bridge must verify a successful process exit and a non-secret enrollment result. It must not read, display, return, or copy the Agent `state.json`; that file contains Agent and per-application credentials.

The service may be enabled and started after enrollment succeeds so the Agent can perform Control Poll. Monitoring remains blocked by the Go Agent Runtime Activation Gate until Central approval, a valid signed Activation Grant, and accepted Grant acknowledgement are all present.

The accepted lifecycle exposes separate fixed `install_agent`, `enroll_agent`, and `start_agent` operations. The helper must not accept an arbitrary unit name.

## Installer-managed application credential identity

The Go Agent credential producer, root-owned Unix-socket broker, per-application destination mapping, and Bridge-side credential authorization source are implemented on the feature branches. The helper's enrollment operation installs the broker mapping only after Central registration is confirmed. The helper and Bridge must never solve credential transfer by reading or parsing `state.json`, exposing credentials in process output, writing credentials into command-line arguments, or placing credentials in environment variables.

The remaining release-blocking work is clean supported-VM acceptance of the complete Composer/Artisan bootstrap, provisioning, enrollment, activation acknowledgement, and Bridge credential-identity flow. Existing unit/CI coverage is not a substitute for that end-to-end acceptance.

## Fail-closed requirements

The installer remains fail-closed if any signed manifest, host-bootstrap signature/fingerprint, bundle digest, source definition, root-owned executable, APT metadata, exact helper package identity/version, independent runtime identity, enrollment handoff, rollback, or post-install verification check fails:

- `php artisan nadi:install` stops before Agent provisioning or enrollment if bootstrap verification, privileged installation, APT isolation, exact helper package verification, or root-owned helper validation fails.
- No fallback to direct `dpkg`, shell commands, arbitrary package names, or alternate helper paths is permitted.
- No Agent enrollment is submitted.
- No systemd service is enabled or started.
- No operational monitoring or telemetry is started.


## Protocol clarification required before helper integration

The original protocol v1 draft placed the enrollment token inside the `install_agent` request envelope, which conflicted with the rule that installation must not enroll the Agent. The accepted operation-specific request schemas above resolve that inconsistency: install accepts release plus inventory only; enrollment accepts the complete manifest plus one-time token only; service activation accepts no caller-selected fields.

Accepted resolution: use three fixed operations under the same exact `--request-stdin` invocation: `install_agent` (verify and install only), `enroll_agent` (run the Agent enrollment as `nadi-agent`, token delivered only on stdin, then consume only the non-secret summary and configure broker mappings), and `start_agent` (enable/start only the fixed NADI services after verifying the registered state and broker mapping). Each operation must have a strict operation-specific schema and bounded outcome response. A failed or uncertain `enroll_agent` result must be non-retryable unless the Agent confirms that the exact persisted request can safely be replayed.

The project owner approved this contract clarification on 2026-11-24. The Agent helper and Bridge adapter are being updated to implement it consistently. The helper remains unavailable to production until trusted packaging, rollback, and integration validation are complete.

The accepted operation contract is recorded in [Agent ADR-0002](https://github.com/simfinance/nadi-agent/blob/feature/bridge-activation-publisher/docs/adr/ADR-0002-provisioning-helper-operation-lifecycle.md). Its implementation remains subject to release validation.


## Per-application Bridge configuration and source-IP allowlist — 27 November 2026

The accepted [ADR-0003](https://github.com/simfinance/nadi-agent/blob/feature/bridge-activation-publisher/docs/adr/ADR-0003-installer-managed-bridge-configuration.md) adds one required field to the fixed `install_agent` request: `central_source_ips`. The Artisan installer prompts for one to sixteen exact source IP addresses and requires the operator to confirm that infrastructure has verified Central's actual source/NAT address. The helper validates literal IPv4/IPv6 values and rejects CIDR ranges, duplicates, and missing values before provisioning.

After Central enrollment is confirmed, the helper writes one deterministic root-owned Bridge configuration file per application under `/var/lib/nadi-bridge/config`. It is outside the Laravel application tree and is journaled with the other enrollment/RESTORE resources. The Service Provider reads only the file matching its canonical application base path and effective PHP-FPM GID. The installer fails closed when PHP-FPM primary GIDs are shared across applications.
