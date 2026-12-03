<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Library;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class AssetRights
{
    public static function onHold(array|Builder $entryIds): bool
    {
        return DB::table('fms_asset_rights')->whereIn('entry_id', $entryIds)->where('legal_hold', true)->exists();
    }

    public static function workspaceHasHolds(int $workspace): bool
    {
        return DB::table('fms_asset_rights as rights')->join('fms_entries as e', 'e.id', '=', 'rights.entry_id')
            ->where('e.workspace_id', $workspace)->where('rights.legal_hold', true)->exists();
    }

    public static function expiry(int $entry): ?string
    {
        return DB::table('fms_asset_rights')->where('entry_id', $entry)->value('expires_at');
    }

    public static function assertAvailable(array $entryIds): void
    {
        abort_if(DB::table('fms_asset_rights')->whereIn('entry_id', $entryIds)->where('expires_at', '<=', now()->utc())->exists(),
            403, 'The license for this file has expired.');
    }

    /** @param list<object> $entries @return list<object> */
    public static function visibleInShare(array $entries): array
    {
        if ($entries === []) {
            return [];
        }
        $expired = DB::table('fms_asset_rights')->whereIn('entry_id', array_column($entries, 'id'))
            ->where('expires_at', '<=', now()->utc())->pluck('entry_id')->map(static fn ($id): int => (int) $id)->all();

        return array_values(array_filter($entries, static fn (object $entry): bool => ! in_array((int) $entry->id, $expired, true)));
    }

    public static function expiryForEntryQuery(): Builder
    {
        return DB::table('fms_asset_rights')->whereColumn('entry_id', 'fms_entries.id')->select('expires_at');
    }

    /** Return an expiry limit for new delivery grants. */
    public static function authorizeVersion(string $version, string $workspace): ?int
    {
        $expiry = DB::table('fms_asset_rights as rights')->join('fms_asset_versions as v', 'v.entry_id', '=', 'rights.entry_id')
            ->join('fms_entries as e', 'e.id', '=', 'rights.entry_id')->join('fms_workspaces as w', 'w.id', '=', 'e.workspace_id')
            ->where('v.id', $version)->where('w.public_id', $workspace)->value('rights.expires_at');
        return self::authorizeExpiry($expiry);
    }

    public static function authorizeExpiry(?string $expiry): ?int
    {
        if ($expiry === null) {
            return null;
        }
        $time = Carbon::parse($expiry, 'UTC')->getTimestamp();
        abort_if($time <= now()->getTimestamp(), 403, 'The license for this file has expired.');

        return $time;
    }
}
