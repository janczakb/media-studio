---
title: "Set up FLEX Fields and Studio"
description: "Verify optional integration support, serve matching assets and authorize the workspace."
---

Install compatible FLEX Fields and Studio packages in the host application. Check that the installed FLEX Fields build provides `FlexFileUpload::mediaStudio()`. This factory selects `UseFlex\MediaStudio\Integrations\FlexFields\StudioFileUpload`.

## Verify the installed packages

```bash
composer show janczakb/filament-flex-fields
composer show useflex/media-studio
```

Use your licensed package distribution or the application's configured Composer repositories. Apply [Studio installation](/installation), migrations and [Filament setup](/filament-setup) before adding the field.

## Prepare an authorized workspace

### Find your workspace ID

Open Media Studio in your own application and select a workspace, such as **Media library**. If you can manage that workspace, open **Account menu → Workspaces · Settings → General** and copy the **Workspace ID**. You can also copy the value of `fmsWorkspace` from a workspace URL.

```text
https://app.example.com/admin/media-studio?fmsWorkspace=01ARZ3NDEKTSV4RRFFQ69G5FAV&fmsFolder=01ARZ3NDEKTSV4RRFFQ69G5FAW
```

Here the workspace ID is `01ARZ3NDEKTSV4RRFFQ69G5FAV`. If you need a fixed upload destination or browse scope, open that folder and copy its separate `fmsFolder` value. Use the IDs from your own installation.

With URL synchronization disabled, sign in to your application and request `GET /media-studio/api/v1/workspaces`. Find the workspace by name and copy its `items[].id`. Use your configured prefix or the [tenant-aware API base](/filament-tenancy) where applicable.

### Pass the ID to the field

For a fixed workspace, set `STUDIO_WORKSPACE_ID` to the copied value in your application's `.env` and read it through Laravel configuration.

```php
// config/studio-integration.php
return [
    'workspace_id' => env('STUDIO_WORKSPACE_ID'),
];
```

Use `workspace: config('studio-integration.workspace_id')`, as in the example below. When the workspace depends on the current Filament tenant, pass a closure that resolves the workspace from your application's server-side tenant mapping. For create forms, use a resolver that works before the record exists.

The current user needs workspace access to choose files and Studio upload permission to add new files. See [permissions](/filament-permissions).

## Serve the Studio assets

Serve the matching Studio JavaScript module and stylesheet and pass their URLs to `studio()`. FLEX's component assets use its asset manager. Studio's module and CSS are loaded when its picker mounts. Serve `rich-editor-extension.js` alongside the module when using the [rich editor integration](/filament-flex-rich-editor).

For example, this field allows choosing existing PDF files only.

```php
use Bjanczak\FilamentFlexFields\Filament\Forms\Components\FlexFileUpload;

FlexFileUpload::mediaStudio('documents')
    ->studio(
        workspace: config('studio-integration.workspace_id'),
        moduleUrl: '/studio-assets/studio.js',
        stylesheetUrl: '/studio-assets/studio.css',
        acceptedMimeTypes: ['application/pdf'],
    )
    ->studioUpload(false)
    ->multiple()
    ->maxFiles(5);
```

## Check the complete form workflow

Open Choose media, confirm the workspace is correct, select a permitted file and save the form. Reload and confirm its metadata is resolved. Then enable uploads in a test field, upload an allowed file and verify it appears once in Studio. The [persistence guide](/flex-fields/persistence) explains how to save references and protect used assets.
