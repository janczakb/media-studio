<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Http;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use UseFlex\MediaStudio\Access\StudioPermissions;

final class AdministrationAuditController extends AdministrationHttp
{
    private const EXPORT_LIMIT = 1000;

    public function activity(Request $request): JsonResponse
    {
        $data = $this->filters($request);

        return $this->page($request, 'activity', $data,
            fn (?Cursor $cursor): Builder => $this->activityQuery($data, self::PAGE_SIZE + 1, $cursor),
            ['*'], self::event(...), ['occurred_at', 'stream', 'id']);
    }

    public function exportActivity(Request $request): JsonResponse
    {
        app(StudioPermissions::class)->authorize($request->user(), 'administration.activity');
        $rows = $this->activityQuery($this->filters($request), self::EXPORT_LIMIT + 1)
            ->orderByDesc('occurred_at')->orderByDesc('stream')->orderByDesc('id')->limit(self::EXPORT_LIMIT + 1)->get();

        return $this->json([
            'items' => $rows->take(self::EXPORT_LIMIT)->map(self::event(...))->values()->all(),
            'truncated' => $rows->count() > self::EXPORT_LIMIT,
        ]);
    }

    public function activityDetails(Request $request, string $event): JsonResponse
    {
        $this->authorize($request);
        app(StudioPermissions::class)->authorize($request->user(), 'administration.activity');
        $row = DB::table('fms_governance_audit')->where('id', $event)->first(['subject_type', 'subject_id', 'operation', 'changes']);
        abort_unless($row, 404);
        $knownFields = match ($row->operation) {
            'access.revoked' => ['reason'],
            'workspace.capacity_updated' => ['previousLimitBytes', 'limitBytes', 'warningPercent'],
            'rendition.batch_started' => ['entries'],
            'member.role_changed' => ['from', 'to'],
            default => [],
        };
        $changes = json_decode($row->changes, true, flags: JSON_THROW_ON_ERROR);

        return $this->json(['subjectType' => $row->subject_type, 'subjectId' => $row->subject_id,
            'changes' => (object) array_intersect_key($changes, array_flip($knownFields))]);
    }

    private function filters(Request $request): array
    {
        $this->authorize($request);
        return $request->validate([
            'stream' => ['required', Rule::in(['all', 'governance', 'files'])],
            'workspaceId' => ['sometimes', 'ulid'],
            'actorId' => ['sometimes', 'string', 'max:191'],
            'operation' => ['sometimes', 'string', 'max:100'],
            'after' => ['sometimes', 'date_format:Y-m-d'],
            'before' => ['sometimes', 'date_format:Y-m-d', ...($request->filled('after') ? ['after_or_equal:after'] : [])],
            'actorType' => ['sometimes', 'string', 'max:80'],
            'cursor' => ['sometimes', 'string', 'max:2048'],
        ]);
    }

    private function activityQuery(array $filters, int $limit, ?Cursor $cursor = null): Builder
    {
        $stream = fn (string $name): Builder => DB::query()->fromSub(
            $this->activityStream($filters, $name, $limit, $cursor),
            $name.'_page',
        );
        $query = $filters['stream'] === 'all'
            ? $stream('governance')->unionAll($stream('files'))
            : $stream($filters['stream']);

        return DB::query()->fromSub($query, 'recent_activity');
    }

    private function activityStream(array $data, string $stream, int $limit, ?Cursor $cursor): Builder
    {
        $governance = $stream === 'governance';
        $query = DB::table($governance ? 'fms_governance_audit' : 'fms_activity');
        if (isset($data['workspaceId'])) {
            $workspace = $data['workspaceId'];
            if ($governance) {
                $query->where('workspace_public_id', $workspace);
            } else {
                $query->whereIn('workspace_id', DB::table('fms_workspaces')->where('public_id', $workspace)->select('id'));
            }
        }
        if (isset($data['actorId'])) {
            $query->where('actor_id', $data['actorId']);
        }
        $timestamp = $governance ? 'occurred_at' : 'created_at';
        $query->when(isset($data['operation']), fn (Builder $q) => $q->where($governance ? 'operation' : 'event', $data['operation']))
            ->when(isset($data['actorType']), fn (Builder $q) => $q->where('actor_type', $data['actorType']))
            ->when(isset($data['after']), fn (Builder $q) => $q->where($timestamp, '>=', Carbon::parse($data['after'], 'UTC')))
            ->when(isset($data['before']), fn (Builder $q) => $q->where($timestamp, '<', Carbon::parse($data['before'], 'UTC')->addDay()));
        $query->select('id', 'actor_type', 'actor_id', $governance ? 'operation' : 'event as operation',
            $governance ? 'occurred_at' : 'created_at as occurred_at');
        if ($governance) {
            $query->addSelect('workspace_public_id');
        } else {
            $query->addSelect(['workspace_public_id' => DB::table('fms_workspaces')->whereColumn('id', 'fms_activity.workspace_id')->select('public_id')]);
        }

        // The global page can only contain the first page-sized slice of either source.
        $previous = $cursor?->pointsToPreviousItems() ?? false;
        $order = $previous ? 'asc' : 'desc';
        if ($cursor !== null) {
            $comparison = $previous ? '>' : '<';
            $time = $cursor->parameter('occurred_at');
            $anchorStream = $cursor->parameter('stream');
            $streamOrder = strcmp($stream, $anchorStream);
            if ($streamOrder === 0) {
                $query->where(fn (Builder $after) => $after->where($timestamp, $comparison, $time)
                    ->orWhere(fn (Builder $tie) => $tie->where($timestamp, $time)->where('id', $comparison, $cursor->parameter('id'))));
            } else {
                $includesTie = $previous ? $streamOrder > 0 : $streamOrder < 0;
                $query->where($timestamp, $includesTie ? $comparison.'=' : $comparison, $time);
            }
        }

        return $query->selectRaw('? AS stream', [$stream])->orderBy($timestamp, $order)->orderBy('id', $order)->limit($limit);
    }

    private static function event(object $row): array
    {
        return [
            'id' => (string) $row->id, 'workspaceId' => $row->workspace_public_id,
            'stream' => $row->stream, 'operation' => $row->operation, 'actorType' => $row->actor_type, 'actorId' => $row->actor_id,
            'occurredAt' => Carbon::parse($row->occurred_at, 'UTC')->toIso8601String(),
        ];
    }
}
