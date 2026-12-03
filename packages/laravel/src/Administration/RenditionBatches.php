<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Administration;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use UseFlex\MediaStudio\Access\StudioPermissions;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use UseFlex\MediaStudio\Access\WorkspaceAccess;
use UseFlex\MediaStudio\Activity\GovernanceAudit;
use UseFlex\MediaStudio\Identity\Principal;
use UseFlex\MediaStudio\Identity\TenantIdentity;
use UseFlex\MediaStudio\Processing\RenditionPlanner;
use UseFlex\MediaStudio\Processing\ThumbnailProcessor;

final class RenditionBatches
{
    public function __construct(private WorkspaceAccess $access, private ThumbnailProcessor $processor) {}

    public function preview(Principal $actor, string $workspaceId, int $limit): array
    {
        $workspace = $this->resolve($actor, $workspaceId);
        $items = $this->eligible($workspace, $actor, $limit);
        $sample = array_map(static fn (object $entry): array => ['name' => $entry->name, 'id' => $entry->public_id], array_slice($items, 0, 5));

        return ['workspace' => $workspace->name, 'eligible' => count($items), 'sample' => $sample,
            'fingerprint' => $this->fingerprint($items)];
    }

    public function create(Principal $actor, string $workspaceId, int $limit, string $fingerprint, string $requestId): array
    {
        return DB::transaction(function () use ($actor, $workspaceId, $limit, $fingerprint, $requestId): array {
            $workspace = $this->resolve($actor, $workspaceId, lock: true);
            $previous = DB::table('fms_admin_rendition_batches')->where('workspace_id', $workspace->id)->where('request_id', $requestId)
                ->first();
            if ($previous) {
                abort_unless($previous->actor_type === $actor->type && $previous->actor_id === $actor->id, 409);
                abort_unless(hash_equals(hash('sha256', json_encode(json_decode($previous->entries, true, flags: JSON_THROW_ON_ERROR), JSON_THROW_ON_ERROR)), $fingerprint), 409, 'This request identifier already belongs to a different batch.');

                return self::card($previous);
            }
            abort_if(DB::table('fms_admin_rendition_batches')->where('workspace_id', $workspace->id)
                ->where('state', 'running')->exists(), 409, 'This workspace already has a running regeneration.');
            $items = $this->eligible($workspace, $actor, $limit);
            abort_unless($items && hash_equals($this->fingerprint($items), $fingerprint), 409, 'The candidate set changed. Preview the operation again.');
            $row = [
                'id' => (string) Str::ulid(), 'workspace_id' => $workspace->id, 'request_id' => $requestId,
                'actor_type' => $actor->type, 'actor_id' => $actor->id, 'state' => 'running',
                'entries' => json_encode(array_map(static fn (object $entry): array => [$entry->id, $entry->current_version_id], $items), JSON_THROW_ON_ERROR),
                'wave' => '[]', 'processed' => 0, 'completed' => 0, 'failed' => 0, 'skipped' => 0,
                'created_at' => now(), 'updated_at' => now(),
            ];
            DB::table('fms_admin_rendition_batches')->insert($row);
            app(GovernanceAudit::class)->record($workspace, $actor, 'rendition.batch_started', 'batch', $row['id'], ['entries' => count($items)]);

            return self::card((object) $row);
        }, 3);
    }

    public function advance(): void
    {
        $batches = DB::table('fms_admin_rendition_batches as b')->join('fms_workspaces as w', 'w.id', '=', 'b.workspace_id')
            ->where('b.state', 'running')->orderBy('b.updated_at')->orderBy('b.id')->limit(4)
            ->get(['b.id', 'b.actor_type', 'b.actor_id', 'w.public_id']);
        foreach ($batches as $batch) {
            try {
                $this->advanceBatch($batch);
            } catch (HttpExceptionInterface $error) {
                if (! in_array($error->getStatusCode(), [403, 404, 409], true)) {
                    throw $error;
                }
                DB::table('fms_admin_rendition_batches')->where('id', $batch->id)->where('state', 'running')
                    ->update(['state' => 'blocked', 'updated_at' => now()]);
            }
        }
    }

