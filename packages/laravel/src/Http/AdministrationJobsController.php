<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Http;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use UseFlex\MediaStudio\Access\WorkspaceAccess;
use UseFlex\MediaStudio\Activity\GovernanceAudit;
use UseFlex\MediaStudio\Identity\Principal;
use UseFlex\MediaStudio\Identity\TenantIdentity;
use UseFlex\MediaStudio\Processing\ThumbnailProcessor;
use UseFlex\MediaStudio\Renditions\Renditions;

final class AdministrationJobsController extends AdministrationHttp
{
    public function jobs(Request $request): JsonResponse
    {
        $this->authorize($request);
        $data = $request->validate([
            'state' => ['required', Rule::in(['queued', 'processing', 'failed', 'completed'])],
            'kind' => ['sometimes', Rule::in(['renditions', 'extraction'])],
            'workspaceId' => ['sometimes', 'ulid'],
            'failure' => ['sometimes', 'string', 'max:80'],
            'cursor' => ['sometimes', 'string', 'max:2048'],
        ]);
        $extraction = ($data['kind'] ?? 'renditions') === 'extraction';
        if ($extraction && ! Schema::hasTable('fms_content_jobs')) {
            return $this->json(['items' => [], 'nextCursor' => null, 'previousCursor' => null, 'hasMore' => false]);
        }
        $states = $extraction ? match ($data['state']) {
            'queued' => ['queued'],
            'processing' => ['running'],
            'failed' => ['failed', 'dispatch_failed'],
            'completed' => ['ready', 'skipped_size', 'partial', 'no_text', 'unsupported', 'obsolete'],
        } : [$data['state'] === 'completed' ? 'ready' : $data['state']];
        $order = $extraction ? 'version_id' : 'id';
        $query = DB::table($extraction ? 'fms_content_jobs as j' : 'fms_renditions as j')
            ->join('fms_entries as e', 'e.id', '=', 'j.entry_id')->join('fms_workspaces as w', 'w.id', '=', 'e.workspace_id')
            ->select("j.$order", 'j.state', 'j.updated_at', 'j.created_at', 'e.name as entry_name', 'w.name as workspace_name', 'w.public_id as workspace_id')
            ->whereIn('j.state', $states)->when(isset($data['workspaceId']), fn (Builder $q) => $q->where('w.public_id', $data['workspaceId']));
        if (! $extraction) {
            $query->addSelect('j.preset', 'j.failure_code', 'j.lease_expires_at', 'j.attempts')
                ->when(isset($data['failure']), fn (Builder $q) => $q->where('j.failure_code', $data['failure']));
        } elseif (isset($data['failure'])) {
            $query->where('j.state', $data['failure']);
        }

        return $this->page($request, 'jobs', $data, $query, ["j.$order"], static fn (object $row): array => [
            'id' => (string) $row->{$order}, 'preset' => $row->preset ?? null, 'state' => $data['state'],
            'failureCode' => $row->failure_code ?? ($extraction && $data['state'] === 'failed' ? $row->state : null),
            'leaseExpired' => isset($row->lease_expires_at) && Carbon::parse($row->lease_expires_at)->isPast(),
            'attempts' => isset($row->attempts) ? (int) $row->attempts : null,
            'entryName' => $row->entry_name,
            'workspaceName' => $row->workspace_name,
            'workspaceId' => $row->workspace_id,
            'createdAt' => Carbon::parse($row->created_at, 'UTC')->toIso8601String(),
            'occurredAt' => Carbon::parse($row->updated_at, 'UTC')->toIso8601String(),
        ], "j.$order");
    }

