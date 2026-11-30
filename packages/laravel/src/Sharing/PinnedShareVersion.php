<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Sharing;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class PinnedShareVersion
{
    public static function holds(string $version): bool
    {
        return self::active()->where('pinned_version_id', $version)->exists();
    }

    public static function active(): Builder
    {
        return DB::table('fms_shares')->whereNull('revoked_at')
            ->where(function (Builder $query): void {
                // Accepted reviews can still be published after their guest deadline.
                $query->where('review_decision', 'approved')
                    ->orWhereNull('expires_at')
                    ->orWhere('expires_at', '>', now()->utc());
            });
    }

    public static function find(object $share, object $entry): ?object
    {
        $id = $share->pinned_version_id;
        if ($id === null) {
            return null;
        }

        return DB::table('fms_asset_versions')->where('id', $id)->where('entry_id', $entry->id)->first();
    }
}
