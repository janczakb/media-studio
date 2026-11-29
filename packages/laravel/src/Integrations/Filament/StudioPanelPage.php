<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Integrations\Filament;

use Filament\Facades\Filament;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Route;
use UseFlex\MediaStudio\Http\ApiUrl;

final class StudioPanelPage
{
    public function __invoke(): Response
    {
        $panel = Filament::getCurrentPanel();
        abort_unless($panel !== null && $panel->hasPlugin(StudioPanelPlugin::ID), 404);
        abort_unless(StudioPanelPlugin::canOpen($panel), 403);

        $plugin = $panel->getPlugin(StudioPanelPlugin::ID);
        abort_unless($plugin instanceof StudioPanelPlugin, 404);

        if ($panel->hasTenancy()) {
            abort_unless(Filament::getTenant() !== null
                && Route::has($panel->generateRouteName('media-studio.workspaces'))
                && config('media-studio.routes.base_url_resolver') === FilamentTenantApiUrl::class, 404);
        }

        $profile = app(config('media-studio.member_profiles.resolver'))->resolve($panel->auth()->user());
        $logoUrl = $plugin->logoUrl($panel);

        return response()->view('media-studio::filament.studio-page', [
            'studioOptions' => [
                'baseUrl' => url(ApiUrl::base()),
                'locale' => str_replace('_', '-', app()->getLocale()),
                'moduleUrl' => asset('vendor/media-studio/studio.js'),
                'stylesheetUrl' => asset('vendor/media-studio/studio.css'),
                'user' => array_filter($profile, static fn (?string $value): bool => $value !== null),
                'branding' => $logoUrl && $logoUrl !== url()->current() ? ['logoHref' => $logoUrl] : [],
            ],
        ])->header('Cache-Control', 'private, no-store');
    }
}
