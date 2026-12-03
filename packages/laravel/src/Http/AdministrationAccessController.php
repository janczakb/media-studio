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
use UseFlex\MediaStudio\Access\StudioPermissions;
use UseFlex\MediaStudio\Activity\GovernanceAudit;
use UseFlex\MediaStudio\Identity\Principal;

final class AdministrationAccessController extends AdministrationHttp
{
    public function access(Request $request): JsonResponse
    {
        $this->authorize($request);
        $data = $request->validate([
            'kind' => ['required', Rule::in(['links', 'tokens', 'devices'])],
            'owner' => ['sometimes', 'string', 'max:191'],
            'expiring' => ['sometimes', 'boolean'],
            'usedWithin' => ['sometimes', Rule::in(['7', '30'])],
            'workspaceId' => ['sometimes', 'ulid'],
            'status' => ['sometimes', Rule::in(['active', 'expired', 'revoked'])],
            'scope' => ['sometimes', Rule::in(['upload', 'download', 'comment', 'write', 'read'])],
            'cursor' => ['sometimes', 'string', 'max:2048'],
        ]);
        [$table, $publicKey, $owner, $name] = $this->accessSource($data['kind']);
        $query = DB::table($table);
        $now = now();
        match ($data['status'] ?? 'active') {
            'revoked' => $query->whereNotNull('revoked_at'),
            'expired' => $query->whereNull('revoked_at')->where('expires_at', '<=', $now),
            default => $query->whereNull('revoked_at')
                ->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $now)),
        };
        $query->when(isset($data['owner']), fn (Builder $q) => $q->where($owner, $data['owner']))
            ->when(isset($data['workspaceId']), fn (Builder $q) => $q->whereIn('workspace_id', DB::table('fms_workspaces')->where('public_id', $data['workspaceId'])->select('id')))
            ->when($request->boolean('expiring'), fn (Builder $q) => $q->whereBetween('expires_at', [$now, $now->copy()->addDays(7)]));
        if (isset($data['scope'])) {
            match ([$data['kind'], $data['scope']]) {
                ['links', 'upload'] => $query->where('allow_upload', true),
                ['links', 'download'] => $query->where('allow_download', true),
                ['links', 'comment'] => $query->where('recipient_permission', 'comment'),
                ['tokens', 'write'] => $query->where('can_write', true),
                ['tokens', 'read'] => $query->where('can_write', false),
                default => $query->whereRaw('1 = 0'),
            };
        }
        $lastUsed = match ($data['kind']) {
            'links' => DB::table('fms_share_daily')->whereColumn('share_id', 'fms_shares.id')->selectRaw('MAX(last_visited_at)'),
            'tokens' => 'last_used_at',
            'devices' => DB::raw('NULL'),
        };
        if (isset($data['usedWithin'])) {
            $since = now()->subDays((int) $data['usedWithin']);
            $query = match ($data['kind']) {
                'links' => $query->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('fms_share_daily')
                    ->whereColumn('share_id', 'fms_shares.id')->where('day', '>=', $since->toDateString())->where('last_visited_at', '>=', $since)),
                'tokens' => $query->where('last_used_at', '>=', $since),
                'devices' => $query->whereRaw('1 = 0'),
            };
        }
        $query->select('id', $publicKey.' as record_id', $owner.' as owner_id', $name.' as label', 'expires_at', 'revoked_at')
            ->addSelect($data['kind'] === 'links' ? ['collect_analytics'] : [DB::raw('NULL AS collect_analytics')])
            ->addSelect(['workspace_public_id' => DB::table('fms_workspaces')->whereColumn('id', $table.'.workspace_id')->select('public_id')])
            ->addSelect(is_string($lastUsed) ? [$lastUsed] : (is_a($lastUsed, Builder::class) ? ['last_used_at' => $lastUsed] : [DB::raw('NULL AS last_used_at')]));

        match ($data['kind']) {
            'links' => $query->addSelect('allow_upload', 'allow_download', 'recipient_permission'),
            'tokens' => $query->addSelect('can_write'),
            default => null,
        };

        return $this->page($request, 'access', $data, $query, ['id'], static fn (object $row): array => [
            'id' => $row->record_id, 'label' => $row->label, 'ownerId' => $row->owner_id,
            'workspaceId' => $row->workspace_public_id,
            'expiresAt' => $row->expires_at ? Carbon::parse($row->expires_at, 'UTC')->toIso8601String() : null,
            'lastUsedAt' => $row->last_used_at ? Carbon::parse($row->last_used_at, 'UTC')->toIso8601String() : null,
            'usageMeasured' => $data['kind'] === 'tokens' || ($data['kind'] === 'links' && (bool) $row->collect_analytics),
            'status' => $data['status'] ?? 'active',
            'revokedAt' => $row->revoked_at ? Carbon::parse($row->revoked_at, 'UTC')->toIso8601String() : null,
            'scopes' => match ($data['kind']) {
                'links' => array_values(array_filter(['read', ($row->allow_upload ?? false) ? 'upload' : null,
                    ($row->allow_download ?? false) ? 'download' : null, ($row->recipient_permission ?? null) === 'comment' ? 'comment' : null])),
                'tokens' => ($row->can_write ?? false) ? ['read', 'write'] : ['read'],
                default => ['upload'],
            },
        ]);
    }

    public function revoke(Request $request, string $kind, string $record): JsonResponse
    {
        $this->authorize($request);
        app(StudioPermissions::class)->authorize($request->user(), 'administration.security');
        $data = $request->validate(['reason' => ['required', 'string', 'max:240']]);
        [$table, $key] = $this->accessSource($kind);
        DB::transaction(function () use ($request, $table, $key, $record, $kind, $data): void {
            $row = DB::table($table)->where($key, $record)->lockForUpdate()->first(['id', 'workspace_id', 'revoked_at']);
            abort_unless($row, 404);
            if ($row->revoked_at !== null) {
                return;
            }
            $workspace = DB::table('fms_workspaces')->where('id', $row->workspace_id)->first(['public_id']);
            abort_unless($workspace, 409);
            $changes = ['revoked_at' => now()];
            if ($kind === 'links') {
                $changes['revision'] = DB::raw('revision + 1');
                $changes['updated_at'] = now();
            }
            DB::table($table)->where('id', $row->id)->update($changes);
            app(GovernanceAudit::class)->record($workspace, Principal::fromUser($request->user()), 'access.revoked', $kind, $record, ['reason' => $data['reason']]);
        }, 3);

        return $this->json(['revoked' => true]);
    }

    private function accessSource(string $kind): array
    {
        $source = match ($kind) {
            'links' => ['fms_shares', 'public_id', 'creator_id', 'title'],
            'tokens' => ['fms_api_tokens', 'public_id', 'principal_id', 'name'],
            'devices' => ['fms_extension_tokens', 'id', 'principal_id', 'name'],
        };
        abort_unless(Schema::hasTable($source[0]), 404, 'This integration is not installed.');

        return $source;
    }
}
