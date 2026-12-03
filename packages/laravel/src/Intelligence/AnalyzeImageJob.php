<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Intelligence;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;
use UseFlex\MediaStudio\Identity\Principal;
use UseFlex\MediaStudio\Identity\TenantIdentity;

final class AnalyzeImageJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1; // No automatic repeat of potentially billable ambiguous requests.

    public int $timeout = 570;

    public function __construct(public string $workspace, public string $entry, public string $version, public string $actorType, public string $actorId, public ?string $tenantType, public ?string $tenantId) {}

    public function handle(AnalyzeImage $analyzer): void
    {
        if (DB::table('fms_analysis_jobs')->where('version_id', $this->version)->where('state', 'queued')->update(['state' => 'running', 'updated_at' => now()]) !== 1) {
            return;
        }
        try {
            $kind = DB::table('fms_entries')->where('public_id', $this->entry)
                ->where('current_version_id', $this->version)->whereNull('trashed_at')->value('media_type');
            $state = match ($kind) {
                'image' => $analyzer->run(new Principal($this->actorType, $this->actorId), $this->workspace, $this->entry, $this->tenant()),
                'video' => app(AnalyzeVideo::class)->run(new Principal($this->actorType, $this->actorId), $this->workspace, $this->entry, $this->tenant()),
                default => 'obsolete',
            };
            DB::table('fms_analysis_jobs')->where('version_id', $this->version)->where('state', 'running')->update(['state' => $state, 'updated_at' => now()]);
        } catch (\Throwable) {
            DB::table('fms_analysis_jobs')->where('version_id', $this->version)->where('state', 'running')->update(['state' => 'failed', 'updated_at' => now()]);
        }
    }

    private function tenant(): ?TenantIdentity
    {
        return $this->tenantType === null ? null : new TenantIdentity($this->tenantType, $this->tenantId);
    }

    public function failed(?\Throwable $error): void
    {
        DB::table('fms_analysis_jobs')->where('version_id', $this->version)->whereIn('state', ['queued', 'running'])->update(['state' => 'failed', 'updated_at' => now()]);
    }
}
