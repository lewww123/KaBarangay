# Income Profiling

Permanent backend/config/docs/tests and admin UI integration for resident income profiling. This release performs no production deployment and no production migration execution.


## Permanent production configuration

Configure in deployed `.env` (or host environment variables), then clear/reload config:

| Variable | Default | Purpose |
| --- | --- | --- |
| `KABARANGAY_INCOME_COLLECTION_ENABLED` | `false` | Enables income collection/read paths. Keep `false` until roles and approvals are ready. |
| `KABARANGAY_INCOME_BRACKET_TO_AMOUNT_ENABLED` | `false` | Bracket-to-amount conversion. Default off; brackets remain categorical. |
| `KABARANGAY_INCOME_VIEW_DEPARTMENTS` | empty | Comma-separated staff departments allowed to view income. |
| `KABARANGAY_INCOME_VIEW_POSITIONS` | empty | Comma-separated staff positions allowed to view income. |
| `KABARANGAY_INCOME_EDIT_DEPARTMENTS` | empty | Comma-separated staff departments allowed to save income. |
| `KABARANGAY_INCOME_EDIT_POSITIONS` | empty | Comma-separated staff positions allowed to save income. |
| `KABARANGAY_INCOME_AGGREGATE_DEPARTMENTS` | empty | Comma-separated staff departments allowed to view metadata-only aggregates. |
| `KABARANGAY_INCOME_AGGREGATE_POSITIONS` | empty | Comma-separated staff positions allowed to view metadata-only aggregates. |

Example:

```env
KABARANGAY_INCOME_COLLECTION_ENABLED=true
KABARANGAY_INCOME_VIEW_POSITIONS=Barangay Admin,Income Reviewer
KABARANGAY_INCOME_EDIT_POSITIONS=Barangay Admin,Income Reviewer
KABARANGAY_INCOME_AGGREGATE_POSITIONS=Barangay Admin
```

After changing deployed env: `php artisan config:clear` (and restart workers/FPM/process manager as your deployment requires). Config is read from env at boot; no local-only dependency.

## Role and permission setup

- Permissions are server-authoritative through `IncomeProfileService`.
- User must be an active admin/staff assignment in scope. Department access is granted when active assignment department matches configured list. Position access is granted when an active assignment position matches configured list for the same barangay/resident.
- View/edit/aggregate are independent configured capabilities. Aggregate requires explicit aggregate permission.
- Shared Inertia prop `income` exposes display-only `collection_enabled`, `can_view`, `can_edit`, `can_view_aggregate`; it is not an authorization source.

## Defaults

- Collection disabled.
- Bracket-to-amount disabled.
- All permission lists empty.
- Normalization uses integer cents and explicit rational factors only; null/unknown factors are unnormalizable, never zero.
- Statuses: `Recorded`, `No Income`, `Unknown`, `Not Recorded`, `Not Applicable`, `Prefer Not to Answer`.

## Endpoints

All endpoints are inside authenticated admin routes and return `Cache-Control: private, no-store, max-age=0`.

| Method | Path | Name | Purpose |
| --- | --- | --- | --- |
| PUT | `/admin/income/profiles` | `income.profiles.save` | Save income profile; returns safe DTO. |
| GET | `/admin/income/residents/{resident}/profile` | `income.residents.profile` | Authorized resident profile DTO, options, calculation policy, permissions. |
| GET | `/admin/income/aggregates` | `income.aggregates` | Metadata-only barangay aggregate; requires aggregate permission. |
| GET | `/admin/income/families/{family}/summary` | `income.families.summary` | Family summary. |
| GET | `/admin/income/households/{household}/summary` | `income.households.summary` | Household summary. |

## Calculation rules

- Amounts are parsed/normalized as integer cents; responses include money strings and cent fields where applicable.
- Only configured normalization factors contribute to normalized monthly totals. Missing factor => unnormalizable count, excluded from normalized totals, never treated as zero.
- Missing/unknown/bracket-only values are not converted to zero. Bracket-to-amount is disabled by default.
- Shared income is deduped by shared owner within scope; `applicable_shared_income`/`applicable_shared_income_cents` report normalized cents for unique shared-income recipients only and are excluded from double counting. Existing summary keys remain.
- Summaries/aggregates are computed from current DB state; mutable income data is not cached.

## Privacy and audit safeguards

- Server-side barangay/permission checks on every endpoint; unauthorized/cross-barangay access returns 403/404 without disclosing amounts.
- Responses are safe DTOs; raw Eloquent models are not returned.
- Aggregate endpoint returns metadata only: counts, status counts, recorded/missing/unnormalizable/completeness. No individual IDs, amounts, or free text.
- `Cache-Control: private, no-store, max-age=0` on all income JSON responses.
- Audit log `income_profile.saved` records action/status context only; amounts/brackets/free-text values are not logged.
- No sensitive income values in application logs.

## Migration sequence

Migration: `2026_11_27_000003_create_resident_income_profiles_table.php`.

Pre-deploy:

1. Obtain approvals and verified backup/snapshot.
2. Review migration and rollback plan in staging with production-like data.
3. Deploy code/config first as needed; keep `KABARANGAY_INCOME_COLLECTION_ENABLED=false` until ready.

Deploy window (approved only):

1. `php artisan down` if your process requires it.
2. `php artisan migrate --force`
3. `php artisan config:clear && php artisan route:clear && php artisan cache:clear`
4. Set income env vars intentionally.
5. `php artisan up`
6. Run focused smoke checks.

## Rollback / recovery

- Do not execute production migration before approvals and verified backup.
- Code rollback: redeploy previous release, clear caches, keep collection disabled.
- DB rollback: only with approved DB restore/rollback procedure. `migrate:rollback` drops `resident_income_profiles`; requires verified backup and data-loss acceptance. Prefer restoring verified backup/snapshot for production incidents.
- If partial failure after migration, disable `KABARANGAY_INCOME_COLLECTION_ENABLED`, investigate logs/audit, and restore from verified backup if data integrity is uncertain.

## Verification commands

Run from the project root with the intended environment loaded:

```powershell
php artisan test --compact --filter=IncomeProfilingTest
./vendor/bin/pint --dirty --format agent
npm run types:check
npm run build
```

Focused Pint on changed PHP files is acceptable when `--dirty` includes unrelated worktree files; use explicit file paths in that case. Local isolated verification may use a temporary environment script, but production operation depends only on deployed `.env` or host environment variables.


## Deployment statement

Production deployment and production migration are **not executed** by this change. Execute only after required approvals and a verified backup exist.
