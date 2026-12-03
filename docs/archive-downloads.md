---
title: "Archives and bulk downloads"
description: "Configure streamed ZIPs and private archives created by workers."
---

Test a small selection first, then a folder with mixed content. For public collections, check the share’s separate download and archive controls.

## Stream a ZIP archive

Enable **Allow downloading the full collection** to let visitors download the shared collection as a ZIP archive, including folders and their contents. This option requires **Allow downloads** and is disabled for new links until selected. Existing links that allowed downloads before this option was added retain permission to download the full collection. Studio users can download a folder or their selected files and folders from the library. The archive contains the current accessible originals.

When browsing a shared folder, visitors can download just that folder and its contents. The server verifies that the folder is still part of the shared collection.

Archives are streamed without storing a complete copy on the server. The default maximum is 10,000 entries, counting folders as well as files; set `downloads.max_archive_entries` in `config/media-studio.php` to change it (maximum 50,000). Large archives need a server and proxy timeout suitable for the download. If access changes or a source becomes unavailable during transfer, the download can be incomplete and should be retried. ZIP64 support is required to open very large archives.

## Prepare an archive in the background

For signed-in Studio users, the optional background mode prepares a private ZIP and shows its status in the library. Ready archives can be downloaded more than once until they expire. If the selection or access changes, prepare a new archive. A queue outage can leave a newly accepted archive in **Queued**. Scheduled recovery submits it again after five minutes. Cleanup of expired ZIPs also waits five minutes before retrying a failed storage deletion.

```php
'downloads' => [
    'max_archive_entries' => 10000,
    'background_enabled' => true,
    'background_disk' => 'local', // Use a private disk.
    'background_max_entries' => 50000,
    'background_ttl_hours' => 24,
    'connection' => 'redis',
    'queue' => 'media-archives',
],
```

Studio checks the current folder structure, original versions and license expiry
before serving a prepared archive. These checks use bounded batches. If a
license expires before the download, Studio denies access to the ZIP. Install
the `index_archive_folder_traversal` migration on existing databases to index
the traversal of active folder children.

Run a queue worker on the configured connection and queue. Schedule
`php artisan media-studio:recover-archives` and `php artisan media-studio:prune-archives`
periodically. Studio admits up to three pending and 20 unexpired archive requests
per signed-in user and workspace. The public share workflow admits up to three
pending and ten unexpired jobs per link.

Recovery redispatches jobs queued for over five minutes and reclaims interrupted
jobs after 70 minutes. An expired archive becomes unavailable immediately. Its
storage receipt remains until an in-progress writer has finished or exceeded
that recovery window. Configure the worker to stop within the 60-minute job
timeout and set a longer queue retry interval. Each active worker needs temporary
local disk space for the archive before upload. Apply the latest migrations so
maintenance can find eligible archive jobs efficiently.

Guests with permission to download an entire collection can also prepare an archive
in the background. Changing or revoking the share invalidates the prepared download.
