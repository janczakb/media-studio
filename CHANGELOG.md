# Changelog

## 0.3.2 — 2026-12-03

### Improved

- Process workspace retirement in bounded batches of ready entries. Newly eligible parents are picked up in the same step when capacity remains.
- Batch API usage retention by exact token, date and shard keys, and reduce repeated metadata work in search results and native rendition batches.
- Resolve each destination path once per folder upload. Publish upload progress from incremental totals. The transfer list keeps its identity during progress updates, and pausing a transfer waiting for upload policy frees its slot without cancelling the shared request.
- Honor bounded HTTP retry delays from Studio for browser uploads. Finish partial writes during local staging and keep validating the expected byte count and checksum.
- Check shared archive access before opening each file while resolving the requested roots once per build. Revalidate the finished manifest before publication.

### Fixed

- Private and shared archive requests keep their saved job when dispatch fails. Recovery can continue with other archives during a partial outage.
- Archive and upload staging cleanup persist their next retry time before contacting storage. A failed deletion no longer occupies the next cleanup batch while it waits to retry.
- Presentation previews keep their loading state until the reader renders a slide or reports a slide error.
- Search restores note excerpts, colors and audio waveform data in result cards, skips stale index projections and displays each valid asset once.
- Move and restore reject a destination undergoing permanent removal. Share traversal also excludes folders in that state.

Run the new core migration before starting release workers and schedulers.

## 0.3.1 — 2026-12-03

### Fixed

- Resume workspace removal after queue outages. Maintenance picks eligible operations before applying the batch limit, and concurrent retry requests cannot reset an operation that has already resumed.
- Keep workspace upload slots moving when a waiting upload is paused or cancelled, even if the previous upload finishes at the same time.
- FLEX Capture 0.1.2 preserves upload receipts across pause, retry and background recovery. Delayed progress updates cannot overwrite newer transfer state. Expired screenshot batches release local storage once their blobs are no longer needed.
- CLI 0.1.1 bounds JSON responses from Studio while streaming and reports oversized or malformed responses as transfer errors.
- The Cloudflare delivery worker reads authorized media from R2 when its cache is unavailable. Attachments bypass the inline cache.

## 0.3.0 — 2026-12-03

### Added

- Installation-wide Administration with workspace and tenant capacity, storage checks, processing and regeneration jobs, security and access, audit activity, and AI usage.
- A Studio-style client portal with navigable folders, file preview and comments, and configurable guest uploads for files and folders.
- Per-link upload policies for accepted extensions and maximum file size, backed by server-side validation.
- Queue, scheduled command, or inline rendition execution where supported by the selected media profile. Scheduled processing can run without a dedicated queue worker.

### Improved

- Generate bounded image, video and document previews with verified source staging, clearer retry behavior, and preservation of the current preview during failed regeneration.
- Batch reads and writes for disk imports, source synchronization, navigation changes, search receipts, and workspace transfers.
- Add database indexes for archive expiry and traversal, upload reservations, administration reports, and rendition recovery.
- Preserve resumable upload state, verify incoming chunks before acceptance, and discard part records when the upload completes.

### Fixed

- Protect tracked media references during workspace deletion. Retrying the same removal request returns the original operation.
- Keep archive cleanup receipts while a worker may still be writing, and prevent delayed search tasks or assistant timeouts from overwriting newer state.
- Keep workspace member search open while remote matches load.
- Restore the Move action in File information using the same permission checks as the library.
- Keep share analytics layouts steady and align controls in Shared links, including visit counts and action buttons.

### Upgrade

Apply the new migrations, refresh published Studio assets, and run `php artisan media-studio:schema:check` before restarting workers. Review [Administration](https://studio.bjanczak.com/administration) and [processing configuration](https://studio.bjanczak.com/configuration-processing) when enabling the new capabilities. See the [upgrade guide](https://studio.bjanczak.com/operations#check-the-database-during-an-upgrade).

## 0.2.1 — 2026-11-30

### Added

- Request client approval of a specific file version, compare image versions and publish a separate link pinned to the approved version.
- Assign workspace access through groups and review workspace changes in an exportable audit log.
- Record license terms, expire access and place assets under a deletion hold. Studio checks access for shared files and prepared archives.
- Brand client portals, create folders from reusable templates and collect multiple guest uploads.
- Optionally scan managed uploads before publishing them. CI covers integrations, concurrent uploads on MySQL and S3-compatible storage, and encrypted recovery.

### Fixed

- Photos uses a file icon when a thumbnail is unavailable and keeps the preview accessible.
- Fixed migration index ordering for fresh MySQL installations.

### Upgrade

Apply the new database migrations before switching traffic or workers to the new code. Refresh the published assets and run `php artisan media-studio:schema:check`. See the [upgrade instructions](https://studio.bjanczak.com/operations#check-the-database-during-an-upgrade).

## 0.2.0 — 2026-11-29

### Added

- Open Media Studio directly from a Filament panel. Configure the navigation item and the Studio logo's return link in PHP.
- Choose compact, folder-tree or workspace-switching layouts for Filament pickers. Optionally remember the last authorized workspace and folder per user.
- Replace a file with a new upload or duplicate an eligible managed file from the library. Choose allowed upload behavior independently for picker integrations.
- Copy the public workspace ID from Workspace settings. Preview available thumbnails in Trash and mark an entire workspace inbox as read.

### Improved

- Keep Favorites, Recent and All files headers steady during navigation. Tighten toolbars and tables, and make the selected-file actions easier to distinguish.
- Adjust the Photos toolbar and video badges, fit the Comments filter menu inside the file preview, and display irregular aspect ratios as readable approximations alongside exact pixel dimensions.
- Show generated AI labels directly in file previews and let authorized users dismiss individual labels there. The label review API remains available.
- Expand English and Polish localization for Studio, notes, characters, shortcuts and FLEX Capture.
- Document picker configuration and permissions, Filament navigation, language overrides, AI workflows, Trash and the notification inbox.

### Upgrade

Refresh the published Studio assets after updating the package. The documentation includes the [installation and publishing commands](https://studio.bjanczak.com/installation). FLEX Capture 0.1.1 is available as a separate Chrome/Edge or Firefox ZIP in this release.

## 0.1.0 — 2026-11-18

First source-available Composer distribution of FLEX Media Studio.

- Laravel media workspace with optional Filament and FLEX Fields integrations.
- Media Core and matching prebuilt browser assets included in one installation.
- Asset publishing, optional standalone accounts, and Laravel Boost resources.
- Personal noncommercial use and commercial Single Project, Unlimited and Business licenses.

See the documentation for supported integrations, optional dependencies and operational requirements. This release does not certify a particular library size or deployment performance.
