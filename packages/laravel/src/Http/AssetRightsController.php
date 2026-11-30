<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use UseFlex\MediaStudio\Access\StudioPermissions;
use UseFlex\MediaStudio\Access\WorkspaceAccess;
use UseFlex\MediaStudio\Activity\GovernanceAudit;
use UseFlex\MediaStudio\Identity\Principal;

final class AssetRightsController
{
    public function show(Request $request, string $workspace, string $entry, WorkspaceAccess $access): JsonResponse
    {
        [, $file] = $this->resolve($request, $workspace, $entry, $access);

        return $this->response(DB::table('fms_asset_rights')->where('entry_id', $file->id)->first(), (int) $file->revision);
    }

    public function update(Request $request, string $workspace, string $entry, WorkspaceAccess $access): JsonResponse
    {
        $data = $request->validate([
            'license' => ['present', 'nullable', 'string', 'max:500'],
            'expiresAt' => ['present', 'nullable', 'date'],
            'legalHold' => ['required', 'boolean'],
            'revision' => ['required', 'integer', 'min:1'],
        ]);
        $result = DB::transaction(function () use ($request, $workspace, $entry, $access, $data): object {
            [$w, $file, $actor] = $this->resolve($request, $workspace, $entry, $access, true);
            abort_unless((int) $file->revision === (int) $data['revision'] && $file->purging_at === null, 409, 'The file has changed.');

            $old = DB::table('fms_asset_rights')->where('entry_id', $file->id)->first();
            $values = [
                'license' => $data['license'],
                'expires_at' => $data['expiresAt'] === null ? null : Carbon::parse($data['expiresAt'])->utc()->toDateTimeString(),
                'legal_hold' => (bool) $data['legalHold'],
            ];
            $changes = [
                'licenseChanged' => ($old->license ?? null) !== $values['license'],
                'expiresAt' => $values['expires_at'],
                'legalHold' => $values['legal_hold'],
            ];
            if ($changes['licenseChanged'] || ($old->expires_at ?? null) !== $values['expires_at'] || (bool) ($old->legal_hold ?? false) !== $values['legal_hold']) {
                DB::table('fms_asset_rights')->upsert([
                    ['entry_id' => $file->id, ...$values, 'created_at' => now(), 'updated_at' => now()],
                ], ['entry_id'], ['license', 'expires_at', 'legal_hold', 'updated_at']);
                DB::table('fms_entries')->where('id', $file->id)->increment('revision');
                $file->revision++;
                app(GovernanceAudit::class)->record($w, $actor, 'asset.rights_changed', 'entry', $entry, $changes);
            }

            return (object) [...$values, 'revision' => (int) $file->revision];
        }, 3);

        return $this->response($result, $result->revision);
    }

    private function resolve(Request $request, string $workspace, string $entry, WorkspaceAccess $access, bool $write = false): array
    {
        $actor = Principal::fromUser($request->user());
        $workspace = $access->resolve($actor, $workspace, write: $write, lock: $write);
        abort_unless(in_array($workspace->role, ['owner', 'admin'], true), 403);
        app(StudioPermissions::class)->authorize($request->user(), 'rights.manage', $workspace);
        $file = DB::table('fms_entries')->where('workspace_id', $workspace->id)->where('public_id', $entry)->where('kind', 'file')
            ->where('source_kind', 'managed')->first();
        abort_if($file === null, 404);

        return [$workspace, $file, $actor];
    }

    private function response(?object $rights, int $revision): JsonResponse
    {
        return response()->json([
            'revision' => $revision,
            'license' => $rights->license ?? null,
            'expiresAt' => empty($rights->expires_at) ? null : Carbon::parse($rights->expires_at, 'UTC')->toIso8601String(),
            'legalHold' => (bool) ($rights->legal_hold ?? false),
        ])->header('Cache-Control', 'private, no-store');
    }
}
