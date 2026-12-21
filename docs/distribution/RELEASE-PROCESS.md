# NADI Laravel Agent package release process

## Release flow

1. Merge reviewed Laravel Agent changes into `main`.
2. Run PHP lint, PHPUnit, and Composer package validation.
3. Verify that the package installs through Composer VCS.
4. Create an immutable Composer Git tag after CI passes.
5. Verify `composer require nadi/laravel-agent` and `php artisan nadi:install` against a test Central instance.

## Package installer

The Laravel package does not bundle, download, or provision Agent Core binaries. The installer registers the Laravel application directly with Central using HTTPS and `agent.core_installed: false`.

There is no Agent release manifest, detached signature, enrollment token, bearer credential, signed Activation Grant, privileged helper, or systemd service provisioning in this package path.

## Acceptance checks

A package release is ready only after:

- Composer installation succeeds without host provisioning privileges.
- `php artisan nadi:install` registers the Laravel application as pending.
- Pending or suspended application scopes send no telemetry.
- Approved application scopes send application telemetry directly to Central.
- Agent Core approval and installation state do not gate Laravel telemetry.
- Control polling refreshes approval state and stale state denies telemetry.
- Failed telemetry delivery retains the pending batch for retry.
- Central accepts the expected application stream envelopes and rejects malformed/out-of-scope records.
- Laravel scheduler runs the package's approval polling and telemetry push commands.

CI does not replace a real Central integration test. Do not claim production-host validation unless it has been performed.
