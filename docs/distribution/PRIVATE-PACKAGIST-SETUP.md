# Private Composer distribution — NADI Laravel Agent

## Distribution decision

The proprietary package `nadi/laravel-agent` is distributed as a VCS package from the private GitHub repository `simfinance/nadi-laravel-agent`, indexed by Private Packagist. GitHub remains the source of truth. Customer servers must not receive a source ZIP or a manually copied repository.

## One-time publisher setup

1. Create or select the NADI organization in Private Packagist.
2. Connect the GitHub organization/account that owns `simfinance/nadi-laravel-agent`.
3. Add the private GitHub repository as a package.
4. Confirm the detected Composer package name is exactly `nadi/laravel-agent`.
5. Enable automatic updates/webhooks for Git tags and commits.
6. Grant package read access only to intended deployment/customer identities.
7. Do not add a public mirror or publish this proprietary package to packagist.org.

The repository integration and package visibility must be verified in the actual Private Packagist account. This document does not assert that the account-side setup has already been completed.

## Consumer Composer configuration

Private package access requires repository discovery and authentication. Provision these once in the deployment user's Composer home, or inject equivalent `COMPOSER_REPOSITORIES` and `COMPOSER_AUTH` configuration through the deployment system. Do not put tokens in the project repository, `.env`, shell history, or application files.

Repository URL pattern:

```text
https://repo.packagist.com/<PRIVATE_PACKAGIST_ORGANIZATION>/
```

The exact organization slug, authentication username, and token must be copied from the NADI Private Packagist account; never guess them.

Example one-time setup by the deployment administrator:

```bash
composer config --global repositories.nadi composer https://repo.packagist.com/<PRIVATE_PACKAGIST_ORGANIZATION>/
composer config --global --auth http-basic.repo.packagist.com <PRIVATE_PACKAGIST_USERNAME> <PRIVATE_PACKAGIST_TOKEN>
composer config --global repositories.packagist.org false
```

Use an organization update token scoped to the required package/team, or an authorized user token, for the initial `composer require` because that command updates the dependency graph. Read-only organization tokens are intended for installs using an existing `composer.lock`. Store credentials only in the deployment user's Composer authentication store or an equivalent deployment secret.

Once repository discovery and authentication are provisioned, the Laravel application installation remains exactly:

```bash
composer require nadi/laravel-agent
php artisan nadi:install
```

The Composer configuration above is one-time deployment administration, not an additional NADI application installation command.

## Versioning

- Composer package versions are immutable Git tags, for example `v0.1.3`.
- Do not add a hard-coded `version` field to `composer.json`; Composer derives the version from the VCS tag.
- Keep the Composer package version separate from the embedded Agent version.
- Never move or overwrite a released tag.
- Private Packagist should index tags through its Git integration; verify the version is visible to an authorized consumer before announcing it.

## Package archive contents

`.gitattributes` and `archive.exclude` keep development-only Go source, duplicate binary paths, tests, scripts, CI files, and internal documentation out of the Composer dist archive. Runtime PHP files and required package resources remain in the archive.

## Release gates

Before creating a production Composer tag, verify all of the following:

- CI validation passes on the supported PHP versions.
- The embedded release public key and Activation Grant public key match their approved fingerprints.
- The Central manifest signature verifies against the embedded release public key.
- Agent and host-bootstrap artifacts match the signed manifest SHA-256 digests.
- The bootstrap helper installs only from the verified signed APT repository.
- The privileged installer runs as a non-root deployment user and provisions the Agent runtime as the dedicated non-root `nadi-agent` user.
- Enrollment uses a one-time token and is recoverable without accidentally reusing the token.
- The Agent starts control polling after enrollment but does not collect or transmit operational telemetry before approval and a valid Activation Grant.
- Activation Grant verification, acknowledgement, expiry, revocation, and per-application isolation pass end-to-end tests.
- Multi-application install, update, repair, rollback, and uninstall behavior is verified on supported hosts.
- Private Packagist indexes the immutable tag and an authorized consumer can install it with the documented two application commands.

A passing package CI run or a published Agent binary release alone does not satisfy these release gates.
