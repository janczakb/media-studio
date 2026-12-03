---
title: "Optimize and recover media processing"
description: "Run or recover conversions, generate video posters and share identical outputs."
---

Use these workflows to recover a failed conversion or process a library incrementally. Check [queue deployment](/queues-and-scheduler) before enabling background processing.

## Optimize images already in Studio

Open the file's **More actions** menu and choose **Optimize image**. The worker
uses the current presets to generate variants. The previous conversions remain
available during processing and after a failed replacement. Open **File
information** to compare each resulting file size with the original.

The default keeps previously generated files. Choose **Remove replaced
conversions after the retention period** to make old Studio-generated variants
eligible for cleanup. The original file is preserved in both cases.

For a large library, process images in bounded batches. The default command
reports the selected batch. Add `--apply` to queue it. Use the printed cursor
with `--after` to resume. The principal must have write access to the workspace.

```bash
php artisan media-studio:renditions:backfill WORKSPACE_ULID user USER_ID --limit=250
php artisan media-studio:renditions:backfill WORKSPACE_ULID user USER_ID --limit=250 --apply
php artisan media-studio:renditions:backfill WORKSPACE_ULID user USER_ID --limit=250 --refresh --retention=prune --apply
php artisan media-studio:renditions:prune WORKSPACE_ULID --limit=250
php artisan media-studio:renditions:prune WORKSPACE_ULID --limit=250 --apply
```

Backfill without `--refresh` generates missing presets. Use `--refresh` to
rebuild existing Studio-owned variants, with `--retention=keep` by default.
Cleanup is opt-in and applies after `processing.native.retirement_grace_seconds`
(default 24 hours). Schedule the prune command if you want periodic cleanup.

For media managed by Spatie or an external provider, run that application's own
conversion job and resync the source in Studio. The source retains ownership of
its files and its retention policy.

## Generate video posters and playback previews

Video processing is optional and can run through a background queue or a scheduled Artisan command. Set
`FLEX_MEDIA_STUDIO_FFMPEG` to the absolute path of the FFmpeg executable.
On macOS, Homebrew's `ffmpeg-full` includes both poster encoders.

```php
// Inside the processing configuration
'video' => [
    'enabled' => true,
    'poster' => true,
    'poster_format' => 'webp', // webp or avif
    'poster_quality' => 78,
    'poster_edge' => 480,
    'compress' => true,
    'max_edge' => 1280,
    'crf' => 26,
],
```

The WebP poster uses `libwebp` and the AVIF poster uses `libaom-av1`. The
optional MP4 playback preview uses `libx264`. Check the executable with
`ffmpeg -encoders`. Downloads retain the original. Files awaiting an MP4
preview show **Processing video** in the library.

## Recover interrupted processing

Run the scheduler and register the bounded reconciliation command.

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('media-studio:renditions:reconcile --limit=100')
    ->everyMinute()
    ->withoutOverlapping();
