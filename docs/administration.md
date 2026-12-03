---
title: "Installation administration"
description: "Investigate processing, storage, access and AI usage across a Media Studio installation."
---

Enable Administration in the published `config/media-studio.php` and apply the core migrations:

```php
'administration' => [
    'enabled' => true,
    'host_gate' => 'operate-platform-studio',
    'worker_probes' => true,
    'health_disks' => ['private-s3'],
    'storage_checks' => [], // Workspace public IDs to reconcile in the background.
],
```

Set `host_gate` to an application-defined Laravel Gate for every tenant-aware installation. Define the Gate against the host's actual identity model. For example, an application that stores a platform operator flag can use:

```php
use Illuminate\Support\Facades\Gate;

Gate::define('operate-platform-studio', fn (User $actor): bool =>
    $actor->is_platform_operator === true);
```

Grant `studio.administration.view` to your installation operator. Assign these additional permissions individually:

| Permission | Capability |
| --- | --- |
| `studio.administration.processing` | Retry failed jobs and schedule regeneration. Actions also check the relevant workspace and processing permissions. |
| `studio.administration.storage` | Queue a read-only storage integrity check. |
| `studio.administration.capacity` | Set the managed upload limit and its warning threshold for a workspace. |
| `studio.administration.security` | Inspect public links, API tokens and Capture connections. |
| `studio.administration.revoke` | Revoke access with a reason. Requires security access. |
| `studio.administration.activity` | Read the installation activity feed. |
| `studio.administration.audit_export` | Export a filtered activity report or inspect selected governance event details. Requires activity access. |

Administration works without Filament. Workspace Owner and Admin roles retain their existing workspace access. Assign installation grants only to operators who may see the corresponding cross-workspace metadata.

## Overview and system health

Overview shows current installation metrics, a link from failed-conversion counts to the relevant job state, and hourly or daily trends for uploads, managed storage and failed renditions. The trends distinguish missing snapshots from zero. The scheduler records an hourly snapshot and updates the daily total. Upload counts depend on the activity log. Overview and health load independently.

The scheduler records its heartbeat every minute and attempts the health probes every five minutes. Queue reachability reports backend access. Enable `worker_probes` to verify that an asynchronous worker actually consumes a probe and to see its queue delay. Enable it with a shared Studio cache store when workers, scheduler and web run on separate machines. Probes cover configured rendition, extraction, analysis and assistant queues. Recent storage samples cover the configured managed disk and up to seven additional named disks.

A probe older than 12 minutes is marked stale. A worker acknowledgement older than 20 minutes is marked stale. An empty disk sample, a custom scanner without a probe, and a queue with no worker response remain unverified. Locate the worker, verify that it listens on the displayed connection and queue, and check its latest application logs. A fresh scheduler heartbeat confirms scheduler execution.

To report the result of a recovery exercise, configure `restore_evidence` with a callable returning an ISO 8601 `verifiedAt` and boolean `passed`. The host supplies the evidence. See [operations and restore drills](/operations).

## Processing and jobs

Filter by processing kind, state, workspace ID or recorded failure code. Open a row for the job identity, file, workspace, last transition and attempt count when available.

- **Renditions:** Studio can requeue a failed current rendition or an expired processing lease. It reauthorizes the original processing principal.
- **Text and OCR:** Studio can retry a failed or undispatched extraction on a current managed version. The requesting operator must also have normal write and processing access to the workspace. An asynchronous content queue is required.
- **Regeneration:** Inspect up to 100 candidates in a workspace, review the eligible count and sample, then confirm. The scheduler advances at most four entries per workspace at a time and waits for that wave to settle. The operation retains progress after reload and keeps prior conversions while it prepares replacements using the current conversion configuration.

Retrieving job metadata does not make the file downloadable. The existing asset policies apply.

## Workspaces and storage

Search workspaces by name prefix, tenant ID or owner ID. A workspace's details show current managed bytes, registered usages, active links and active uploads. The impact report complements the [workspace removal workflow](/workspace-retirement).

Set a managed upload limit in MiB and a warning threshold as a percentage. Studio measures active managed originals and checks a positive byte delta under the workspace lock before publishing an upload or replacement, including a trimmed video saved as a new version. External storage, historical versions, derivatives and Trash have their own lifecycles. Storage transfers and restorations can change usage independently of upload publication.

Storage reports logical bytes recorded by Studio. To run a background check, enter the workspace public ID in Storage. For recurring checks, add workspace public IDs to `administration.storage_checks`. A bounded, read-only step follows the checkpoint each minute, checking registered managed originals and renditions. It counts a missing object only if the catalogue still points to the exact disk and key that were checked. Native S3 additionally lists the workspace's managed original and rendition prefixes using continuation tokens. It reports listed bytes and candidates older than one day absent from the relevant Studio asset, upload and rendition retention records. For other adapters the reverse scan is unavailable. Investigate candidates against provider and application records before removing any objects.

## Security and activity

Filter active, expired and revoked access by type, workspace, owner or supported permission. The expiry and last-use filters apply where the corresponding data exists. Link visits are measurable when link analytics is enabled. API tokens record use, and Capture has no last-use measurement. Inspect scope and expiry before revoking access. The reason is written to the governance audit. Secrets and one-time URLs are excluded.

User activity includes file and governance events. Filter by actor, actor type, workspace, operation or date. Authorized operators can export up to 1,000 matches as JSON and inspect approved governance details such as a revocation reason. Host logins and raw HTTP traffic use the host's own audit tooling.

## AI usage and limits

The AI report records new calls to the assistant, image and video analysis and OCR by workspace, operation, provider and model. It distinguishes started, completed and failed calls. Token counts are available when the provider supplies them. A multi-frame video or multi-page OCR job can make more than one provider call. Meilisearch manages embedding provider calls within its own service.

Configure daily provider-call limits in UTC. The workspace public ID overrides the default for a given operation. Zero blocks new calls for the operation. Limits apply before the provider call, including calls whose result later fails. The report flags configured budgets at `ai_warning_percent` (default 80).

```php
'ai_limits' => [
    'default' => ['assistant' => 100, 'ocr' => 500, 'image_analysis' => 250, 'video_analysis' => 80],
    '01M6TF7X1MD67JKPT1BRPZSAJ6' => ['assistant' => 200],
],
'ai_warning_percent' => 80,
'ai_prices' => [
    'provider-id' => [
        'model-id' => ['currency' => 'USD', 'input_per_million' => 2.00, 'output_per_million' => 10.00],
    ],
],
```

Prices above are an example of the configuration format. Use your actual provider rates. Estimated costs cover measured tokens at the configured rates. Reconcile invoices and embedding usage with the provider. Daily snapshots and usage metrics are retained for 90 days through the Studio scheduler.
