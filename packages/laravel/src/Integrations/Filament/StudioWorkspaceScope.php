<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Integrations\Filament;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use UseFlex\MediaStudio\Library\MediaReferences;

/** Bounded workspace routing for globally unique asset/version references. */
final class StudioWorkspaceScope
{
    public static function normalize(string|array $workspace): array
    {
        $ids = is_array($workspace) ? array_values(array_unique($workspace, SORT_REGULAR)) : [$workspace];
        if ($ids === [] || count($ids) > 20 || array_filter($ids, fn ($id): bool => ! is_string($id) || ! Str::isUlid($id)) !== []) {
            throw new InvalidArgumentException('Configure between 1 and 20 valid Studio workspace ULIDs.');
        }

        return $ids;
    }

    /** One indexed routing query, then the authoritative resolver per touched workspace. */
    public static function resolve(string|array $workspace, array $references, bool $availableOnly = false, bool $presentation = false, ?string $thumbnailPreset = null): array
    {
        $allowed = self::normalize($workspace);
        abort_if(count($references) > 120, 422, 'Resolve at most 120 media references at once.');
        foreach ($references as $reference) {
            abort_unless(is_array($reference) && isset($reference['assetId']) && is_string($reference['assetId']) && Str::isUlid($reference['assetId']), 422);
            abort_if(isset($reference['workspaceId']) && ! in_array($reference['workspaceId'], $allowed, true), 422);
        }
        $resolver = app(MediaReferences::class);
        $principal = StudioPicker::principal();
        if (count($allowed) === 1) {
            return $resolver->resolve($principal, $allowed[0], $references, $availableOnly, $presentation, $thumbnailPreset);
        }
        $routing = DB::table('fms_entries as e')->join('fms_workspaces as w', 'w.id', '=', 'e.workspace_id')
            ->whereIn('w.public_id', $allowed)->whereIn('e.public_id', array_column($references, 'assetId'))
            ->select('w.public_id as workspace_key', 'e.public_id as asset_key')->get()->pluck('workspace_key', 'asset_key');
        $groups = [];
        foreach ($references as $reference) {
            $owner = $routing[$reference['assetId']] ?? null;
            abort_if(isset($reference['workspaceId']) && $reference['workspaceId'] !== $owner, 422);
            if ($owner === null && $availableOnly) {
                continue;
            }
            abort_if($owner === null, 404, 'A selected file is outside the configured workspaces.');
            $groups[$owner][] = $reference;
        }
        $files = [];
        foreach ($groups as $owner => $batch) {
            foreach ($resolver->resolve($principal, $owner, $batch, $availableOnly, $presentation, $thumbnailPreset) as $file) {
                $files[StudioReference::key($file)] = [...$file, 'workspaceId' => $owner];
            }
        }

        return array_values(array_filter(array_map(static fn (array $reference): ?array => $files[StudioReference::key($reference)] ?? null, $references)));
    }

    public static function assertFolders(array $files, ?string $fallback, array $folders): void
    {
        $groups = [];
        foreach ($files as $file) {
            $groups[$file['workspaceId'] ?? $fallback ?? ''][] = $file;
        }
        foreach ($groups as $workspace => $batch) {
            $scope = $folders[$workspace]['scope'] ?? null;
            StudioFolderScope::assert($workspace, $batch, $scope);
        }
    }
}
