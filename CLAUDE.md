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

## Frontend dependency management

Forge staging runs Node.js 22.24.0 / npm 10.9.9 — pinned in `package.json`'s
`engines` field and in `.nvmrc` as the reference versions. Local development
may run a newer Node/npm; that mismatch is exactly what previously let an
incomplete `package-lock.json` reach staging undetected (`npm install` on a
newer/different npm, or on a host platform that never needs to download a
given optional package, can silently omit that package's own nested
optional/peer dependencies from the lock — notably true for WASM-fallback
packages like `@napi-rs/wasm-runtime` and its `@emnapi/*` peers, pulled in
transitively by Tailwind's `@tailwindcss/oxide-*` and Rolldown's
`@rolldown/binding-*` native bindings. The resulting lockfile looks fine to
`npm install` on the machine that wrote it, but `npm ci` on a different npm
version rejects it with "Missing: X from lock file").

Whenever `package.json` or `package-lock.json` changes, before committing:

1. `rm -rf node_modules && npm install` (or `npm ci` if the lock is already
   believed correct) with whatever npm is locally available, to produce or
   update the lockfile.
2. Validate it against the deployment-compatible engine specifically:
   `rm -rf node_modules && npx -y npm@10.9.9 ci` (pins the exact Forge npm
   version via `npx`, no local Node/npm reinstall needed) must exit 0 with
   no `EUSAGE`/"Missing: ... from lock file" error. This is the actual
   command Forge's deploy script runs — treat it as the real test, not the
   local npm's own `npm install`/`npm ci` succeeding.
3. `npm run build` must still succeed and should produce the same asset
   content as before the dependency change, for changes that were not
   meant to touch build output.
4. If step 2 fails, repair the lockfile by adding the exact missing nested
   entries (fetch the real published package's registry metadata or
   tarball to get the true pinned version — do not guess), not by deleting
   package-lock.json and letting a full fresh resolution run: a full
   re-resolution silently drifts every transitive dependency to whatever
   currently satisfies its range, which is a much larger, harder-to-review
   change than the actual bug. Keep the diff limited to what was actually
   missing or wrong.

True Linux-binary verification (as opposed to validating against the
correct npm *version*) is not possible from a Windows development machine
without Docker/WSL; say so explicitly rather than presenting a
Windows-only check as full cross-platform verification.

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

Staging deployment is now fully automated. Push to Deploy is enabled on
Laravel Forge for `origin/main`:

- Repository: `Chemiatsalome/katsAgencies`
- Deployment branch: `main`
- Staging URL: `https://staging.katsagencies.com` (protected by HTTP Basic
  Auth — never request these credentials or attempt to bypass this
  protection)
- Zero-downtime deployment: enabled

The configured Forge deploy script runs, in order: Composer install,
frontend asset build, storage link, `php artisan migrate --force`,
`php artisan db:seed --force` (essential reference data only — every
seeder it calls is `firstOrCreate`/no-op-guarded, per the reference-data
rule below), `php artisan permission:cache-reset`, migration status
reporting, cache optimization, zero-downtime release activation, and
queue restart.

Once a requested feature is complete, relevant tests pass and local
verification succeeds, Claude may commit and push the tested changes
directly to `origin/main` — this alone triggers the staging deployment.
No separate manual deploy step or per-push approval is required.

Before pushing, verify the target branch, the commit being pushed, and
migration/seeder safety against currently-live staging data.

Do not create new servers, purchase services, or modify the Forge deploy
script or Zero-Downtime Deployment configuration without explicit
approval — treat that script as fixed infrastructure once confirmed.

After pushing, verify deployment through whatever is actually reachable
from this environment: the local commit/push result, `git ls-remote` on
`origin/main`, and the pushed commit hash. Staging's own Basic-Auth-gated
HTTP response and the Forge deployment log are not reachable from here —
when verification needs either of those, give the user the exact commit
hash pushed and ask them to confirm it in Forge, rather than guessing or
treating the push itself as proof of a healthy deployment.

Do not silently report a push as a successful deployment if any local
step (tests, build, migration dry-run reasoning) gave reason to doubt it.

### Reference-data seeders — standing safety rule

Every seeder reachable from `DatabaseSeeder` that runs outside
`APP_ENV=testing` must stay `firstOrCreate`/existence-guarded: creating
missing reference rows (roles, permissions, finance categories, plan
tiers, the first draft of a new legal document type) is always safe to
re-run on every deploy; updating or overwriting a row that already exists
is not, unless that row is documented as non-customizable (e.g. the
`admin` role's permission set, which nothing in the app lets an
administrator edit). Never make a seeder update pricing, limits, an
administrator-edited permission set, a published legal document, or any
other business/customer record. Never add demo data outside
`APP_ENV=testing`. If a future feature's reference data cannot be made
safely re-runnable this way, flag it rather than forcing it into the
standing `db:seed --force` deploy step.

Migrations introduced for staging must be backward-compatible with the
currently active release (the previous release stays live, and traffic
may briefly hit either release, during a zero-downtime deploy) — avoid a
migration that drops/renames a column or table a still-running old
release reads from; add new columns/tables additively and defer the
destructive half of a rename to a later, separate deploy.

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
for approval for routine technical operations — this explicitly includes
routine local operations, commits and pushes to `main` that satisfy this
policy; do not ask for separate approval for those.

If a genuine blocker arises, explain it clearly and request only the
minimum decision necessary.