    private function advanceBatch(object $batch): void
    {
        DB::transaction(function () use ($batch): void {
            $actor = new Principal($batch->actor_type, $batch->actor_id);
            $workspace = $this->resolve($actor, $batch->public_id, lock: true);
            $row = DB::table('fms_admin_rendition_batches')->where('id', $batch->id)->where('state', 'running')->lockForUpdate()->first();
            if (! $row) {
                return;
            }
            $entries = json_decode($row->entries, true, flags: JSON_THROW_ON_ERROR);
            $wave = json_decode($row->wave, true, flags: JSON_THROW_ON_ERROR);
            if ($wave !== []) {
                $states = DB::table('fms_renditions')->whereIn('version_id', $wave)->where('owned', true)->get(['version_id', 'state'])->groupBy('version_id');
                foreach ($wave as $version) {
                    $rows = $states->get($version, collect());
                    if ($rows->contains(static fn (object $item): bool => in_array($item->state, ['queued', 'processing'], true))) {
                        DB::table('fms_admin_rendition_batches')->where('id', $row->id)->update(['updated_at' => now()]);

                        return;
                    }
                    if (! $rows->contains('state', 'ready') || $rows->contains('state', 'failed')) {
                        $row->failed++;
                    } else {
                        $row->completed++;
                    }
                }
            }
            $next = [];
            foreach (array_slice($entries, $row->processed, 4) as [$id, $version]) {
                $row->processed++;
                $entry = DB::table('fms_entries')->where('id', $id)->where('workspace_id', $workspace->id)
                    ->where('source_kind', 'managed')->where('current_version_id', $version)->whereNull('trashed_at')->first();
                if ($entry && $this->processor->schedule($workspace, $entry, $actor, replace: 'keep') > 0) {
                    $next[] = $version;
                } else {
                    $row->skipped++;
                }
            }
            DB::table('fms_admin_rendition_batches')->where('id', $row->id)->update([
                'state' => $next === [] && $row->processed >= count($entries) ? 'complete' : 'running',
                'wave' => json_encode($next, JSON_THROW_ON_ERROR), 'processed' => $row->processed, 'completed' => $row->completed,
                'failed' => $row->failed, 'skipped' => $row->skipped, 'updated_at' => now(),
            ]);
        }, 3);
    }

    private function resolve(Principal $actor, string $workspaceId, bool $lock = false): object
    {
        $permissions = app(StudioPermissions::class);
        $user = $permissions->actor($actor);
        $permissions->authorize($user, 'administration.view');
        $permissions->authorize($user, 'administration.processing');
        $gate = config('media-studio.administration.host_gate');
        if ($gate !== null || config('media-studio.tenancy.resolver') !== null) {
            abort_unless(is_string($gate) && $gate !== '' && Gate::forUser($user)->allows($gate), 403);
        }
        $identity = DB::table('fms_workspaces')->where('public_id', $workspaceId)->first(['tenant_type', 'tenant_id', 'tenant_key']);
        abort_unless($identity, 404);

        return $this->access->resolveForWorker($actor, $workspaceId, TenantIdentity::fromWorkspace($identity), write: true, lock: $lock, operation: 'files.optimize');
    }

    private function eligible(object $workspace, Principal $actor, int $limit): array
    {
        $planner = app(RenditionPlanner::class);

        return DB::table('fms_entries')->where('workspace_id', $workspace->id)->where('source_kind', 'managed')
            ->where('kind', 'file')->whereNotNull('current_version_id')->whereNull('trashed_at')->orderBy('id')->limit($limit)->get()
            ->filter(fn (object $row): bool => $planner->recipes($workspace, $row, $actor) !== [])
            ->values()->all();
    }

    private function fingerprint(array $items): string
    {
        return hash('sha256', json_encode(array_map(static fn (object $entry): array => [$entry->id, $entry->current_version_id], $items), JSON_THROW_ON_ERROR));
    }

    public static function card(object $row): array
    {
        return ['id' => $row->id, 'state' => $row->state, 'total' => count(json_decode($row->entries, true, flags: JSON_THROW_ON_ERROR)),
            'processed' => (int) $row->processed, 'completed' => (int) $row->completed, 'failed' => (int) $row->failed, 'skipped' => (int) $row->skipped];
    }
}
