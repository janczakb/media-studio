<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Integrations\Filament;

use Closure;
use Filament\Contracts\Plugin;
use Filament\Navigation\NavigationItem;
use Filament\Panel;
use Illuminate\Support\HtmlString;

/** Registers a link to an application's existing Studio page. */
final readonly class StudioNavigationPlugin implements Plugin
{
    private function __construct(
        private string|Closure $url,
        private string $label,
        private ?string $group,
        private ?int $sort,
        private bool|Closure $visible,
        private ?Closure $active,
    ) {}

    public static function make(
        string|Closure $url,
        string $label = 'Media Studio',
        ?string $group = null,
        ?int $sort = null,
        bool|Closure $visible = true,
        ?Closure $active = null,
    ): self {
        return new self($url, $label, $group, $sort, $visible, $active);
    }

    public function getId(): string
    {
        return 'flex-media-studio-navigation';
    }

    public function register(Panel $panel): void
    {
        $panel->navigationItems([
            NavigationItem::make($this->label)
                ->url($this->url)
                ->icon(fn (): HtmlString => new HtmlString(view('media-studio::filament.icons.studio')->render()))
                ->group($this->group)
                ->sort($this->sort)
                ->visible($this->visible)
                ->isActiveWhen($this->active),
        ]);
    }

    public function boot(Panel $panel): void {}
}
