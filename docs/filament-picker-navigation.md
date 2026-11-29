---
title: "Picker navigation and remembered locations"
description: "Configure compact, folder and workspace layouts across Filament and optional FLEX Fields integrations."
---

## One shared Choose media interface

The native `StudioMediaPicker`, native `StudioFileUpload`, optional FLEX Fields
`StudioFileUpload`, RichEditor, FLEX Rich Editor and MarkdownEditor mount the same
Studio picker. Choose one of three navigation presets:

| `pickerLayout()` | Choose media navigation |
| --- | --- |
| `compact` | Default. File browser without the folder sidebar; workspace choice remains in the header when multiple workspaces are configured. |
| `folders` | Folder sidebar and breadcrumbs. Workspace choice stays in the header. |
| `workspaces` | Workspace choice above the folder tree in the sidebar. A single configured workspace does not show a redundant selector. |

These presets affect the modal. The field's `layout('grid')` or FLEX Fields'
`uploadLayout('grid')` controls the selected files **outside** the modal and remains
independent. There are three navigation presets, not three upload layouts.
On narrow screens the sidebar becomes a navigation drawer.

## Native Media Picker

```php
use UseFlex\MediaStudio\Integrations\Filament\StudioMediaPicker;

StudioMediaPicker::make('gallery')
    ->studio(
        workspace: [$marketingWorkspaceId, $productWorkspaceId],
        moduleUrl: '/studio-assets/studio.js',
        stylesheetUrl: '/studio-assets/studio.css',
    )
    ->pickerLayout('workspaces')
    ->studioWorkspaceFolders([
        $marketingWorkspaceId => ['initial' => $campaignFolderId, 'scope' => $marketingRootId],
        $productWorkspaceId => ['scope' => $catalogRootId],
    ])
    ->rememberLocation()
    ->acceptedFileTypes(['image/*'])
    ->multiple()
    ->minFiles(1)
    ->maxFiles(8)
    ->layout('grid');
```

An allowlist contains at most 20 workspace ULIDs. A folder mapping may only refer
to those workspaces. `scope` restricts selected files to that folder and its
descendants on the server; `initial` specifies a starting folder. Configure an
initial folder inside its scope. When both are configured, `initial` takes precedence; otherwise opening starts
at the scope root. A valid remembered destination can reopen deeper inside it.
For a single workspace the existing initial/scoped-folder methods remain available.
For multiple workspaces use the mapping rather than a global folder ID.

Selecting across configured workspaces keeps one selection. The shared selection
limit applies to the whole selection, not separately to each workspace. Switching
workspace clears the previous workspace's search and filters.

## FLEX Fields FileUpload

```php
use Bjanczak\FilamentFlexFields\Filament\Forms\Components\FlexFileUpload;

FlexFileUpload::mediaStudio('gallery')
    ->studio(
        workspace: [$marketingWorkspaceId, $productWorkspaceId],
        moduleUrl: '/studio-assets/studio.js',
        stylesheetUrl: '/studio-assets/studio.css',
        acceptedMimeTypes: ['image/*'],
    )
    ->pickerLayout('workspaces')
    ->studioWorkspaceFolders([
        $marketingWorkspaceId => ['scope' => $marketingRootId],
        $productWorkspaceId => ['scope' => $catalogRootId],
    ])
    ->rememberLocation(workspace: true, folder: true)
    ->multiple()
    ->maxFiles(8)
    ->uploadLayout('grid');
```

The native `StudioFileUpload` exposes the same navigation and remembering methods.
FLEX Fields is optional: none of the native components require it.
Selected Studio assets remain references, with no second upload or copied binary.
Direct uploads from an upload field target the **first** configured workspace and
its configured upload folder. Changing the library picker workspace does not
silently change that upload destination. Configure `uploadFolder` explicitly when
required; its destination must be within the first workspace's scope.

Use `configureStudioPickerUsing()` for additional shared preview/presentation
options. Workspace, MIME, count and folder restrictions are checked on submission;
a hidden control is not an authorization boundary.

## Remember the authenticated user's location

Remembering is opt-in, and workspace/folder remembering are independent:

```php
$field->rememberLocation(); // Last workspace and last folder.
$field->rememberLocation(workspace: true, folder: false); // Workspace, configured starting folder.
$field->rememberLocation(workspace: false, folder: true); // Folder only in the configured default workspace.
$field->rememberLocation(false, false); // Disable.
$field->rememberLocation(key: 'product-gallery', ttl: 60 * 60 * 24 * 14);
```

The default TTL is 30 days, configurable through
`media-studio.cache.picker_location_ttl`. A per-field TTL must be between 1 second
and 90 days. The stored value is one last workspace/folder pair, not a history of
all visited folders. Folder-only mode does not restore a folder belonging to a
different workspace.

Preferences are separated by authenticated principal, current tenant, host
Livewire class, field/action identity and configured workspace/folder policies.
An explicit `key` can intentionally share a location between related fields in
the same host component; use distinct keys for independent instances. It does not
share preferences between users or tenants. Changing the workspace allowlist or
folder policy invalidates the old preference namespace.

Every restored location is checked again against current workspace access, folder
existence, ancestor availability and folder scope. Deleted folders, revoked access
and invalid cached data fall back to the configured initial destination. The
normal browser and submission authorization still runs. A cache outage is reported
by Laravel and does not prevent opening or selecting files. Failed preference
writes do not cause a modal re-render or reset its selection.

## RichEditor and FLEX Rich Editor

Pass the shared picker configuration hook to the plugin:

```php
use UseFlex\MediaStudio\Integrations\Filament\RichEditorStudioPlugin;
use UseFlex\MediaStudio\Integrations\Filament\StudioPicker;

new RichEditorStudioPlugin(
    workspace: [$marketingWorkspaceId, $productWorkspaceId],
    moduleUrl: '/studio-assets/studio.js',
    stylesheetUrl: '/studio-assets/studio.css',
    acceptedMimeTypes: ['image/*'],
    allowUpload: false,
    configurePicker: fn (StudioPicker $picker) => $picker
        ->pickerLayout('workspaces')
        ->workspaceFolders([
            $marketingWorkspaceId => ['scope' => $marketingRootId],
            $productWorkspaceId => ['scope' => $catalogRootId],
        ])
        ->rememberLocation(key: 'article-images'),
);
```

This works with native RichEditor and optional FlexRichEditor. Both insert using
the editor's normal command and check the configured picker policy on the server.
Keep the renderer's plugin configuration consistent when using persistent attachment IDs.
Editor insertion remains a single reference; upload-field selection counts do not
apply to a rich-text insertion action.

## MarkdownEditor

```php
use Filament\Forms\Components\MarkdownEditor;
use UseFlex\MediaStudio\Integrations\Filament\MarkdownStudio;
use UseFlex\MediaStudio\Integrations\Filament\StudioPicker;

MarkdownStudio::attach(
    editor: MarkdownEditor::make('body'),
    workspace: $workspaceId,
    moduleUrl: '/studio-assets/studio.js',
    stylesheetUrl: '/studio-assets/studio.css',
    acceptedMimeTypes: ['image/*'],
    allowUpload: false,
    configurePicker: fn (StudioPicker $picker) => $picker
        ->pickerLayout('folders')
        ->folders(scope: $approvedFolderId)
        ->rememberLocation(key: 'markdown-images'),
);
```

## Low-level field and select action

`StudioPicker` exposes `pickerLayout()`, `workspaceFolders()` and
`rememberLocation()` directly. High-level upload fields call the workspace mapping
method `studioWorkspaceFolders()` to distinguish their upload configuration from
picker navigation.

```php
use UseFlex\MediaStudio\Integrations\Filament\Actions\SelectFileAction;
use UseFlex\MediaStudio\Integrations\Filament\StudioPicker;

SelectFileAction::make()
    ->workspace($workspaceId)
    ->assets('/studio-assets/studio.js', '/studio-assets/studio.css')
    ->configureStudioPickerUsing(fn (StudioPicker $picker) => $picker
        ->pickerLayout('folders')
        ->folders(scope: $approvedFolderId)
        ->acceptedMimeTypes(['application/pdf'])
        ->rememberLocation(key: 'document-action'));
```

For custom low-level actions, resolve submitted data through
`$picker->resolveSelectedReference($data)` to apply that field's MIME and folder
policies, in addition to ordinary Studio authorization. Configure workspace scopes
on the field itself; selection state never grants access to another workspace.

## Cache and bounded navigation

```php
// config/media-studio.php
'cache' => [
    'store' => 'redis', // null uses Laravel's configured default store.
    'prefix' => 'fms',
    'catalog_ttl' => 300,
    'picker_location_ttl' => 60 * 60 * 24 * 30,
],
```

Configure the Redis connection in Laravel's cache/database configuration. No
second Redis client or required Redis dependency is introduced. Array cache is
suitable for tests; use a persistent cache store to remember locations between
requests. Preference writes send one small location after a completed navigation,
deduplicate unchanged locations and use a renderless Filament method.

Folder browsing reuses Studio's cursor pagination and virtualized tree. It does
not fetch a complete workspace tree. The tree transport retains at most four
workspace clients, evicts older ones, bounds retained branches/pages and keys
expansion state by scope root. Scoped browsing starts at the configured root and
does not load the global All files branch. Workspace selection is an explicit,
bounded allowlist. Multi-workspace reference resolution routes selected IDs in one
indexed lookup, then uses normal authorization per touched workspace.

Cache holds immutable catalogs and optional location hints. Permissions,
selection validation and mutable library contents are not made authoritative by
cache. S3 remains the storage configuration, independently of the cache store.

## Allow or disable uploads inside Choose media

| Integration | Selection only | Selection and upload |
| --- | --- | --- |
| `StudioMediaPicker` | `->allowUpload(false)` (default) | `->allowUpload()` |
| Native StudioFileUpload and FLEX Fields `FlexFileUpload::mediaStudio()` | `->allowPickerUpload(false)` (default) | `->allowPickerUpload()` |
| RichEditor, FLEX RichEditor and MarkdownEditor adapters | `allowUpload: false` | `allowUpload: true` (default) |
| Low-level `StudioPicker` | `->allowUpload(false)` | `->allowUpload()` |

For upload fields, `studioUpload()` toggles the field's direct upload control.
`allowPickerUpload()` independently enables a file upload button inside the
modal. Uploading within Choose media stores the file in the currently open
workspace and folder using the Studio API. Select the uploaded file to attach
it to the form. Direct field uploads keep their separately configured destination.

Enabling picker upload requires both the PHP option and current server
authorization, including workspace write access and `uploads.create`.
A picker option cannot grant permissions or bypass tenant, storage, file size
or upload policies. The picker checks its configured MIME types before sending
files and validates selected references on the server. Use workspace upload
policy for rules that must also apply to direct API requests. Selection-only
mode removes the picker entry points for upload, including paste and shortcuts.
