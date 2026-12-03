<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Processing;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use UseFlex\MediaCore\Video\VideoRenderer;
use UseFlex\MediaStudio\DocumentThumbnails\DocumentThumbnails;
use UseFlex\MediaStudio\Identity\Principal;
use UseFlex\MediaStudio\Renditions\ImagePresets;
use UseFlex\MediaStudio\Renditions\VideoRecipes;

/** Resolve the same supported recipes for upload, regeneration and backfill. */
final class RenditionPlanner
{
    public static function supportsImage(object $entry): bool
    {
        return $entry->media_type === 'image' && in_array($entry->mime_type, ['image/jpeg', 'image/png', 'image/webp', 'image/avif'], true)
            && ($entry->size_bytes ?? 0) <= config('media-studio.processing.thumbnails.max_source_bytes', 26214400);
    }

    public static function videoSourceLimit(): int
    {
        return max(1048576, min(1073741824, (int) config('media-studio.processing.video.max_source_bytes', 268435456)));
    }

    public function recipes(object $workspace, object $entry, Principal $principal, ?Model $owner = null): array
    {
        $model = $owner === null ? null : $owner::class;
        $thumbnail = config('media-studio.processing.thumbnails.preset', 'thumbnail-v1');
        $document = app(DocumentThumbnails::class)->recipe($entry, $model);
        if ($document !== null) {
            return [$thumbnail => $document];
        }
        if ($entry->media_type === 'video' && is_string($entry->mime_type) && VideoRenderer::supports($entry->mime_type)
            && ($entry->size_bytes ?? PHP_INT_MAX) <= self::videoSourceLimit()) {
            return VideoRecipes::recipes();
        }
        if (! self::supportsImage($entry) || ! $this->imageEnabled($workspace, $entry, $principal)) {
            return [];
        }
        if ($model === null && config('media-studio.processing.model_renditions', []) !== []) {
            $model = DB::table('fms_asset_versions')->where('id', $entry->current_version_id)->value('rendition_model');
        }
        $preview = config('media-studio.processing.preview.preset', 'large-v1');
        $recipes = [];
        foreach (ImagePresets::forModel($model) as $preset) {
            if (($preset->name === $thumbnail && ! config('media-studio.processing.thumbnails.enabled', true))
                || ($preset->name === $preview && ! config('media-studio.processing.preview.enabled', true))) {
                continue;
            }
            $recipes[$preset->name] = $preset->recipe;
        }

        return $recipes;
    }

    private function imageEnabled(object $workspace, object $entry, Principal $principal): bool
    {
        $enabled = config('media-studio.processing.native.enabled', true);
        if (is_string($enabled) && class_exists($enabled)) {
            $enabled = app($enabled);
        }
        if (is_callable($enabled)) {
            $enabled = $enabled($workspace, $entry, $principal);
        }

        return $enabled === true;
    }
}
