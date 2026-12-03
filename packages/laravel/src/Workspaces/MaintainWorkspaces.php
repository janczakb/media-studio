<?php

namespace UseFlex\MediaStudio\Workspaces;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class MaintainWorkspaces extends Command
{
    protected $signature = 'media-studio:workspaces:maintain';

    protected $description = 'Dispatch bounded resumable workspace retirement steps.';

    public function handle(WorkspaceRetirement $service): int
    {
        $now = now();
        $eligible = DB::table('fms_workspace_operations')->whereIn('state', ['queued', 'working'])
            ->where(fn ($query) => $query->whereNull('lease_until')->orWhere('lease_until', '<=', $now))
            ->where(fn ($query) => $query->whereNull('dispatched_at')->orWhere('dispatched_at', '<=', $now->copy()->subMinutes(5)))
            ->orderBy('updated_at')->orderBy('id')->limit(10)->pluck('id');
        foreach ($eligible as $id) {
            $service->dispatch($id);
        }

        return self::SUCCESS;
    }
}
