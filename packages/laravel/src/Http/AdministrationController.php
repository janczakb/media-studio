<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Http;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use UseFlex\MediaStudio\Access\StudioPermissions;
use UseFlex\MediaStudio\Activity\GovernanceAudit;
use UseFlex\MediaStudio\Administration\Reports;
use UseFlex\MediaStudio\Identity\Principal;

final class AdministrationController extends AdministrationHttp
{
    public function capabilities(Request $request): JsonResponse
    {
        $this->authorize($request);

        return $this->json($this->permissions($request));
    }

    private function permissions(Request $request): array
    {
        $permissions = app(StudioPermissions::class);
        $actor = $request->user();

        return [
            'canViewActivity' => $permissions->allows($actor, 'administration.activity'),
            'canViewSecurity' => $permissions->allows($actor, 'administration.security'),
            'canRevokeAccess' => $permissions->allows($actor, 'administration.revoke'),
            'canCheckStorage' => $permissions->allows($actor, 'administration.storage'),
            'canManageLimits' => $permissions->allows($actor, 'administration.capacity'),
            'canExportAudit' => $permissions->allows($actor, 'administration.audit_export'),
            'canRetryRenditions' => $permissions->allows($actor, 'administration.processing'),
        ];
    }

    public function overview(Request $request): JsonResponse
    {
        $this->authorize($request);
        $snapshot = Reports::cached('overview', [30, 90], static function (): array {
            $files = DB::table('fms_entries')->where('kind', 'file')->whereNull('trashed_at')
                ->selectRaw('COUNT(*) AS total, COALESCE(SUM(CASE WHEN source_kind = ? THEN size_bytes ELSE 0 END), 0) AS managed_bytes', ['managed'])->first();
            $workspaces = DB::table('fms_workspaces')->selectRaw('COUNT(*) AS total, COUNT(DISTINCT tenant_key) AS tenants')->first();
            $jobs = DB::table('fms_renditions')->whereIn('state', ['queued', 'processing', 'failed'])
                ->selectRaw("state, COUNT(*) AS total, MIN(created_at) AS oldest_created")
                ->groupBy('state')->get()->keyBy('state');
            $now = now();
            $failedWorkspaces = DB::table('fms_renditions as r')->join('fms_entries as e', 'e.id', '=', 'r.entry_id')
                ->where('r.state', 'failed')->distinct()->count('e.workspace_id');
            $oldestQueued = $jobs->get('queued')?->oldest_created;
            $daily = DB::table('fms_activity')->whereBetween('created_at', [$now->copy()->subHours(24), $now])
                ->where('kind', 'file')->whereIn('event', ['uploaded', 'guest_uploaded'])->selectRaw('event, COUNT(*) AS total')
                ->groupBy('event')->pluck('total', 'event');

            return [
                'generatedAt' => $now->toIso8601String(),
                'workspaces' => (int) $workspaces->total,
                'tenants' => (int) $workspaces->tenants,
                'files' => (int) $files->total,
                'managedBytes' => (int) $files->managed_bytes,
                'activeLinks' => DB::table('fms_shares')->whereNull('revoked_at')
                    ->where(fn (Builder $query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', $now))->count(),
                'fileEvents24h' => (int) ($daily['uploaded'] ?? 0),
                'guestUploads24h' => (int) ($daily['guest_uploaded'] ?? 0),
                'failedWorkspaces' => $failedWorkspaces,
                'oldestQueuedAt' => $oldestQueued ? Carbon::parse($oldestQueued, 'UTC')->toIso8601String() : null,
                'jobs' => ['queued' => (int) ($jobs->get('queued')?->total ?? 0), 'processing' => (int) ($jobs->get('processing')?->total ?? 0), 'failed' => (int) ($jobs->get('failed')?->total ?? 0)],
            ];
        });

        return $this->json([
            ...$snapshot,
            ...$this->permissions($request),
            'configuration' => [
                'search' => (bool) config('media-studio.search.enabled'),
                'quarantine' => (bool) config('media-studio.upload.quarantine.scanner'),
                'activity' => (bool) config('media-studio.activity.enabled', true),
            ],
        ]);
    }

    public function workspaces(Request $request): JsonResponse
    {
        $this->authorize($request);
        $data = $request->validate([
            'search' => ['sometimes', 'string', 'max:120'],
            'tenant' => ['sometimes', 'string', 'max:191'],
            'owner' => ['sometimes', 'string', 'max:191'],
            'cursor' => ['sometimes', 'string', 'max:2048'],
        ]);

        $files = DB::table('fms_entries')->whereColumn('workspace_id', 'fms_workspaces.id')->where('kind', 'file')->whereNull('trashed_at');
        $query = DB::table('fms_workspaces')->select('id', 'public_id', 'name', 'kind', 'tenant_type', 'tenant_id', 'created_at')
            ->when(isset($data['search']), fn (Builder $q) => $q->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [strtr(mb_strtolower($data['search']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%']))
            ->when(isset($data['tenant']), fn (Builder $q) => $q->where('tenant_id', $data['tenant']))
            ->when(isset($data['owner']), fn (Builder $q) => $q->whereExists(fn (Builder $owners) => $owners->selectRaw('1')
                ->from('fms_memberships')->whereColumn('workspace_id', 'fms_workspaces.id')->where('role', 'owner')->where('principal_id', $data['owner'])))
            ->addSelect([
                'files' => (clone $files)->selectRaw('COUNT(*)'),
                'managed_bytes' => (clone $files)->where('source_kind', 'managed')->selectRaw('SUM(size_bytes)'),
                'owner_id' => DB::table('fms_memberships')->whereColumn('workspace_id', 'fms_workspaces.id')->where('role', 'owner')->orderBy('id')->limit(1)->select('principal_id'),
                'usages' => DB::table('fms_usages')->whereColumn('workspace_id', 'fms_workspaces.id')->selectRaw('COUNT(*)'),
                'active_links' => DB::table('fms_shares')->whereColumn('workspace_id', 'fms_workspaces.id')->whereNull('revoked_at')
                    ->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->selectRaw('COUNT(*)'),
                'limit_bytes' => DB::table('fms_admin_workspace_limits')->whereColumn('workspace_id', 'fms_workspaces.id')->select('limit_bytes'),
                'warning_percent' => DB::table('fms_admin_workspace_limits')->whereColumn('workspace_id', 'fms_workspaces.id')->select('warning_percent'),
                'running_uploads' => DB::table('fms_upload_sessions')->whereColumn('workspace_id', 'fms_workspaces.id')
                    ->whereIn('state', ['initializing', 'uploading', 'finalizing'])->where('expires_at', '>', now())->selectRaw('COUNT(*)'),
            ]);

        return $this->page($request, 'workspaces', $data, $query,
            ['id', 'public_id', 'name', 'kind', 'tenant_type', 'tenant_id', 'created_at'],
            static fn (object $row): array => [
                'id' => $row->public_id, 'name' => $row->name, 'kind' => $row->kind,
                'tenantType' => $row->tenant_type, 'tenantId' => $row->tenant_id,
                'ownerId' => $row->owner_id, 'files' => (int) $row->files, 'managedBytes' => (int) $row->managed_bytes, 'usages' => (int) $row->usages,
                'limitBytes' => $row->limit_bytes === null ? null : (int) $row->limit_bytes,
                'warningPercent' => $row->warning_percent === null ? null : (int) $row->warning_percent,
                'activeLinks' => (int) $row->active_links, 'runningUploads' => (int) $row->running_uploads,
                'occurredAt' => Carbon::parse($row->created_at, 'UTC')->toIso8601String(),
            ]);
    }

    public function setWorkspaceLimits(Request $request, string $workspace): JsonResponse
    {
        $this->authorize($request);
        $data = $request->validate([
            'limitMiB' => ['present', 'nullable', 'integer', 'min:1', 'max:100000000'],
            'warningPercent' => ['required_with:limitMiB', 'nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $actor = Principal::fromUser($request->user());
        $limit = isset($data['limitMiB']) ? (int) $data['limitMiB'] * 1048576 : null;
        $warning = $limit === null ? null : (int) $data['warningPercent'];
        DB::transaction(static function () use ($workspace, $limit, $warning, $actor): void {
            $scope = DB::table('fms_workspaces')->where('public_id', $workspace)->lockForUpdate()->first(['id', 'public_id']);
            abort_unless($scope, 404);
            $previous = DB::table('fms_admin_workspace_limits')->where('workspace_id', $scope->id)->first();
            if ($limit === null) {
                if (! $previous) {
                    return;
                }
                DB::table('fms_admin_workspace_limits')->where('workspace_id', $scope->id)->delete();
            } else {
                if ((int) ($previous->limit_bytes ?? 0) === $limit && (int) ($previous->warning_percent ?? 0) === $warning) {
                    return;
                }
                DB::table('fms_admin_workspace_limits')->upsert([[
                    'workspace_id' => $scope->id, 'limit_bytes' => $limit, 'warning_percent' => $warning,
                ]], ['workspace_id'], ['limit_bytes', 'warning_percent']);
            }
            app(GovernanceAudit::class)->record($scope, $actor, 'workspace.capacity_updated', 'workspace', $workspace, [
                'previousLimitBytes' => $previous?->limit_bytes, 'limitBytes' => $limit, 'warningPercent' => $warning,
            ]);
        }, 3);

        return $this->json(['limitBytes' => $limit, 'warningPercent' => $warning]);
    }

    public function checkStorage(Request $request, \UseFlex\MediaStudio\Administration\StorageCheck $checks): JsonResponse
    {
        $this->authorize($request);
        $data = $request->validate(['workspaceId' => ['required', 'ulid']]);
        $checks->enqueue($data['workspaceId']);
        Cache::store(config('media-studio.cache.store'))->forget(Reports::key('storage'));

        return $this->json(['accepted' => true]);
    }

    public function report(Request $request, string $report, Reports $reports): JsonResponse
    {
        $this->authorize($request);
        $data = Reports::cached($report, [30, 60], static fn () => match ($report) {
            'health' => $reports->health(app(\Illuminate\Database\Migrations\Migrator::class)),
            'storage' => $reports->storage(),
            'ai' => $reports->ai(),
        });

        return $this->json($data);
    }

    public function trends(Request $request, Reports $reports): JsonResponse
    {
        $this->authorize($request);
        $data = $request->validate(['days' => ['required', Rule::in(['24h', '7', '30'])]]);
        $days = $data['days'];
        $hourly = $days === '24h';
        $key = 'trends:'.$days.':'.now()->utc()->format($hourly ? 'Y-m-d-H' : 'Y-m-d');

        return $this->json(Reports::cached($key, [60, 300],
            fn () => $hourly ? $reports->hourlyTrends() : $reports->trends((int) $days)));
    }

    public function aiUsage(Request $request): JsonResponse
    {
        $this->authorize($request);
        $data = $request->validate([
            'days' => ['sometimes', Rule::in(['7', '30'])],
            'workspaceId' => ['sometimes', 'ulid'],
            'operation' => ['sometimes', Rule::in(['assistant', 'ocr', 'image_analysis', 'video_analysis'])],
            'cursor' => ['sometimes', 'string', 'max:2048'],
        ]);
        $day = now()->utc()->toDateString();
        $scope = DB::table('fms_admin_ai_daily as m')->join('fms_workspaces as w', 'w.id', '=', 'm.workspace_id')
            ->when(isset($data['workspaceId']), fn (Builder $q) => $q->where('w.public_id', $data['workspaceId']))
            ->when(isset($data['operation']), fn (Builder $q) => $q->where('m.operation', $data['operation']));
        $metrics = (clone $scope)->whereBetween('m.day', [
            now()->utc()->subDays(((int) ($data['days'] ?? 30)) - 1)->toDateString(),
            $day,
        ])->groupBy('w.public_id', 'w.name', 'm.operation', 'm.provider', 'm.model')
            ->selectRaw('MIN(m.id) AS id, w.public_id AS workspace_id, w.name AS workspace_name, m.operation, m.provider, m.model,
                SUM(m.started) AS started, SUM(m.completed) AS completed, SUM(m.failed) AS failed, SUM(m.elapsed_ms) AS elapsed,
                SUM(m.measured) AS measured, SUM(m.input_tokens) AS input_tokens, SUM(m.output_tokens) AS output_tokens');
        $today = $scope->where('m.day', $day)->groupBy('w.public_id', 'm.operation')
            ->selectRaw('w.public_id AS workspace_id, m.operation, SUM(m.started) AS consumed');
        $query = DB::query()->fromSub($metrics, 'metrics')->leftJoinSub($today, 'today', function ($join): void {
            $join->on('today.workspace_id', '=', 'metrics.workspace_id')->on('today.operation', '=', 'metrics.operation');
        })->select('metrics.*', 'today.consumed');

        return $this->page($request, 'ai:'.$day, $data, $query, ['metrics.*'], static function (object $row): array {
            $timed = (int) $row->completed + (int) $row->failed;

            $limits = config('media-studio.administration.ai_limits', []);
            $limit = $limits[$row->workspace_id][$row->operation] ?? $limits['default'][$row->operation] ?? null;
            $consumed = (int) ($row->consumed ?? 0);
            $warning = max(1, min(100, (int) config('media-studio.administration.ai_warning_percent', 80)));
            $rates = config('media-studio.administration.ai_prices', []);
            $rate = $rates[$row->provider][$row->model] ?? null;
            $estimate = null;
            if ($row->measured && is_array($rate) && preg_match('/^[A-Z]{3}$/D', $rate['currency'] ?? '')
                && is_numeric($rate['input_per_million'] ?? null) && is_numeric($rate['output_per_million'] ?? null)) {
                $input = (float) $rate['input_per_million'];
                $output = (float) $rate['output_per_million'];
                if (is_finite($input) && is_finite($output) && $input >= 0 && $output >= 0) {
                    $estimate = ['currency' => $rate['currency'], 'amount' => round(((int) $row->input_tokens * $input + (int) $row->output_tokens * $output) / 1000000, 6)];
                }
            }

            return [
                'id' => (string) $row->id, 'workspaceId' => $row->workspace_id, 'workspaceName' => $row->workspace_name,
                'operation' => $row->operation, 'provider' => $row->provider, 'model' => $row->model ?: null,
                'started' => (int) $row->started, 'completed' => (int) $row->completed, 'failed' => (int) $row->failed,
                'averageMs' => $timed ? (int) round((int) $row->elapsed / $timed) : null,
                'budget' => is_int($limit) && $limit >= 0 ? ['limit' => $limit, 'consumed' => $consumed,
                    'warning' => $limit === 0 || $consumed / $limit * 100 >= $warning] : null,
                'costEstimate' => $estimate, 'measured' => (int) $row->measured, 'inputTokens' => $row->measured ? (int) $row->input_tokens : null,
                'outputTokens' => $row->measured ? (int) $row->output_tokens : null,
            ];
        });
    }
}
