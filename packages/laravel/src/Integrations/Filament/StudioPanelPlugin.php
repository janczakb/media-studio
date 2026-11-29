<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Integrations\Filament;

use Closure;
use Filament\Contracts\Plugin;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Route;
use InvalidArgumentException;
use UseFlex\MediaStudio\Access\StudioPermissions;

final readonly class StudioPanelPlugin implements Plugin
{
    public const ID = 'flex-media-studio-panel';

    private const ROUTE = 'flex-media-studio.page';

    private function __construct(
        private string $slug,
        private string $label,
        private ?string $group,
        private ?int $sort,
        private string|Closure|null $logoUrl,
    ) {}

    public static function make(
        string $slug = 'media-studio',
        string $label = 'Media Studio',
        ?string $group = null,
        ?int $sort = null,
        string|Closure|null $logoUrl = null,
    ): self {
        if (! preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', $slug)) {
            throw new InvalidArgumentException('The Studio page slug must be a single lowercase URL segment.');
        }

        return new self($slug, $label, $group, $sort, $logoUrl);
    }

    public function getId(): string
    {
        return self::ID;
    }

    public function register(Panel $panel): void
    {
        // Filament applies its tenant middleware here only on panels with tenancy.
        $panel->authenticatedTenantRoutes(function (): void {
            Route::get($this->slug, StudioPanelPage::class)->name(self::ROUTE);
        });

        StudioNavigationPlugin::make(
            url: static function () use ($panel): string {
                $tenant = $panel->hasTenancy() ? Filament::getTenant() : null;
                $slug = $panel->getTenantSlugAttribute();
                $parameters = $tenant === null ? [] : [
                    'tenant' => $slug === null ? $tenant->getRouteKey() : $tenant->getAttribute($slug),
                ];

                return $panel->route(self::ROUTE, $parameters);
            },
            label: $this->label,
            group: $this->group,
            sort: $this->sort,
            visible: static fn (): bool => (! $panel->hasTenancy() || Filament::getTenant() !== null)
                && self::canOpen($panel),
            active: static fn (): bool => request()->routeIs($panel->generateRouteName(self::ROUTE)),
        )->register($panel);
    }

    public static function canOpen(Panel $panel): bool
    {
        $actor = $panel->auth()->user();

        return $actor instanceof Authenticatable && app(StudioPermissions::class)->allows($actor, 'view');
    }

    public function logoUrl(Panel $panel): ?string
    {
        $tenant = $panel->hasTenancy() ? Filament::getTenant() : null;

        return $this->logoUrl instanceof Closure
            ? ($this->logoUrl)($panel, $tenant)
            : ($this->logoUrl ?? $panel->getUrl($tenant));
    }

    public function boot(Panel $panel): void {}
}
