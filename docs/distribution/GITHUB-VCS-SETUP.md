# GitHub VCS distribution — NADI Laravel Agent

## Distribution decision

The proprietary Composer package `nadi/laravel-agent` is resolved directly from the private GitHub repository `simfinance/nadi-laravel-agent` using Composer's VCS repository driver.

This distribution does not use Private Packagist, packagist.com, or GitHub Packages. GitHub is the source of truth for package source and immutable Composer tags. Do not publish this proprietary package to public Packagist.

The Agent executable is a separate release artifact. Customer servers download it from the HTTPS URL in the signed Central release manifest; Composer's GitHub credentials are not used to download or trust that executable.

## One-time GitHub access setup

Create a GitHub fine-grained personal access token for the deployment identity:

- Resource owner: the owner of `simfinance/nadi-laravel-agent`.
- Repository access: only `nadi-laravel-agent`.
- Repository permissions: `Contents: Read-only`.
- Metadata access: the required read-only access granted by GitHub.

The token must be allowed by the organization's personal access token policy. Do not use a write-capable token for deployment.

On each deployment host, configure the token as the same non-root OS user that runs Composer and Artisan. The following reads the token without putting its literal value in shell history:

```bash
read -rsp "GitHub read-only token: " GITHUB_TOKEN
printf '\\n'
composer config --global --auth github-oauth.github.com "$GITHUB_TOKEN"
unset GITHUB_TOKEN
```

Composer stores this credential in that user's global Composer authentication file. Never commit that file, paste the token into project configuration, put it in `.env`, or run Composer as root merely to share credentials.

## One-time Laravel application repository setup

From the Laravel application root, register the private GitHub VCS repository in the root `composer.json`:

```bash
composer config repositories.nadi vcs https://github.com/simfinance/nadi-laravel-agent
```

If the application still declares the expired `https://repo.packagist.com/simfinance` repository, remove that old repository entry from the application's root `composer.json`. Identify its actual key before removing it; do not remove unrelated Composer repositories. Also remove any obsolete Private Packagist repository entry from the deployment user's global Composer configuration if one was configured there.

The VCS repository must be declared in the Laravel application's root `composer.json`; Composer does not discover a private VCS repository from the package's own `composer.json`.

## Install or update

For a new Laravel application, the application installation remains:

```bash
composer require nadi/laravel-agent
php artisan nadi:install
```

For an application that already requires the package, after registering the VCS repository and configuring GitHub authentication, refresh its locked package reference:

```bash
composer update nadi/laravel-agent -W
```

Verify the installed source reference with:

```bash
composer show nadi/laravel-agent
```

The source must point to `https://github.com/simfinance/nadi-laravel-agent` and the reference must be the expected Git commit. Do not run `nadi:install` until the expected package commit is installed.

## Versioning and access

- Use immutable Git tags for production Composer releases, for example `v1.2.3`.
- Do not add a hard-coded `version` field to `composer.json`; Composer derives the version from the Git tag.
- Never move or overwrite a released tag.
- Keep the Composer package version separate from the embedded Agent version.
- Ensure the deployment token can read the repository and tags before announcing a package release.
- The package repository may remain private; customer deployment identities need read-only access.
- A GitHub token grants access to package source only. It does not grant Central approval, Agent enrollment, or monitoring activation.

A passing Composer install does not replace the Agent installation, enrollment, Central approval, or Activation Grant release gates.
