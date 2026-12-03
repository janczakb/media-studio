<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Administration;

use Illuminate\Support\Facades\DB;

final class WorkspaceCapacity
{
    /** Call under the same workspace lock that serializes publication. */
    public function assertCanPublish(object $workspace, int $delta): void
    {
        abort_unless($this->allowsPublication($workspace, $delta), 422, 'The managed upload limit for this workspace would be exceeded.');
    }

    /** The caller must hold the workspace publication lock. */
    public function allowsPublication(object $workspace, int $delta): bool
    {
        if ($delta <= 0 || config('media-studio.administration.enabled') !== true) {
            return true;
        }
        $connection = DB::connection();
        // InnoDB can retain a read snapshot taken before the workspace lock was
        // acquired, for example when resolving a guest share inside a transaction.
        $currentRead = in_array($connection->getDriverName(), ['mysql', 'mariadb'], true);
        $limits = $connection->table('fms_admin_workspace_limits')->where('workspace_id', $workspace->id);
        $limit = ($currentRead ? $limits->lockForUpdate() : $limits)->value('limit_bytes');
        if ($limit === null) {
            return true;
        }
        if ($delta > (int) $limit) {
            return false;
        }
        $entries = $connection->table('fms_entries')->where('workspace_id', $workspace->id)
            ->where('kind', 'file')->where('source_kind', 'managed')->whereNull('trashed_at');
        $used = (int) ($currentRead ? $entries->lockForUpdate() : $entries)->sum('size_bytes');

        return $delta <= (int) $limit - $used;
    }
}
