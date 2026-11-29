---
title: "Media Studio in the panel menu"
description: "Register Media Studio and its folder icon in Filament navigation, restrict visibility, and link back to the panel."
---

## Add the built-in Studio page

Register `StudioPanelPlugin` in the target panel provider. The plugin adds an
authenticated Studio page and a menu entry with the Media Studio folder icon.
Publish the prebuilt assets and configure Studio permissions as described in
[Set up a Filament panel](/filament-setup).

```php
use UseFlex\MediaStudio\Integrations\Filament\StudioPanelPlugin;

return $panel->plugin(StudioPanelPlugin::make(
    slug: 'media-studio',
    group: 'Content Management',
    sort: 30,
));
```

For a panel at `/admin`, the default page URL is `/admin/media-studio`.
The menu and direct route both require the configured Studio view ability.
The API independently checks workspace membership and each operation. In a
panel using a custom authentication guard, make sure the Studio API uses the
same guard. In a tenant panel, configure [Filament tenancy](/filament-tenancy)
and register `TenantStudioPlugin` alongside `StudioPanelPlugin`. The page uses
the current tenant's URL and API.

The Studio logo opens the panel's default URL. Use the optional PHP
`logoUrl:` argument to select a different Filament page, for example:

```php
use App\Filament\Pages\Dashboard;
use Filament\Panel;
use Illuminate\Database\Eloquent\Model;

StudioPanelPlugin::make(
    logoUrl: fn (Panel $panel, ?Model $tenant): string => Dashboard::getUrl(
        panel: $panel->getId(),
        tenant: $tenant,
    ),
);
```

The plugin also accepts `label:`, `group:` and `sort:` to configure its menu
entry. Use an unoccupied lowercase URL segment for `slug:`. Plain Laravel
applications can [mount Studio independently](/embedding).

## Link to an existing Studio page

Use `StudioNavigationPlugin` when your application already has a Studio
route and you only need the menu entry.

In `AdminPanelProvider::panel()`, register the plugin alongside the other panel
plugins. For a Studio route called `media-studio` registered through the panel's
`authenticatedRoutes()`, use Filament to generate its full route name.

```php
use UseFlex\MediaStudio\Access\StudioPermissions;
use UseFlex\MediaStudio\Integrations\Filament\StudioNavigationPlugin;

$panel->plugin(StudioNavigationPlugin::make(
    url: fn (): string => $panel->route('media-studio'),
    group: 'Content Management',
    sort: 30,
    visible: fn (): bool => auth()->user()?->can(StudioPermissions::ability('view')) ?? false,
    active: fn (): bool => request()->routeIs($panel->generateRouteName('media-studio')),
));
```

The plugin adds the label **Media Studio** and its filled monochrome folder
icon. It uses your existing Studio page as the destination.

| Option | Default | Behavior |
| --- | --- | --- |
| `url` | Required | URL string or closure returning the destination. |
| `label` | `Media Studio` | Text displayed in the menu. |
| `group` | `null` | Use the exact name of a navigation group to place the entry inside it. |
| `sort` | `null` | Optional numeric order in the group. |
| `visible` | `true` | Boolean or closure controlling whether Filament displays the entry. |
| `active` | `null` | Optional closure controlling when Filament highlights the entry. |

To show the item only to users who can open Studio, pass a closure to
`visible:` that checks the same policy as your Studio page. The Studio page
and its API enforce their own access checks. For tenant panels, see
[Filament tenancy](/filament-tenancy) and register `TenantStudioPlugin` alongside
the navigation plugin if you use its tenant routes.

## Link the Studio logo back to Filament

In the same panel provider, pass the return URL to your Studio view from the
route callback. Filament resolves the URL from the current panel and tenant,
so changing the panel's path or domain does not require updating a hard-coded link.

```php
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Route;
use Illuminate\View\View;
use UseFlex\MediaStudio\Access\StudioPermissions;

$panel->authenticatedRoutes(function (): void {
    Route::get('media-studio', function (): View {
        $panelUrl = Filament::getCurrentPanel()?->getUrl(Filament::getTenant());

        return view('filament.media-studio', [
            'studioBranding' => array_filter([
                'logoHref' => $panelUrl,
                'logoLabel' => 'Back to Filament',
            ]),
        ]);
    })
        ->middleware('can:'.StudioPermissions::ability('view'))
        ->name('media-studio');
});
```

In this example, `filament.media-studio` is your Blade view that mounts Studio.
Have it pass the `$studioBranding` array as the Studio `branding` option.
The URL and label are configured entirely in PHP. The view only passes those
values to the existing Studio component.

For tenant-specific Studio pages, use `authenticatedTenantRoutes()` and supply
the active tenant when generating the Studio menu URL. If the view runs outside
a panel route, resolve the destination with `Filament::getPanel($panelId)` and
call `getUrl($tenant)` with the relevant authorized tenant model. In the bundled
standalone page, the equivalent setting is `media-studio.appearance.logo_href`.

## If the entry is missing

- Check that the chosen Studio plugin is registered on the panel you opened.
- Expand the group selected by `group:`, or look for the entry outside groups
  when no group is set.
- For the built-in page, confirm that the signed-in panel user has the Studio view ability. For a custom link, check its `visible:` condition and target URL.
