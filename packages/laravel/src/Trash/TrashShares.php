<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Trash;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Runs in the same workspace transaction as trashing. Links never revive on restore. */
final class TrashShares
{
    public function remove(int $workspace, Builder $entries): void
    {
        $shares = DB::table('fms_share_entries')->whereIn('entry_id', $entries)->select('share_id');
        $this->removeQuery($workspace, $shares);
    }

    public function removeLegacy(int $limit = 100): void
    {
        $trashedLinks = DB::table('fms_share_entries as se')->join('fms_entries as e', 'e.id', '=', 'se.entry_id')
            ->whereNotNull('e.trashed_at');
        $ids = DB::table('fms_shares')->whereExists((clone $trashedLinks)->selectRaw('1')
            ->whereColumn('se.share_id', 'fms_shares.id')->whereColumn('e.workspace_id', 'fms_shares.workspace_id'))
            ->orderBy('id')->limit(min(100, max(1, $limit)))->get(['id', 'workspace_id']);
        foreach ($ids->groupBy('workspace_id') as $workspace => $shares) {
            DB::transaction(function () use ($workspace, $shares, $trashedLinks): void {
                $locked = DB::table('fms_workspaces')->where('id', $workspace)->lockForUpdate()->first(['id']);
                if ($locked === null) {
                    return;
                }
                $current = (clone $trashedLinks)->where('e.workspace_id', $workspace)
                    ->whereIn('se.share_id', $shares->pluck('id'))->select('se.share_id');
                $this->removeQuery((int) $workspace, $current);
            }, 3);
        }
    }

    private function removeQuery(int $workspace, Builder $shares): void
    {
        // Preserve object receipts for asynchronous storage cleanup instead of cascading them away.
        DB::table('fms_archive_jobs')->where('workspace_id', $workspace)->whereIn('share_id', $shares)
            ->update([
                'share_id' => null,
                'expires_at' => now(),
                'state' => DB::raw("CASE WHEN state = 'processing' THEN state ELSE 'failed' END"),
            ]);
        DB::table('fms_shares')->where('workspace_id', $workspace)->whereIn('id', $shares)->delete();
    }
}
