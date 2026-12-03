<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Processing;

use Illuminate\Database\Query\Builder;
use InvalidArgumentException;
use UseFlex\MediaStudio\Renditions\Renditions;

final readonly class RenditionExecution
{
    private const VIDEO_ROLES = ['poster', 'playback'];

    public function __construct(public string $family, public string $mode) {}

    public static function forRecipe(array $recipe): self
    {
        if (isset($recipe['document_generator'])) {
            return new self('document', $recipe['document_execution'] ?? 'command');
        }

        return self::native(in_array($recipe['role'] ?? null, self::VIDEO_ROLES, true) ? 'video' : 'image');
    }

    public static function native(string $family): self
    {
        $mode = $family === 'video' ? config('media-studio.processing.video.execution', 'queue')
            : config('media-studio.processing.native.image_execution', 'queue');
        if (! in_array($mode, $family === 'video' ? ['queue', 'command'] : ['queue', 'command', 'inline'], true)) {
            throw new InvalidArgumentException('Invalid '.$family.' rendition execution mode.');
        }

        return new self($family, $mode);
    }

    public function enabled(): bool
    {
        return $this->family !== 'document' || config('media-studio.processing.document_thumbnails.enabled', false);
    }

    public function canDispatch(): bool
    {
        if (! $this->enabled() || $this->mode === 'command') {
            return false;
        }
        if ($this->mode === 'inline') {
            return true;
        }

        return $this->mode === 'queue' && ($this->hasAsyncQueue()
            || ($this->family === 'image' && config('queue.connections.'.$this->connection().'.driver') === 'sync'));
    }

    public function hasAsyncQueue(): bool
    {
        $driver = config('queue.connections.'.$this->connection().'.driver');

        return is_string($driver) && $driver !== '' && ! in_array($driver, ['sync', 'null'], true);
    }

    public function connection(): string
    {
        $connection = match ($this->family) {
            'document' => config('media-studio.processing.document_thumbnails.connection'),
            'video' => config('media-studio.processing.video.connection') ?: config('media-studio.processing.connection'),
            default => config('media-studio.processing.connection'),
        };

        return $connection ?: config('queue.default', 'sync');
    }

    public function queue(): string
    {
        return match ($this->family) {
            'document' => config('media-studio.processing.document_thumbnails.queue', 'document-thumbnails'),
            'video' => config('media-studio.processing.video.queue') ?: config('media-studio.processing.queue', 'default'),
            default => config('media-studio.processing.queue', 'default'),
        };
    }

    /** @return list<self> */
    public static function available(): array
    {
        $routes = [self::native('image'), self::native('video')];
        if (config('media-studio.processing.document_thumbnails.enabled', false)) {
            foreach (['command', 'queue', 'inline'] as $mode) {
                $routes[] = new self('document', $mode);
            }
        }

        return $routes;
    }

    public function key(): string
    {
        return $this->family.':'.$this->mode;
    }

    /** @param list<self> $routes */
    public static function restrict(Builder $query, array $routes, string $prefix = ''): Builder
    {
        if ($routes === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $effective) use ($routes, $prefix): void {
            foreach (['recipe', 'replacement_recipe'] as $column) {
                $effective->orWhere(function (Builder $branch) use ($column, $routes, $prefix): void {
                    $replacement = $prefix.'replacement_recipe';
                    $column === 'recipe' ? $branch->whereNull($replacement) : $branch->whereNotNull($replacement);
                    $branch->where(function (Builder $allowed) use ($routes, $prefix, $column): void {
                        foreach ($routes as $route) {
                            $allowed->orWhere(fn (Builder $family) => $route->matchRecipe($family, $prefix.$column));
                        }
                    });
                });
            }
        });
    }

    private function matchRecipe(Builder $query, string $column): void
    {
        $generator = Renditions::recipeProperty($query, $column, 'document_generator');
        if ($this->family === 'document') {
            $execution = Renditions::recipeProperty($query, $column, 'document_execution');
            $query->whereNotNull($generator)->where($execution, $this->mode);

            return;
        }

        $role = Renditions::recipeProperty($query, $column, 'role');
        $query->whereNull($generator);
        if ($this->family === 'video') {
            $query->whereIn($role, self::VIDEO_ROLES);
        } else {
            $query->where(fn (Builder $image) => $image->whereNull($role)->orWhereNotIn($role, self::VIDEO_ROLES));
        }
    }
}