    public function jobDetails(Request $request, string $kind, string $job): JsonResponse
    {
        $this->authorize($request);
        $extraction = $kind === 'extraction';
        if ($extraction) {
            abort_unless(\Illuminate\Support\Str::isUlid($job) && Schema::hasTable('fms_content_jobs'), 404);
        } else {
            abort_unless(preg_match('/^[1-9][0-9]{0,17}$/D', $job), 404);
        }
        $order = $extraction ? 'version_id' : 'id';
        $query = DB::table($extraction ? 'fms_content_jobs as j' : 'fms_renditions as j')
            ->join('fms_entries as e', 'e.id', '=', 'j.entry_id')->join('fms_workspaces as w', 'w.id', '=', 'e.workspace_id')
            ->where("j.$order", $job)
            ->select("j.$order", 'j.state', 'j.updated_at', 'j.created_at', 'e.name as entry_name', 'w.name as workspace_name', 'w.public_id as workspace_id');
        if (! $extraction) {
            $query->addSelect('j.preset', 'j.failure_code', 'j.attempts', 'j.lease_expires_at');
        }
        $row = $query->first();
        abort_unless($row, 404);
        $state = match ($row->state) {
            'queued' => 'queued',
            'running', 'processing' => 'processing',
            'failed', 'dispatch_failed' => 'failed',
            default => 'completed',
        };
        $history = DB::table('fms_governance_audit')->where('workspace_public_id', $row->workspace_id)
            ->where('operation', $extraction ? 'extraction.requeued' : 'rendition.requeued')->where('subject_id', $job)
            ->orderByDesc('id')->limit(12)->get(['id', 'occurred_at', 'changes'])->map(static function (object $event): array {
                $changes = json_decode($event->changes, true, flags: JSON_THROW_ON_ERROR);

                return ['id' => (string) $event->id, 'occurredAt' => Carbon::parse($event->occurred_at, 'UTC')->toIso8601String(),
                    'failureCode' => $changes['failureCode'] ?? null];
            });

        return $this->json([
            'id' => (string) $row->{$order}, 'preset' => $row->preset ?? null, 'state' => $state, 'nativeState' => $row->state,
            'failureCode' => $row->failure_code ?? ($extraction && $state === 'failed' ? $row->state : null),
            'attempts' => isset($row->attempts) ? (int) $row->attempts : null,
            'leaseExpired' => isset($row->lease_expires_at) && Carbon::parse($row->lease_expires_at)->isPast(),
            'entryName' => $row->entry_name, 'workspaceName' => $row->workspace_name, 'workspaceId' => $row->workspace_id,
            'createdAt' => Carbon::parse($row->created_at, 'UTC')->toIso8601String(),
            'occurredAt' => Carbon::parse($row->updated_at, 'UTC')->toIso8601String(), 'history' => $history->all(),
        ]);
    }

    public function retryRendition(Request $request, int $job): JsonResponse
    {
        $this->authorize($request);
        $rendition = DB::table('fms_renditions as r')->join('fms_entries as e', 'e.id', '=', 'r.entry_id')
            ->join('fms_workspaces as w', 'w.id', '=', 'e.workspace_id')->where('r.id', $job)
            ->first(['r.principal_type', 'r.principal_id', 'r.version_id', 'w.public_id', 'w.tenant_key', 'w.tenant_type', 'w.tenant_id']);
        abort_unless($rendition && $rendition->principal_type && $rendition->principal_id, 409, 'This conversion has no processing identity.');
        $tenant = TenantIdentity::fromWorkspace($rendition);
        $principal = new Principal($rendition->principal_type, $rendition->principal_id);
        DB::transaction(function () use ($request, $job, $rendition, $tenant, $principal): void {
            $workspace = app(WorkspaceAccess::class)->resolveForWorker(
                $principal, $rendition->public_id, $tenant, write: true, lock: true, operation: 'files.process',
            );
            $row = DB::table('fms_renditions')->where('id', $job)->where('version_id', $rendition->version_id)->where('owned', true)
                ->whereNotNull('recipe')->lockForUpdate()->first();
            abort_unless($row && $row->principal_type === $principal->type && $row->principal_id === $principal->id, 409);
            if ($row->state === 'queued') {
                return;
            }
            abort_unless($row->state === 'failed' || ($row->state === 'processing' && $row->lease_expires_at !== null && Carbon::parse($row->lease_expires_at)->isPast()), 409);
            abort_unless(DB::table('fms_entries')->where('id', $row->entry_id)->where('workspace_id', $workspace->id)
                ->where('current_version_id', $row->version_id)->whereNull('trashed_at')->exists(), 409, 'The version is no longer current.');
            DB::table('fms_renditions')->where('id', $job)->update([
                'state' => 'queued', 'failure_code' => null, 'attempts' => 0, 'dispatch_attempts' => 0,
                'lease_expires_at' => null, 'lease_token' => null, 'last_dispatched_at' => null, 'updated_at' => now(),
            ]);
            if ($row->object_key === null) {
                app(Renditions::class)->project($row->entry_id, $row->version_id, $row->preset, 'queued');
            }
            app(GovernanceAudit::class)->record($workspace, Principal::fromUser($request->user()), 'rendition.requeued', 'rendition', (string) $job, ['failureCode' => $row->failure_code]);
            DB::afterCommit(static fn () => app(ThumbnailProcessor::class)->dispatch($workspace->public_id, $row->version_id, $principal, $tenant));
        }, 3);

        return $this->json(['accepted' => true]);
    }

