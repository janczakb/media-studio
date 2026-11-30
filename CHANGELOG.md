# Changelog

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
