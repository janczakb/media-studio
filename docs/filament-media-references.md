---
title: "Media references and validation"
description: "Persist Studio references, track usage and handle removed files."
---

`StudioMediaPicker`, native `StudioFileUpload` and FLEX Fields FileUpload store
a pinned `assetId:versionId` string. Multiple fields store an ordered array of
the same strings. Treat these as identifiers, not filesystem paths or URLs.

```php
use UseFlex\MediaStudio\Integrations\Filament\StudioReference;

$reference = is_string($campaign->cover) ? StudioReference::parse($campaign->cover) : null;
if ($reference !== null) {
    $assetId = $reference['assetId'];
    $versionId = $reference['versionId'];
}
```

For an Eloquent gallery, use a JSON column and cast it to `array`. In the same
transaction as the owner record save, [register and replace its usages](/configuration#store-references-in-your-own-application).
Resolving or choosing an existing reference does not reupload the original.

### Save a gallery with its usages

Register the owning model in `media-studio.usage_owners`, and route the
validated form state through the same transaction as the usage update. This
example assumes `$campaign` is the authorized owner, the model casts
`gallery` to an array, and `$workspaceId` was resolved server-side.

```php
use Illuminate\Support\Facades\DB;
use UseFlex\MediaStudio\Integrations\Filament\StudioReference;
use UseFlex\MediaStudio\Library\MediaReferences;

DB::transaction(function () use ($campaign, $values, $workspaceId): void {
    $campaign->fill($values)->saveOrFail();

    $references = [];
    foreach (array_values($campaign->gallery ?? []) as $index => $value) {
        $reference = is_string($value) ? StudioReference::parse($value) : null;
        abort_if($reference === null, 422, 'Invalid Studio gallery reference.');
        $references[] = [...$reference, 'slot' => 'image-'.$index];
    }

    app(MediaReferences::class)->sync(
        actor: auth()->user(),
        owner: $campaign,
        attribute: 'gallery',
        workspaceId: $workspaceId,
        references: $references,
    );
});
```

An empty gallery passes an empty references array and clears that attribute's
previous usages. Keep the model's update policy and the Studio workspace
policy in effect. The sync resolves the entire selection again on the server.

## Store an ordered gallery in Studio

Use `storeAsStudioUsages()` on `StudioMediaPicker` to persist attachments
through Filament's relationship lifecycle. The gallery is stored in Studio's
usage registry with one pinned version per position. It can reuse existing
originals across records and keeps referenced files protected by Studio's
normal usage checks. Your model does not need a gallery column.

```php
use UseFlex\MediaStudio\Integrations\Filament\StudioMediaPicker;

StudioMediaPicker::make('gallery')
    ->studio($workspaceId, asset('vendor/media-studio/studio.js'))
    ->acceptedFileTypes(['image/*'])
    ->multiple()
    ->maxFiles(8)
    ->reorderable()
    ->storeAsStudioUsages();
```

Register the owner class in `media-studio.usage_owners` and grant the actor
permission to update that record. Each usage-backed field has one
server-resolved workspace and one dedicated usage attribute. Pass a different
attribute name to `storeAsStudioUsages('campaign_gallery')` if the field name
is unsuitable or if you want the storage key to survive a form rename.

Enable Filament database transactions (or wrap custom record and relationship
saves in one transaction on the same database connection). In a custom create
form, save the owner first, then call `$form->model($record)->saveRelationships()`.
The same MIME, folder and count rules apply at save. To release references
when removing an owner, clear the attribute's usages through
`MediaReferences::sync()` with an empty selection in the owner deletion
transaction while the owner still exists.

Use the column-backed configuration above if you need the field value in the
model's attributes. For selections across several workspaces, use an ordered
JSON field and manage the reference lifecycle in your application.

## Reuse one image in a product and an article

Select an existing Studio image in a product gallery, then insert the same image
in another record's [RichEditor](/filament-rich-editor). Both records can use
one stored original. Remove the image from the product field and save the
product. When you reload the article, its image still renders as long as its
asset version remains available and the reader has access.

| Action | Effect on the article |
| --- | --- |
| Remove the image from the product field and save | The product drops its reference. The article keeps using the same file. |
| Choose **Move to trash** in Studio while the article has a registered usage | Studio blocks the operation with a conflict. |
| Trash the file when neither record has a registered usage | Studio can trash it. Authenticated Studio content URLs stop serving the image while it is in Trash. |
| Restore the file before permanent cleanup | The same private version URL works again if the version is still available and the reader has access. Deleted share links stay deleted. |

### Protect a RichEditor image from deletion

Register the article independently of the product in `media-studio.usage_owners`.
Store the article's body and synchronize the images it still contains in the
same transaction. Use [private attachment IDs](/filament-rich-editor#persist-private-attachment-ids)
to keep the workspace, asset and version identity in RichEditor content.
An embedded URL or attachment ID alone leaves the usage registry unchanged.

For a single-workspace article, this example assumes your save handler has
validated the editor content and collected its Studio image references. Each
reference contains `assetId`, `versionId` and an optional `rendition`. Resolve
the workspace from the article on the server and reject attachment IDs that
belong to another workspace. Pass all images still present in the body on
every save. Studio checks access to the workspace and resolves the references
again before writing usage records.

```php
use Illuminate\Support\Facades\DB;
use UseFlex\MediaStudio\Library\MediaReferences;

DB::transaction(function () use ($actor, $article, $body, $workspaceId, $images): void {
    $article->body = $body;
    $article->saveOrFail();

    $references = [];
    foreach (array_values($images) as $index => $image) {
        $references[] = [...$image, 'slot' => 'image-'.$index];
    }

    app(MediaReferences::class)->sync(
        actor: $actor,
        owner: $article,
        attribute: 'body',
        workspaceId: $workspaceId,
        references: $references,
    );
});
```

An empty image list releases the article's usages for `body`. Studio leaves the
asset in the library, even when the last usage is removed. See [Trash, restore
and retention](/trash#shared-files-and-application-references) for the separate
deletion workflow.

## Deleted or unavailable media

Deleted Studio files are removed from the field selection when the form loads
and again before validation/save. For example, if two of five selected assets
are trashed in Studio, only the three available references remain; no broken
preview tiles are rendered and saving does not fail because of those deleted
references. This applies to native StudioFileUpload, its optional FLEX Fields
adapter and StudioMediaPicker. Normal required/minimum-count rules still apply
to the remaining selection. Workspace access or backend failures do not clear
the selection. Removing a reference never reuploads or deletes another asset.

### Picker constraints and thumbnail conversions

Native StudioFileUpload, FlexFileUpload::mediaStudio() and StudioMediaPicker
share `studioThumbnailPreset()`. Pass a preset name, a closure or null to use
Studio's configured thumbnail role. The named rendition must already be generated
or registered in Studio. Opening a field never generates conversions or scans
storage. Missing thumbnails show file icons; originals are loaded only for an
explicit preview/download, never as a thumbnail fallback.

```php
FlexFileUpload::mediaStudio('photos')
    ->studio($workspaceId, $moduleUrl, $stylesheetUrl,
        acceptedMimeTypes: ['image/*'])
    ->studioThumbnailPreset('picker-card')
    ->multiple()->minFiles(1)->maxFiles(8);

StudioMediaPicker::make('documents')
    ->studio($workspaceId, $moduleUrl, $stylesheetUrl)
    ->acceptedFileTypes(['application/pdf'])
    ->studioThumbnailPreset('document-card')
    ->multiple()->minFiles(1)->maxFiles(5);
```

MIME restrictions accept exact types and category patterns such as image/*.
Folder rows remain visible for navigation. Native acceptedFileTypes() restrictions
also reach the modal; combined native/Studio restrictions use their intersection
for browsing and both are enforced on save. Incompatible restrictions reject
configuration instead of showing all file types.

The modal starts with existing references selected. These count toward the total
maximum across folders. At capacity, unselected files are disabled; deselecting
a file frees a slot. Multiple fields with maxFiles(1) retain this hard limit.
Confirmation replaces the field with the complete edited selection. Cancellation
preserves its old value. Minimum/maximum counts are checked in modal validation
and the parent form. An optional field with minimum zero can be cleared.
