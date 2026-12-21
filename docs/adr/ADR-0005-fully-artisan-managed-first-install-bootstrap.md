# ADR-0005: Composer + Artisan First-Install Bootstrap — Superseded Historical Record

> **Superseded.** The installation entry point remains Composer plus Artisan, but the signed-manifest, release-digest verification, enrollment-token, Activation Grant, and credential bootstrap details below are historical and are not current requirements.
>
> Current authority: [NADI Technical Decision v1.0](../NADI-TECHNICAL-DECISION-v1.0.md). Use HTTPS/TLS, registration, and Central administrator approval. Do not require signing keys, enrollment tokens, bearer credentials, or a complex trust bootstrap.

- Status: Superseded
- Original date: 2026-12-08
- Historical scope: Simplify first installation to Composer and Artisan

This ADR is retained for historical context only. Its original installation goal is captured by the current command:

```bash
composer require nadi/laravel-agent
php artisan nadi:install
```

For current provisioning behavior, use the authoritative technical decision and the repository's installer implementation. Any legacy steps requiring signed manifests, signing keys, enrollment tokens, or signed grants must not be treated as current requirements.