```

Studio retries undispatched jobs, temporary renderer or storage failures and expired processing leases. A worker only processes renditions assigned to its processing identity. Workspaces paused by an exclusive operation are skipped before the candidate limit.

The reconciler marks an expired final processing attempt or exhausted queue dispatch as failed. Changed source bytes, unsupported images and rejected document archives stop automatic attempts. Repair the underlying problem and retry the job in Administration or refresh the rendition explicitly. An already published thumbnail remains available while its replacement is being retried.

Native workers record the intended output key before writing to storage. Publication clears that record. If the worker is interrupted or immediate cleanup fails, the existing `media-studio:renditions:prune` command can remove the unpublished output after a 24-hour grace period. Run its dry mode first and schedule `--apply` for workspaces where you want the cleanup to run automatically. The command confirms the object belongs to the workspace and checks for surviving references before deletion. It uses recorded keys instead of listing a storage bucket.

## Share identical small-image outputs

Native image batches prioritize the card thumbnail. A higher-quality variant that can supply the same thumbnail bytes takes priority within that shared group. When smaller
profiles resolve to the same geometry and compatible settings, their named
renditions reference the already-published object rather than encoding and
storing another copy. With the default profile, an 80×40 image has one physical
AVIF at large quality 50 while thumbnail, medium and large remain available.

Sharing is scoped to the source version and processing batch. Different formats,
crop geometry, metadata settings or destination disks remain separate. A shared
object is protected while any rendition or asset version still references it.

Disable it globally:

```php
'processing' => [
    'native' => ['deduplicate' => false],
],
```

Or disable sharing for an individual conversion:

```php
'medium-v1' => [
    'width' => 1000, 'height' => 1000,
    'format' => 'avif', 'quality' => 40,
    'deduplicate' => false,
],
```

This does not scan and merge previously generated files automatically.


### Verified AVIF output

AVIF requires encoder support in the installed GD or ImageMagick build. Automatic driver selection uses an available encoder; selecting an unsupported driver reports a conversion failure instead of saving another format with an `.avif` extension. Before publication, Studio checks the encoded file's actual MIME type, dimensions and AVIF container brand.

Quality and effort settings control compression, but different encoders may produce different file sizes from Sharp. AVIF is not guaranteed to be smaller than WebP for every image.

## Choose how thumbnails run

Choose execution independently for each family in `config/media-studio.php`. Rendering takes place on the PHP host or processing host and needs local temporary space, including when you store originals and thumbnails on S3.

Start with [the command setup for hosting without a worker](#shared-hosting-or-a-server-without-a-persistent-worker) or [a worker for heavier profiles](#a-worker-for-heavy-profiles). For renderer-specific options, see [images](/image-conversions), [PDF, Office and text](/document-thumbnails), and [video](/video-thumbnails).

| Setting | Queue | Command | Inline |
| --- | --- | --- | --- |
| `processing.native.image_execution` | Uses the configured processing queue. Laravel's `sync` connection runs this work in the upload process. | Stores pending image jobs for Artisan. | Explicitly runs image conversions after the upload transaction commits, even if the configured queue is asynchronous. Upload time includes rendering. |
| `processing.video.execution` | Requires an asynchronous connection and an FFmpeg worker. | Stores pending posters and enabled playback conversions for Artisan. | — |
| `processing.document_thumbnails.execution` | Requires an asynchronous document queue. | Stores pending first-page or text thumbnails for Artisan. | Requires `allow_inline => true` for the individual generator profile. Keep expensive or untrusted Office conversions on an isolated processing host. |

Document MIME profiles can override their execution mode. The execution mode for a document is saved in its recipe. Image and video workers read their execution settings from the current configuration.

### Shared hosting or a server without a persistent worker

Merge these settings into your published configuration. This example creates image thumbnails and PDF thumbnails, and produces video posters if FFmpeg is installed. Other document formats still need their own generator profiles.

```php
'processing' => [
    'native' => ['image_execution' => 'command'],
    'video' => [
        'enabled' => true,
        'execution' => 'command',
        'ffmpeg' => '/usr/bin/ffmpeg',
        'poster' => true,
        'compress' => false,
    ],
    'document_thumbnails' => [
        'enabled' => true,
        'execution' => 'command',
        'pdf_binary' => '/usr/bin/pdftoppm',
    ],
],
```

Upload requests record and return the pending work. From your application directory, run all command-mode families together:

```bash
php artisan media-studio:renditions:reconcile --run --limit=50 --max-seconds=45
```

For unattended generation, register one Laravel scheduled command and make sure your hosting runs Laravel's scheduler:

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('media-studio:renditions:reconcile --run --limit=50 --max-seconds=45')
    ->everyMinute()
    ->withoutOverlapping();
```

If your hosting has no scheduler, run the same Artisan command manually when you need thumbnails. You can also choose `inline` for images, and for explicitly enabled document profiles, if your HTTP request can accommodate rendering. Video remains available through the Artisan command. If you have no background process or command-line access, use inline for those supported types and choose a host that can run the relevant encoders for video processing.

### A worker for heavy profiles

Use an asynchronous Laravel driver such as Redis or database and keep a worker listening to the configured connection and queue. Videos inherit `processing.connection` and `processing.queue` unless `processing.video.connection` or `processing.video.queue` overrides them. Documents have their own connection and queue settings. Schedule the [recovery command](#recover-interrupted-processing) for queue-based work.

`--run` only executes work assigned to command mode. To process existing jobs directly for one family, including existing document recipes saved in queue mode, choose one of `--images`, `--videos`, or `--documents` instead. With no flags the command recovers queue and inline work.

`--limit` caps the candidate rows read per recovery step. Use `--batches` to separately cap how many conversion batches can start. Several presets for the same file version and processing identity count together toward the batch cap, so a library with many presets per file can use a larger candidate window with a conservative batch limit. Terminal-state recovery has a separate row cap of the same size as `--limit`. The command reads candidates in bounded pages. The time budget stops admitting new batches. An encoder already running can finish within its own deadline. A failed batch is recorded and processing continues with the remaining eligible files.

On a shared installation, add `--workspace` with the public workspace ULID from **Workspace settings** to process one library:

```bash
php artisan media-studio:renditions:reconcile --run --workspace=01J00000000000000000000000 --limit=100 --batches=10 --max-seconds=45
```

Replace the example ID with the public ID of the intended workspace. Omit the option for a shared runner.

[Audio waveforms](/audio-previews) have their own command and queue. [Application Files thumbnails](/application-files-thumbnails) have their own cache and warming command.

The worker reads conversion recipes once for each claimed batch and reuses the staged source across its presets. It keeps publication checks per output. The final successful output checks whether any Studio-owned work remains for that version.
