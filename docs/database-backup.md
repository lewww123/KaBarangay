# Database Backup

Local workflow configuration for encrypted Supabase PostgreSQL backups to Cloudflare R2. The daily schedule is enabled in the workflow file; this document does not deploy the workflow, access production data, or authorize deletion of existing backups.

## Current workflow

- Workflow: `.github/workflows/database-backup.yml`
- Triggers: `workflow_dispatch` and `schedule`.
- Schedule: enabled with cron `0 10 * * *` (10:00 UTC = 18:00 Asia/Manila, no DST). It becomes live only after the workflow is pushed to the default branch; no push was performed here.
- Permissions: `permissions: {}`; the workflow does not use the GitHub API or write to the repository.
- Concurrency: `group: database-backup`, `cancel-in-progress: false`; overlapping runs queue instead of racing uploads or retention.
- Retention deletion: inactive for scheduled runs; manual `workflow_dispatch` only when `skip_retention` is explicitly set to `false`.
- Prefix: `backups/`.
- Object name: `backups/kabarangay-YYYYMMDDTHHMMSSZ-r<run_id>.dump.age`.
- Dump format: `pg_dump --format=custom --compress=gzip:6 --no-owner --no-privileges`.
- Archive validation: `pg_restore --list` must succeed and return at least one table-of-contents entry before encryption.
- Encryption: pinned age binary with verified SHA-256; ciphertext must have the age header and a plausible size.
- Plaintext: destroyed before any network upload; no plaintext GitHub artifact is produced.
- Upload verification: R2 object size, stored SHA-256 metadata, and encrypted readback size/SHA-256 must all match the local ciphertext.
- Failure logs: connection strings are checked for TLS/port safety without printing values; database, age, AWS and retention command errors are sanitized before display.

## Required GitHub Actions secrets

Verify names only; do not print, echo or copy values. GitHub CLI can list names with `gh secret list`; in the GitHub UI use Settings -> Secrets and variables -> Actions.

| Secret | Purpose |
| --- | --- |
| `SUPABASE_DB_URL` | Direct or session-mode PostgreSQL connection string. Must use TLS (`sslmode=require`, `verify-ca`, or `verify-full`) and must not use transaction-mode pooler port `6543`. Port `5432` is expected. |
| `R2_ENDPOINT` | Bare HTTPS Cloudflare R2 endpoint, e.g. `https://<account>.r2.cloudflarestorage.com`. |
| `R2_BUCKET` | Existing R2 bucket name. |
| `R2_ACCESS_KEY_ID` | R2 API token access key ID. |
| `R2_SECRET_ACCESS_KEY` | R2 API token secret key. |
| `AGE_RECIPIENT` | Existing age public recipient (`age1...`). Never store the private identity in GitHub Actions. |

The R2 token needs object write/read for `backups/`, list access for retention, and delete access only if retention deletion is approved. The Supabase role needs read/export access sufficient for `pg_dump`; no production writes are performed by this workflow.

## PostgreSQL compatibility

The workflow installs the PostgreSQL 17 client from PGDG because the Ubuntu runner's default client may be older than the Supabase server. Before dumping it runs `SHOW server_version` and rejects a server major newer than the installed client. It also rejects ambiguous or duplicate `port`/`sslmode` parameters and rejects port `6543`, because `pg_dump` requires a direct or session-mode connection.

Actual Supabase compatibility cannot be certified locally without the configured connection secret and an authorized GitHub run. The manual backup test is the required compatibility proof.

## Manual backup test

Run from GitHub Actions:

1. Confirm the six secret names exist. Do not reveal values.
2. Run `database-backup` with `workflow_dispatch`.
3. Keep `skip_retention` checked/default `true` so existing backups are not deleted.
4. Confirm the job reaches the summary with an object key, plaintext destroyed before upload, and size/SHA-256 readback verified.
5. Confirm the R2 object is `.dump.age` only; no plaintext `.dump` object should exist under `backups/`.
6. Perform the isolated restoration procedure below.
7. After manual upload and isolated restoration are approved, push/deploy the workflow so the already-enabled schedule runs from the default branch.

A successful R2 upload alone is not sufficient proof of a restorable backup.

## Authorized decryption and isolated restoration

Perform this only on an authorized offline/isolated workstation using the existing offline age identity. Never restore into production.

```bash
export OBJECT_KEY="backups/kabarangay-YYYYMMDDTHHMMSSZ-r<run_id>.dump.age"
export BACKUP_FILE="/secure/backups/$(basename "$OBJECT_KEY")"

aws s3 cp "s3://<bucket>/${OBJECT_KEY}" "$BACKUP_FILE" \
  --endpoint-url "https://<account>.r2.cloudflarestorage.com" \
  --only-show-errors

stat -c '%s %n' "$BACKUP_FILE"
sha256sum "$BACKUP_FILE"

age --decrypt --identity /secure/offline/age-identity.txt "$BACKUP_FILE" \
  > /secure/backups/restore-test.dump

pg_restore --list /secure/backups/restore-test.dump
```

Use a throwaway PostgreSQL instance or container, never the production database:

```bash
export PGHOST="<isolated-host>"
export PGPORT="5432"
export PGUSER="<isolated-user>"
export PGDATABASE="kabarangay_restore_test"

createdb "$PGDATABASE"

pg_restore \
  --dbname="$PGDATABASE" \
  --format=custom \
  --no-owner \
  --no-privileges \
  --exit-on-error \
  /secure/backups/restore-test.dump
```

Sanity-check schema, row counts and representative application tables against expected recovery criteria. Then destroy local plaintext and ciphertext copies securely:

```bash
shred -u --zero /secure/backups/restore-test.dump 2>/dev/null || rm -f /secure/backups/restore-test.dump
shred -u --zero "$BACKUP_FILE" 2>/dev/null || rm -f "$BACKUP_FILE"
```

## Retention

- Configured retention is 30 days; automatic retention deletion remains inactive until approval.
- Manual runs default to `skip_retention: true`; no existing backup is deleted unless the operator explicitly clears that input on a manual run.
- Scheduled runs never delete backups while automatic retention deletion is unapproved.
- Retention runs only after a successful upload and only for the manual opt-in path.
- Retention only considers keys under `backups/` matching `kabarangay-YYYYMMDDTHHMMSSZ-r<run_id>.dump.age`, skips the current run's object, and fails the job if the listing or delete request reports errors.
- A truncated listing produces a warning and is treated conservatively; it does not silently expand cleanup.
- Do not delete existing backups without explicit approval.

## Local validation performed

- Symfony YAML parse: passed (`1` job, `9` steps).
- Schedule parse: `triggers=workflow_dispatch,schedule`, `cron=0 10 * * *`.
- Retention gate parse: `steps.upload.outcome == 'success' && github.event_name == 'workflow_dispatch' && !inputs.skip_retention`.
- Bash syntax check on all `9` workflow `run` blocks: passed.
- `git diff --check`: passed after workflow edits.

## Blockers before full backup verification

- GitHub CLI is not installed locally, so configured secret names could not be verified through `gh secret list`. Names are defined in the workflow and can be checked in the GitHub UI.
- No Supabase connection/version test was run because credentials and GitHub execution are external.
- No manual R2 upload was run.
- No encrypted download/decrypt/`pg_restore --list` verification was run.
- No isolated database restoration was run.
- The daily schedule is enabled locally but is not live until pushed by the owner; automatic retention deletion remains inactive.