    public function retryExtraction(Request $request, string $version): JsonResponse
    {
        $this->authorize($request);
        abort_unless(config('media-studio.search.content.enabled') === true && Schema::hasTable('fms_content_jobs'), 404);
        $connection = config('media-studio.search.content.connection') ?? config('queue.default');
        abort_if(in_array(config('queue.connections.'.$connection.'.driver'), [null, 'sync', 'null'], true), 409, 'Extraction requires an asynchronous queue.');
        $original = DB::table('fms_content_jobs as j')->join('fms_entries as e', 'e.id', '=', 'j.entry_id')
            ->join('fms_workspaces as w', 'w.id', '=', 'e.workspace_id')->where('j.version_id', $version)
            ->first(['w.id', 'w.public_id', 'w.tenant_key', 'w.tenant_type', 'w.tenant_id']);
        abort_unless($original, 404);
        $actor = Principal::fromUser($request->user());
        $tenant = TenantIdentity::fromWorkspace($original);
        DB::transaction(function () use ($version, $connection, $original, $actor, $tenant): void {
            $workspace = app(WorkspaceAccess::class)->resolveForWorker($actor, $original->public_id, $tenant, write: true, lock: true, operation: 'files.process');
            $job = DB::table('fms_content_jobs')->where('version_id', $version)->lockForUpdate()->first();
            abort_unless($job, 409);
            $entry = DB::table('fms_entries')->where('id', $job->entry_id)->where('workspace_id', $workspace->id)
                ->where('source_kind', 'managed')->where('current_version_id', $version)->whereNull('trashed_at')->lockForUpdate()->first();
            abort_unless($entry, 409, 'The version is no longer current.');
            if (in_array($job->state, ['queued', 'running'], true)) {
                return;
            }
            abort_unless(in_array($job->state, ['failed', 'dispatch_failed'], true), 409);
            $maximum = max(1, min(10000, (int) config('media-studio.search.content.max_pending_per_workspace', 100)));
            abort_if(app(\UseFlex\MediaStudio\Search\ContentAdmission::class)->atCapacity((int) $workspace->id, $maximum),
                409, 'The workspace extraction queue is full.');
            DB::table('fms_content_jobs')->where('version_id', $version)->update(['state' => 'queued', 'updated_at' => now()]);
            app(GovernanceAudit::class)->record($workspace, $actor, 'extraction.requeued', 'version', $version, ['failureCode' => $job->state]);
            $retry = new \UseFlex\MediaStudio\Search\ExtractContentJob($workspace->public_id, $entry->public_id, $version, $actor->type, $actor->id, $tenant?->type, $tenant?->id);
            $retry->onConnection($connection)->onQueue(config('media-studio.search.content.queue', 'media-content'));
            DB::afterCommit(static function () use ($retry, $version): void {
                try {
                    app(\Illuminate\Contracts\Bus\Dispatcher::class)->dispatch($retry);
                } catch (\Throwable $failure) {
                    DB::table('fms_content_jobs')->where('version_id', $version)->where('state', 'queued')
                        ->update(['state' => 'dispatch_failed', 'updated_at' => now()]);
                    report($failure);
                }
            });
        }, 3);

        return $this->json(['accepted' => true]);
    }

    public function previewBatch(Request $request, \UseFlex\MediaStudio\Administration\RenditionBatches $batches): JsonResponse
    {
        $this->authorize($request);
        $data = $request->validate(['workspaceId' => ['required', 'ulid'], 'limit' => ['required', 'integer', 'min:1', 'max:100']]);

        return $this->json($batches->preview(Principal::fromUser($request->user()), $data['workspaceId'], (int) $data['limit']));
    }

    public function createBatch(Request $request, \UseFlex\MediaStudio\Administration\RenditionBatches $batches): JsonResponse
    {
        $this->authorize($request);
        $data = $request->validate([
            'workspaceId' => ['required', 'ulid'], 'limit' => ['required', 'integer', 'min:1', 'max:100'],
            'fingerprint' => ['required', 'string', 'size:64'], 'requestId' => ['required', 'uuid'],
        ]);

        return $this->json($batches->create(Principal::fromUser($request->user()), $data['workspaceId'], (int) $data['limit'], $data['fingerprint'], $data['requestId']));
    }

    public function batches(Request $request): JsonResponse
    {
        $this->authorize($request);
        $actor = Principal::fromUser($request->user());
        $rows = DB::table('fms_admin_rendition_batches')->where('actor_type', $actor->type)->where('actor_id', $actor->id)
            ->orderByDesc('id')->limit(10)->get()->map(\UseFlex\MediaStudio\Administration\RenditionBatches::card(...));

        return $this->json($rows->all());
    }
}
