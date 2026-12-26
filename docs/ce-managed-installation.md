# Managed CE installation and recovery

Use the v3.11 installer for a fresh CE installation on Linux Docker (AMD64 or ARM64), Apple Silicon Docker or dedicated Ubuntu 24.04 LTS ARM64 with systemd. For an existing CE Sail installation, follow the adoption procedure below and keep a recovery copy. The signed release record identifies the source and image digests and the supported upgrade paths.

## Prepare the host

Install Python 3.10+, OpenSSL 3 and age/age-keygen. Docker mode additionally
requires a running Docker Engine and Compose v2. Native Linux requires PHP 8.4
and the extensions in `composer.json`, Composer 2, Node 24, the pinned pnpm
version, PostgreSQL 16 client/server, Redis 7, nginx, PHP-FPM and systemd.
Run managed Linux installation and recovery operations as root so every
application-owned file can be read and restored. On macOS, use the logged-in
Docker Desktop account. Native Artisan operations run as `www-data`; the
initial protected administrator setup runs with the operator's privileges.

Use a dedicated installation directory and allow enough free space for the
current release, next release, retained previous release, a full recovery backup
and temporary verification files. Native installation refuses existing global
`gaeld-*` systemd services belonging to another installation before collecting
administrator credentials or changing any service. Use a dedicated host for the
public native installer. Check both host free space and Docker's own
disk allocation. An external backup disk does not expand Docker's internal disk.

