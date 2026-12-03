---
title: Accept uploads from guests
description: Collect files through a protected share link and set per-link limits.
---

Use a dedicated managed folder to collect assets from a customer or contractor. Create a password-protected share with an expiry, allow guest uploads, and leave original downloads disabled if the guest only needs to submit files.

## Let guests upload files

Guest uploads are optional and disabled by default. Enable them globally, then turn on **Allow guests to upload files** when sharing a single managed folder:

```php
'sharing' => [
    // Keep your other sharing settings.
    'guest_upload_enabled' => true,
    'guest_upload_max_kilobytes' => 25600,
    'guest_upload_max_total_bytes' => 1073741824,
    'guest_upload_max_files' => 1000,
    'guest_upload_max_folders' => 250,
],
```

In the link editor, open **Advanced upload settings** to set a maximum file size in MiB, choose allowed extensions, or turn off **Upload folder**. For example, select **.pdf** under **Documents** and **.jpg** and **.png** under **Images** to collect proofs and images. The searchable list groups every extension allowed by the workspace and the installation by file category. Clearing the selection inherits the workspace policy. The effective policy combines the link, workspace, and installation limits. Studio checks the file's actual MIME type before publishing it.

Guests use **Upload → Upload files** in the portal toolbar. **Upload → Upload folder** preserves nested paths in browsers that support directory selection. It requires the link creator to have permission to create folders. In the bottom-right **Uploads** panel, guests can monitor progress, pause and resume chunked transfers while the portal is open, retry failed items, or cancel uploads. With JavaScript off, the toolbar form accepts one file per submission.

When chunked uploads are enabled in both server and workspace settings, eligible files are sent in parts. Guest chunks go through Studio and the accepted original is saved to the workspace disk, including S3-backed disks. Guest links use server-staged chunks. Configure the same shared staging and rate-limiting infrastructure used for application uploads in a multi-instance deployment.

Each link has lifetime limits for uploaded bytes, files and newly created directories. Deleting an item does not restore its quota. Studio rechecks expiry, revocation, password grants, tenant access and the creator’s permission before publication. A completed file produces guest activity and a notification for the link creator.

The management API accepts the same settings on share creation and update:

```json
{
  "allowUpload": true,
  "uploadPolicy": {
    "maxFileMiB": 20,
    "extensions": ["pdf", "jpg", "png"],
    "allowFolders": false
  }
}
```

## Verify a submission

1. Open the link in a signed-out browser and unlock it with the share password.
2. Submit an allowed file and check that it appears in the destination folder with guest activity.
3. Confirm the link creator receives the upload notification.
4. Revoke the link and verify the signed-out browser can no longer submit files.

If an upload fails, check both upload size limits, the MIME and extension rules, the remaining link quota, and the creator’s current upload permission. See [Manage links](/sharing#manage-links) for permission and revocation rules.
