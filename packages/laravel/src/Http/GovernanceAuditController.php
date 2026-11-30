<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use UseFlex\MediaStudio\Access\StudioPermissions;
use UseFlex\MediaStudio\Access\WorkspaceAccess;
use UseFlex\MediaStudio\Activity\GovernanceAudit;
use UseFlex\MediaStudio\Activity\ScopedCursor;
use UseFlex\MediaStudio\Identity\Principal;

final class GovernanceAuditController
{
    public function index(Request $request, string $workspace, WorkspaceAccess $access): JsonResponse
    {
        $actor = $request->user();
        $principal = Principal::fromUser($actor);
        $resolved = $access->resolve($principal, $workspace);
        abort_unless(in_array($resolved->role, ['owner', 'admin'], true), 403);
        app(StudioPermissions::class)->authorize($actor, 'audit.view', $resolved);
        $data = $request->validate([
            'operation' => ['sometimes', Rule::in(GovernanceAudit::EVENTS)],
            'cursor' => ['sometimes', 'string', 'max:2048'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $operation = $data['operation'] ?? null;
        $scope = new ScopedCursor(implode(':', ['governance-audit', $workspace, $principal->key(), $operation ?? 'all']));
        $page = DB::table('fms_governance_audit')->where('workspace_public_id', $workspace)
            ->when($operation !== null, fn ($query) => $query->where('operation', $operation))
            ->orderByDesc('id')->cursorPaginate($data['limit'] ?? 50, ['*'], 'cursor', $scope->decode($data['cursor'] ?? null));

        return response()->json([
            'items' => array_map(static fn (object $event): array => [
                'id' => (string) $event->id,
                'operation' => $event->operation,
                'actor' => ['type' => $event->actor_type, 'id' => $event->actor_id],
                'subject' => ['type' => $event->subject_type, 'id' => $event->subject_id],
                'changes' => json_decode($event->changes, true, 8, JSON_THROW_ON_ERROR),
                'occurredAt' => Carbon::parse($event->occurred_at, 'UTC')->toIso8601String(),
            ], $page->items()),
            'nextCursor' => $scope->encode($page->nextCursor()),
            'previousCursor' => $scope->encode($page->previousCursor()),
            'hasMore' => $page->hasMorePages(),
        ])->header('Cache-Control', 'private, no-store');
    }
}
