---
title: Deploy and operate Studio
description: Configure queues, scheduled maintenance, private storage, and smoke tests for a Laravel installation.
---

Choose a [private local disk](/storage-local) or [S3 disk](/storage-s3), then configure [queues and scheduled maintenance](/queues-and-scheduler) for your enabled features.

## Check the database during an upgrade

Add the new Media Studio migration files to your application's migration
directory. Keep previously published migration filenames, since Laravel can
assign new timestamps when publishing. On upgrades, add only the migrations
listed as missing instead of re-publishing the entire directory.

Run the host migrations and then verify Studio's migration history before
switching traffic to the new code or restarting its workers:

```bash
php artisan migrate --force
php artisan media-studio:schema:check
```

The check exits with status 1 and lists any unapplied core migrations. Keep
optional feature migrations in the deployment process for the features you use.
The check reads Laravel's migration history and does not modify the database.

The upload reservation migration (`index_upload_reservations`) builds indexes on
the existing upload session table. Apply it before switching worker and web
traffic to the new code. If content extraction is installed, also apply the
`index_pending_content_jobs` migration from `media-studio-search-migrations`.
On large installations, measure the index-build duration on a copy of the
database before scheduling the upgrade.

The `index_administration_file_timeline` migration indexes the file activity
timestamp and ID. Apply it before enabling the updated Administration activity
view on an existing installation. Estimate index-build duration on a copy if
your file activity table is large.

If the Assistant is installed, apply `index_assistant_attachment_admission`
from `media-studio-assistant-migrations`. It indexes active attachment reservations
and attachment lookup for a message run.

### Roll back on a copy first

Test a rollback against your application's published migration files and a copy
of its database. Rolling back a migration can remove the Studio data stored by
that migration. Keep a restorable backup before changing the schema.

For MySQL installations that already published `shared_archive_jobs`, compare
its `down()` method with the current package before rolling back that migration.
The corrected method drops the `share_id` foreign key before dropping the
`fms_shared_archive_jobs` index. Keep the published filename and apply the
method correction to the application's copy if needed.

## Run only the workers you configure

Use Laravel's normal scheduler and queue worker service. Route each optional worker to its configured connection and queue. Keep the timeout and retry settings consistent with the longest supported job in that queue.

```bash
php artisan schedule:list
php artisan queue:failed
php artisan queue:work redis --queue=media-studio-ai
php artisan queue:work redis --queue=document-thumbnails
```

These worker examples assume a configured Redis connection and matching feature settings. For video edits, thumbnails, assistant runs, and workspace operations, use the actual queue names in the published configuration. Check the Laravel worker process after deploying configuration or code changes.

## Validate delivery and recovery

1. Test a signed-in user and an unauthorized user against the same workspace and asset.
2. Upload a small image and an allowed large file. Verify the original, progress, and derivative states independently.
3. Preview a document and seek within a video through the same ingress and CDN used in production.
4. Create and disable a test share. Reopen its URL in a separate session to verify revocation.
5. Verify a restore from the application's backup process with the database, private objects and required encryption keys in the same recovery exercise.

| Symptom | First place to inspect |
| --- | --- |
| Workspace or extension route returns 404 | Feature configuration, actual route prefix, optional migrations and config cache |
| Upload works, thumbnails stay pending | Queue and processor binaries on the worker machine |
| Signed media fails after a host change | [Delivery profile and URL signing](/cdn-delivery) |
| Missing files from a read-only mount | [Source reconciliation](/source-synchronization) |
| API client can authenticate but receives a permission error | [Token scopes and workspace permissions](/api/authentication) |

```bash
php artisan route:list --path=media-studio
php artisan media-studio:navigation:maintain --help
php artisan media-studio:trash:maintain --help
```

See [encryption](/encryption) for key handling and existing-object migration. Keep Studio environment values, API tokens and provider credentials out of public logs and browser bundles.

## Scan managed uploads before publication

Studio can keep managed originals in private staging until a scanner returns a
clean verdict. This gate covers ordinary uploads, guest uploads, replacements
and completion of resumable local or S3 multipart uploads. While a file is
being scanned, it has no published Studio entry or version. Studio cannot serve
it through media routes or schedule its previews, indexing or AI analysis.

Enable the built-in ClamAV adapter in the published Studio config:

```php
'upload' => [
    'quarantine' => [
        'scanner' => \UseFlex\MediaStudio\Uploads\ClamavUploadScanner::class,
        'endpoint' => env('MEDIA_STUDIO_CLAMAV_ENDPOINT', 'unix:///run/clamav/clamd.ctl'),
        'timeout_seconds' => 30,
        'max_bytes' => 100 * 1024 * 1024,
    ],
],
```

Run ClamAV with current definitions on a private socket or a protected network.
The application sends the staged bytes to the scanner, so keep the daemon in
the appropriate trust boundary. Align its `StreamMaxLength`, upload limits,
lease durations and reverse proxy timeouts. Scanning takes place in the
finalization request and uses a bounded stream. The built-in adapter verifies
the size and checksum of the bytes it sends to ClamAV. An incomplete verdict
or scanner outage returns a retryable 503. A detection or a file over the
configured scan limit returns 422. Upload session and staging retention
policies clean unpublished bytes; there is no user-visible malware library.

To supply your own scanner, implement
`UseFlex\MediaStudio\Uploads\UploadScanner` and configure its class. Return
false for a positive detection and throw if a verdict cannot be obtained. The
file must match the supplied size and checksum. The gate is for Studio-managed
uploads. Linked disk or Spatie collections require scanning in their source
application.

## Rehearse recovery and concurrent uploads

Keep a database snapshot, its corresponding private objects and the original
encryption keys in separately protected backups. For a restore drill:

1. Record a private asset's workspace ID, version ID and checksum before the
   snapshot. Use a test workspace and record the time and last successful write.
2. Restore the database into an isolated environment. Restore the storage
   namespace and encryption keys from the same recovery point. Preserve object
   keys and encryption scopes. Keep background jobs paused during verification.
3. Open the original version through Studio as an authorized user and compare
   its bytes with the recorded checksum. Repeat as an unauthorized user to
   check the access boundary. Verify a rendition and a representative range
   request if the installation serves video.
4. Measure elapsed recovery time and the last successfully restored write.
   Restore testing should exercise the database engine, object storage, delivery
   configuration and key management used in the real deployment.

The package CI runs optional Filament, FLEX Fields, Spatie and S3 SDK integration
tests in a separate job. It also exercises concurrent same-key uploads against
MySQL and a local S3-compatible test server. The recovery test independently
restores a SQLite database, private encrypted storage and the original key.
Run the equivalent drills against your staging environment for evidence about
your infrastructure and recovery objectives.