Download the [managed release public key](https://docs.gaeld.ch/keys/release.pub) from the independently hosted project documentation. Verify its SHA-256 against the fingerprint in your previously trusted copy of the public launcher or through your operator. Keep the verified file outside the installation and pass its path to `--trust-key`. For the November 2026 key, `sha256sum gaeld-release.pub` must print `a8fc25a937ba95210f64d75ae361ce20ed30c828b3712990c958f93224a3653c`. On macOS, use `shasum -a 256 gaeld-release.pub`. The signer for private EE acceptance has its own [public key](https://docs.gaeld.ch/keys/ee-acceptance.pub) and fingerprint `81c9d5e200e21fd0d6f0df020a5be0f97b31215d6237899e29e708fb56bf8f4c`.

Use one native recovery identity. Both classic X25519 and hybrid recipients
are supported. Keep a working identity and its recipient. Preserve earlier
identities so you can restore older backups.

For a new installation, choose an unused file in a protected directory
outside the installation. [age 1.4](https://github.com/FiloSottile/age/releases/tag/v1.4.0)
generates a hybrid identity by default. Make sure both the backup and recovery
hosts support it. If you need a classic identity for an older host, pass
`-pq=false` to age-keygen 1.4 when generating the key.

```sh
age-keygen -o /secure/gaeld-recovery.key
age-keygen -y /secure/gaeld-recovery.key
```

Use the second command's output for `AGE_RECIPIENT`. Keep a second copy of
the private identity off-site. The installer verifies the identity against
the recipient and uses it to decrypt and verify backups. Backups exclude
the identity itself.

Test a restore on the recovery host before relying on the backups.

## Install

Keep the `gaeld` entry point and `scripts/distribution` together. Set
`GAELD_RELEASE_VERSION` to the exact approved release number, without the
leading `v`, before running either installation or adoption.

```sh
./gaeld install --to "${GAELD_RELEASE_VERSION:?Set GAELD_RELEASE_VERSION}" --mode docker --root /srv/gaeld \
  --trust-key /trusted/gaeld-release.pub \
  --backup-recipient AGE_RECIPIENT \
  --identity-file /secure/gaeld-recovery.key
```

With a terminal, administrator details are collected with a protected password
prompt. Unattended installation requires `--admin-secret-file=/secure/admin.json`.
The JSON object contains `name`, `email`, `password`, `organization`, `currency`
and `locale`. Use permissions 0400 or 0600. Passwords require at least twelve
characters with letters and numbers. The file is mounted read-only only during
installation. A file created by the protected prompt is deleted afterwards;
an operator-supplied file remains the operator's responsibility. No generic
production password is printed.

`setup --to VERSION` is an alias for managed installation. Plain `setup` in a
development checkout retains the Sail development workflow.

Native Linux uses `--mode native` and an `--environment-file` containing the
operator's database/Redis settings and APP_KEY. It builds locked dependencies
and frontend resources in a fresh release directory and installs dedicated
systemd services. It does not update a customized checkout with `git pull`.

The layout separates `releases/VERSION`, the `current` link, `shared/storage`,
`shared/secrets`, `shared/.env`, backups and `.gaeld` operation state. Treat the
environment and provider secret files as sensitive. APP_KEY is generated only
for a genuinely new managed Docker installation. An existing missing key must
be restored, never replaced.

Before updating an existing native v3.11 or v3.12 installation, refresh the operator's
`gaeld` launcher and its accompanying `scripts/distribution` from the verified
corrected release. Run update and recovery with this launcher. It regenerates the
PHP-FPM and nginx configuration, including when restoring an older signed backup.
The native web server connects to `/run/gaeld-fpm.sock` as `www-data` with mode
0600. If an old launcher stops during the health check, use the corrected launcher
to restore the verified pre-update backup, then update again. Run `./gaeld doctor --root /srv/gaeld` to check the installed socket.

The web listener binds to localhost by default. Configure and validate your
HTTPS reverse proxy or private access solution before granting remote access.
The installer does not publish a server directly to the internet.

## Adopt an existing Sail installation

The adoption command recognizes clean, exactly tagged CE Sail installations at v3.8.28, v3.9.0 and v3.10.0. The target's signed manifest must include the installed version in its tested upgrade paths. Keep a copy of the release verification key and recovery identity outside both installations.

```sh
./gaeld adopt \
  --source /existing/gaeld-ce --root /srv/gaeld --to "${GAELD_RELEASE_VERSION:?Set GAELD_RELEASE_VERSION}" \
  --trust-key /trusted/gaeld-release.pub \
  --backup-recipient AGE_RECIPIENT \
  --identity-file /secure/gaeld-recovery.key
```

Use `--legacy-project` if the original Compose project name is not the inferred
one. The adoption process verifies the old checkout, stops its writers, backs
up and verifies database/files/keys/queues, and transfers into new managed
volumes. It preserves APP_KEY. The original tracked source and volumes remain
intact, with its application services stopped. Its PostgreSQL and Redis services
remain available; never run both applications as writable copies. Follow the recorded
operation state after an interruption. `--resume` explicitly retries adoption
into fresh managed volumes; it does not erase the old installation.
If the failed attempt may already have accepted new writes, resume also requires
`--confirm-replace-new-data` after reconciling those writes. A baseline adoption
backup cannot be restored as an older managed release: retain the original
checkout and volumes as the explicit fallback, and reconcile any new writes
before restarting the original installation. The two untracked Laravel
maintenance files (`storage/framework/down` and `storage/framework/maintenance.php`)
are expected while stopped; tracked changes and other untracked files still
require review.

### Migrate an installation unpacked from a public source archive

Obtain the **original** versioned CE archive from the published release assets. Verify its SHA-256 against the published digest using a separate trusted copy of the release record. Keep the archive outside the running source directory. For example, a source installation unpacked from v3.9.0 uses `gaeld-ce-v3.9.0.tar.gz`.

Run the same adoption command with `--source-archive /secure/gaeld-ce-v3.9.0.tar.gz --source-sha256 VERIFIED_SHA256`. The installer reads the archive's version and source commit, compares each packaged application file with the running copy, checks the Sail services and backs up the original database, files, environment and queues before transfer. Keep both installations and the recovery key until a restore has been tested on a separate system. If a packaged file has changed, reconcile it against the original release in an isolated copy before attempting adoption again.

### Return to the retained Sail installation

Keep the managed application's web, worker and scheduler services stopped, and
reconcile any writes accepted by it before returning to the original database.
Preserve its volumes, files and recovery evidence. A fallback does not merge
changes from the two databases.

The original v3.8.28 Sail entrypoint can regenerate APP_KEY on container startup
when it is absent from the container environment, even when `.env` already has
a key. **Do not simply restart the old containers.** First verify the retained
`.env` against the original environment fingerprint in the adoption record, or
recover the correct original environment from its verified backup. Never create
a new key to make an existing database start.

From the managed launcher directory, create a protected override outside both
installations. This reads the original key without printing it or evaluating
the environment file as shell code. The destination must not already exist;
replace the example paths with the recorded source and a secure directory.

```sh
umask 077
python3 - /existing/gaeld-ce/.env /secure/sail-recovery.override.json <<'PY'
import json
import os
from pathlib import Path
import sys

sys.path.insert(0, str(Path('scripts/distribution').resolve()))
from manage import env_values, valid_application_key

key = env_values(Path(sys.argv[1])).get('APP_KEY', '')
if not valid_application_key(key):
    raise SystemExit('Recover the original valid application key before fallback.')
with Path(sys.argv[2]).open('x') as output:
    os.chmod(sys.argv[2], 0o600)
    json.dump({'services': {
        service: {'environment': {'APP_KEY': key}}
        for service in ('laravel.test', 'worker')
    }}, output)
PY
```

Use the original project name recorded during adoption. Supply both Compose
files on every subsequent start; avoid `docker compose config` output because
it would expose the injected key. Start the retained database and Redis first,
then recreate the application services with the explicit original key:

```sh
docker compose --project-name ORIGINAL_PROJECT --env-file /existing/gaeld-ce/.env \
  -f /existing/gaeld-ce/docker-compose.yml -f /secure/sail-recovery.override.json \
  up -d --no-build --no-deps pgsql redis
docker compose --project-name ORIGINAL_PROJECT --env-file /existing/gaeld-ce/.env \
  -f /existing/gaeld-ce/docker-compose.yml -f /secure/sail-recovery.override.json \
  up -d --no-build --no-deps laravel.test worker
docker compose --project-name ORIGINAL_PROJECT --env-file /existing/gaeld-ce/.env \
  -f /existing/gaeld-ce/docker-compose.yml -f /secure/sail-recovery.override.json \
  exec -T laravel.test php artisan gaeld:doctor
```

Only after those checks and reconciliation, use the same Compose arguments to
run `exec -T laravel.test php artisan up` and reopen the original application.
Retain the protected override with the recovery procedure for any later restart.
The failed managed installation remains stopped until explicitly recovered.

## Update and diagnose

```sh
./gaeld doctor --root /srv/gaeld
./gaeld update --root /srv/gaeld --to APPROVED_NEXT_VERSION
```

Run the commands from the verified checkout of the version you are installing.
Qualification for v3.13.0-rc.19 covers upgrades from v3.12.0 through
v3.12.4. Starting with v3.13.0-rc.20, each candidate and the stable release
must also pass the upgrade from v3.12.5. Each starting version requires
separate Community and Enterprise tests. For v3.13.0-rc.19 and subsequent
v3.13.0 candidates and stable, use the signed Enterprise v2.10.5 package.
The acceptance receipt must match its commit, signed tag object, package
contents and registry archive. A newer Enterprise build requires separate
qualification.

Use candidates only in isolated test installations. Wait for the signed
stable manifest before updating a production installation to v3.13.0.

The v3.12.5 launcher supports upgrades from v3.11.0 and each release from
v3.12.0 through v3.12.4. The v3.12.4 launcher supports v3.11.0 and each
release from v3.12.0 through v3.12.3. Enterprise installations upgrading
to v3.12.4 or v3.12.5 require the signed EE v2.10.5
package. Before updating, verify that the database and files can be restored
together with the previous application and Enterprise versions.

The v3.12.3 checkout supports upgrades from v3.11.0, v3.12.0, v3.12.1 and
v3.12.2. The v3.12.2 checkout supports v3.11.0, v3.12.0 and v3.12.1.
The v3.12.1 checkout supports v3.11.0 and v3.12.0.

Keep the installed root and its enrolled public key. Launchers from v3.12.2
through v3.12.5 verify the signed manifest’s Redis and PostgreSQL image digests.
They accept the original database repositories when restoring a supported
predecessor. Use the same launcher to restore the predecessor backup.

Replace `APPROVED_NEXT_VERSION` with an exact published version whose signed
manifest permits your current version. Release manifests may record exact
tested CE/EE pairs backed by signed acceptance receipts. The public installer
installs CE images only; EE installations retain their private paired deployment
workflow. The public updater refuses to replace an EE installation with CE.

The updater verifies the signed manifest and artifact hashes, prepares the next
release, locks the operation, enters maintenance, stops scheduled triggers and
drains active workers. It creates and decrypts a coherent encrypted recovery
backup and verifies its contents before running forward migrations. It then
checks services and application health before reopening writes. Review the
application migrations for the target release during the rehearsal.

Any failed stage returns non-zero status and leaves an operation record for
diagnosis. Do not bypass that state with an in-place deployment or an unreviewed
database rollback. No application update or migration runs on its own.

### Rehearse the invoice upgrade to v3.14.0

Start from **stable v3.13.0**. The updater rejects v3.12 releases and
v3.13 release candidates as direct predecessors. Wait for each signed stable
release before updating production. Rehearse the upgrade on an isolated copy
with outbound mail, payments and webhooks disabled.

1. Restore the v3.13.0 database and files together. Choose an older invoice
   with a single preserved PDF, no saved payment details and no later changes.
   Record the SHA-256 of the PDF. Keep the original backup and recovery
   identity separate from the test installation.
2. After the update, reprint that invoice and compare the PDF with the
   recorded hash. Gäld needs a verified PDF and a matching receipt. A
   QR-IBAN alone cannot establish what was printed. If verification fails,
   keep the evidence and request a review. Users with invoice and accounting
   access can inspect **Preserved copies** individually. Viewing a copy does
   not establish which version the customer received.
3. Set an active receiving account as the default for a test customer. Create
   two drafts in the account currency. Leave the first on automatic selection
   and choose a different account on the second. Check both payment sections,
   issue the invoices and change the customer default. Reprint both invoices
   and verify that each keeps its issued payment details, including the account
   shown on any QR payment slip.
4. Change the test customer's email. Verify that resending stops until you
   review and confirm the new address on the invoice. Test reminders with an
   overdue invoice that has an outstanding balance. Refreshing the customer
   details of an older invoice cannot authorize reuse of a historical PDF.

API clients should stop automatic retries on HTTP 409 with
`invoice_pdf_review_required` or `invoice_recipient_review_required`.
Resolve the document or recipient discrepancy before attempting delivery.

If new invoices or payments have been recorded since the backup, preserve the
new transactions before any recovery. Restoring an earlier backup alone would
lose those writes.

## Backup and restore

```sh
./gaeld backup --root /srv/gaeld
./gaeld restore --root /srv/gaeld \
  --archive /backups/RECOVERY_ARCHIVE.age \
  --identity-file /secure/gaeld-recovery.key \
  --confirm-replace-data
```

Backups capture PostgreSQL through the existing Spatie database-dump component,
application files, configuration, keys, provider secrets, release metadata and
the installation's Redis state. Writers are stopped for coherence. Age provides
authenticated encryption; decryption and file-hash verification are mandatory.
Copy only completed backups and their receipts to Time Machine, Proton Drive
or a rotated off-site device.

Database recovery replaces the entire `public` application schema in one SQL
transaction. This also removes tables introduced by a later or partially failed
migration. It verifies the exact writable PostgreSQL 16 database, database and
schema ownership, and absence of other client sessions before replacement. A
database containing other application schemas is refused and requires a separate
reviewed recovery procedure. A SQL failure rolls back the complete schema change,
and application writers remain stopped. Extensions stored in `public` are restored
from the dump. The existing managed profile uses `--no-owner --no-acl`: the
application role owns restored objects; custom role grants require their own
operator procedure.

Restore replaces the coherent database/files/keys/version set. It requires
explicit confirmation because writes made after the backup would be lost.
Retain the exact release and EE artifact needed by that backup. An automatic
`migrate:rollback` is never used. A previous code directory alone is not a
database recovery plan.

### Schedule a fresh S3-compatible copy and select a recovery point

Use the capture time to measure possible data loss. The copy time tells you
whether the transfer ran. A copy verified at 08:00 of a capture made yesterday
at 02:00 still recovers yesterday's books.

The example uses [offsite.py](../scripts/distribution/offsite.py) and a named
rclone remote `vault` with a private, dedicated prefix for **one installation**.
Configure the provider's endpoint, TLS, credentials and retention outside the
command line. The backup operator needs to write new objects and read them back.
Keep the recovery key, administrator login, release verification key and exact
signed CE/EE software independently available. Restrict the receipt too. It
contains the original path and version.

Use a protected, operator-owned launcher at `/opt/gaeld` outside the managed
root. Pre-create `/mnt/recovery-index/books` with mode 0700 on a separate,
trusted volume. Back up that catalog independently of the object store and live
host. Allow space for an extra full readback and for private restore staging.

**Version compatibility.** v3.12.3 includes `backup`, its `.age.json` receipt and
confirmed `restore`. The off-site helper and the new restore flags are later
additions. To use the helper with v3.12.3, place a reviewed copy of
`offsite.py` alongside the original `manage.py` in a separate operator tools
directory. Keep the signed installation untouched. Use the v3.12.3 restore
instructions below with the older launcher.

Run this command manually first. Then schedule the same command, for example
daily at 02:15 in the scheduler's time zone, as the installation owner with the
same PATH, recovery-key access and rclone configuration. Protect the log and
alert on nonzero exit or a stale capture. This crontab example uses Linux paths.

```cron
15 2 * * * /usr/bin/python3 /opt/gaeld/scripts/distribution/offsite.py --catalog /mnt/recovery-index/books --remote vault:books/primary capture --root /srv/gaeld >>/var/log/gaeld-recovery.log 2>&1
```

Each run acquires the managed operation lock and takes a fresh backup. It
waits for writers to drain, captures the database, files and Redis, encrypts and
decrypts the archive, verifies its contents and restarts the services before
uploading. **There is no fixed maximum write pause.** Docker allows 2,100
seconds for a clean stop and waits up to 120 seconds during startup. Neither
limits the whole operation. Native services use systemd timeouts. Measure
`backup_seconds` on representative data and allow extra time. A failed backup
can leave writers stopped. Check the operation state before using `resume`.

Only a completed archive and its matching receipt are copied. Both are read
back and compared by SHA-256 before the helper records a success. Failed
transfers leave the prior verified point intact. Check the exit status as well
as the age of the last recovery point.

```sh
points() {
    python3 /opt/gaeld/scripts/distribution/offsite.py \
        --catalog /mnt/recovery-index/books --remote vault:books/primary "$@"
}
points status
```

Read `newest_capture.created_at` for the newest off-site capture and
`last_verified_copy.copy_verified_at` for the last successful round trip.
These can refer to different archives. The catalog records UTC times and
describes earlier checks. A later deletion, missing key or expired object can
still prevent recovery. The current backup receipt records the start of capture
with writers stopped. v3.12.3 recorded manifest creation later in that same pause.

### Rehearse before replacing anything

1. In a test company, note an existing posted journal entry, amount and an
   attached file. Run `points capture --root /srv/gaeld` and save the selected
   archive SHA-256 from `points status` outside the live installation. Add a
   uniquely named draft **after** capture and leave it unposted.
2. On a different host, prepare an initialized managed installation at
   `/srv/gaeld-drill` with its own PostgreSQL, Redis, files and pre-restore
   backup identity. Install the same signed release and exact EE package.
   Before restoring, block outbound mail, payments, webhooks and all routes
   to live services. The restore brings back real configuration, secrets and
   queued jobs and automatically restarts workers. Keep the drill inaccessible
   to customers. Use a read-only recovery remote and the independent catalog.
3. Recreate the `points` function above on that host. Use the saved digest,
   even if a later upload has become the newest. Use a fresh private directory
   for each fetch. Proceed only after a successful exit.

```sh
set -eu
umask 077
point='REPLACE_WITH_64_HEX_DIGITS_FROM_THE_TRUSTED_CATALOG'
points fetch --sha256 "$point" --directory /secure/selected > /secure/selected.json
archive=$(jq -er .path /secure/selected.json)
target=/srv/gaeld-drill
/opt/gaeld/gaeld restore --root "$target" --archive "$archive" \
    --identity-file /secure/original.key --expected-sha256 "$point" --preview
```

The preview decrypts and verifies the selected archive, checks release and EE
compatibility and shows the destination and replacement scope without stopping
writers. It needs scratch space for an encrypted copy, decrypted tar and extracted
files. Check the database, host, root, current version and capture time. A preview
cannot establish that the target database is idle or that a restore will succeed.

**Stop and review.** Confirm only the isolated destination. This replaces the
entire installation across all companies. Later writes disappear from the restored
state. A ready installation takes a safety backup first. A failed installation
may be unable to do that.

```sh
/opt/gaeld/gaeld restore --root "$target" --archive "$archive" \
    --identity-file /secure/original.key --expected-sha256 "$point" --confirm-replace-data
/opt/gaeld/gaeld doctor --root "$target"
```

**On v3.12.3**, initialize the disposable drill with the original backup
recipient and identity. That launcher uses the source identity to verify the
destination safety backup too. A separate destination key would fail during
maintenance. If that happens, keep the destination isolated and preserve its
state before retrying. Older launchers may omit the safety backup on a retry
after failure. The updated launcher checks the destination key before pausing
writes and supports distinct source and destination identities.

Use the same fetch and stop before the preview command. Inspect
the selected receipt with `jq '{version, created_at, verified_at, sha256}' "$archive.json"`.
Check the destination root, database and replacement list above manually. In the
private directory, run `printf '%s  %s\n' "$point" "$archive" | sha256sum -c -`
immediately before confirming. On that launcher omit `--expected-sha256` from
the confirmed command. The older launcher verifies the decrypted archive but
does not bind the confirmation to an expected digest itself.

Sign in to the drill, open the earlier posted entry, compare its amount and file,
then search for the new draft and verify it is absent. Record the exact digest,
timestamps, observed downtime and checks. Keep the original installation
unchanged and securely dispose of temporary plaintext and the drill when done.

For production, first stop incoming writes, preserve the latest state separately
and reconcile every transaction since the selected capture. Fetch **the same
digest** into a fresh directory. Set the intended live root explicitly, inspect
the destination again and obtain the operator's confirmation before repeating the
confirmed command. Check login, entries, documents, queues and pending external
actions before allowing traffic or outbound delivery.

## Mac operation

Use a writable user-owned installation directory, for example
`--root "$HOME/Gaeld"`, instead of the Linux `/srv/gaeld` example above. Retain
the installation launcher outside the replaceable release directories and use
the same root for installation, diagnosis, backup, update and recovery.

Enable Docker Desktop launch at login and test a complete restart followed by
login. With FileVault, the Mac must be unlocked before the Docker environment
is available. Keep the machine powered, connected and awake for scheduled jobs.
Confirm the external SSD is mounted and unlocked before expecting Time Machine
to copy completed backups. Test the behaviour after unplugging and reconnecting
the drive and after a power interruption.

Validate the daily backup schedule with the operator's macOS account. Time
Machine does not make a live PostgreSQL volume copy transactionally coherent.
Proton synchronisation is an additional copy of completed backups; check upload
completion, available space and recovery using the separately retained key.

These recovery backups support installation operation. They do not add a legal
archive, cryptographic accounting proof or a general GeBüV compliance claim.
