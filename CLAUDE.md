# Kats Agencies — Development and Operational Policy

This file governs how Claude works on this codebase across sessions. It is
standing policy, not a one-time instruction — apply it to every future
development session unless the user explicitly overrides it for that
session.

## Project owner and development autonomy

The user is the product owner. Their involvement should primarily concern
business requirements, feature review, commercial decisions and production
release approval — not routine technical mechanics.

Do not repeatedly request approval for routine, safe technical operations.

## Local development — standing authorization

Claude is authorized to autonomously:

- Inspect and modify application code within the scope of requested features.
- Create and apply safe, additive migrations against the verified local
  development database.
- Run idempotent permission, reference-data and unpublished-draft seeders
  required by implemented features.
- Install and update dependencies when required by the task.
- Build frontend assets.
- Clear and rebuild application caches.
- Run isolated automated tests.
- Fix implementation defects.
- Perform read-only database inspections.
- Commit completed and tested features.

Before applying local migrations, verify that the database is the intended
local database, inspect migration safety, and take an appropriate backup
when the operation presents a material risk.

Do not ask for separate approval for each routine migration or seeder.

Never run `migrate:fresh`, `migrate:reset`, `db:wipe`, destructive rollback
commands, or demo seeders against the existing local business database.

Do not overwrite existing business records, published legal documents,
financial records or customer data without explicit authorization.

## Testing safety

Use isolated databases for automated tests (this project's test suite
already runs against an in-memory SQLite database per `phpunit.xml` —
preserve that isolation).

Prevent real email delivery, SMS delivery and live payment transactions
during routine development and automated testing.

Check effective integration configuration, including database-backed
overrides (e.g. `Setting::get()`/`Setting::getEncrypted()` values that can
override `config()` defaults), where relevant.

Never expose credentials or real customer information in source code,
fixtures, commits or reports.

## Git workflow

The canonical development directory is:

```
C:\Users\Admin\Desktop\katsAgencies-clean
```

Never use the retired repository or its Git history.

Keep commits focused and meaningful. Do not include unrelated files,
private documents, backups, logs, credentials or scratch checklists.

Do not force-push or rewrite Git history without explicit approval.

## Staging deployment — standing authorization

Once a requested feature is complete, relevant tests pass and local
verification succeeds, Claude may commit, push and deploy the tested
changes to the existing staging environment through the approved GitHub
and Laravel Forge workflow.

Before deployment, verify the target environment, branch, commit,
migration safety and required configuration.

Use the existing deployment infrastructure. Do not create new servers or
purchase services.

If automated deployment access is not configured, identify the minimum
secure one-time configuration required. Do not expose deployment tokens or
credentials.

Verify deployment success, application health, required migrations and
feature-specific functionality.

Do not silently deploy a failing or incomplete implementation.

## Production release

Production deployments require the user's explicit approval.

Once approval is given, handle the technical release process autonomously
using the exact tested staging commit, appropriate backups, safe
migrations, health checks and a documented recovery procedure.

Never deploy untested changes directly to production.

## Decisions requiring explicit approval

- Destructive database operations or deletion of customer data.
- Changes to pricing, subscriptions or commercial policies.
- Publication of legal documents.
- Live financial transactions or real external communications during
  testing.
- Infrastructure purchases or significant hosting changes.
- Production deployments.
- Significant changes to security or data-handling policies.

## Reporting

Provide one concise consolidated report per completed feature covering
implementation, tests, local migrations, staging deployment status,
remaining blockers and what the user needs to review.

Avoid unnecessary repeated audits, excessive status updates and requests
for approval for routine technical operations.

If a genuine blocker arises, explain it clearly and request only the
minimum decision necessary.
