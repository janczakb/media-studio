<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Http;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use UseFlex\MediaStudio\Access\StudioPermissions;
use UseFlex\MediaStudio\Access\WorkspaceAccess;
use UseFlex\MediaStudio\Activity\GovernanceAudit;
use UseFlex\MediaStudio\Identity\AttributeMemberProfileResolver;
use UseFlex\MediaStudio\Identity\Principal;
use UseFlex\MediaStudio\Members\MemberDirectory;

final class WorkspaceGroupsController
{
    public function index(Request $request, string $workspace, WorkspaceAccess $access): JsonResponse
    {
        [$w] = $this->resolve($request, $workspace, $access);
        $memberCount = DB::table('fms_workspace_group_members')
            ->whereColumn('group_id', 'fms_workspace_groups.id')->selectRaw('COUNT(*)');
        $groups = $this->groups($w)->select('fms_workspace_groups.*')->selectSub($memberCount, 'members_count')
            ->orderBy('normalized_name')->get();

        return response()->json(['items' => $groups->map(fn (object $group): array => [
            'id' => $group->public_id, 'name' => $group->name, 'role' => $group->role, 'revision' => (int) $group->revision,
            'membersCount' => (int) $group->members_count,
        ])->all()])->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, string $workspace, string $group, WorkspaceAccess $access, MemberDirectory $directory): JsonResponse
    {
        [$w] = $this->resolve($request, $workspace, $access);
        $record = $this->groups($w)->where('public_id', $group)->first();
        abort_if($record === null, 404);
        $members = DB::table('fms_workspace_group_members')->where('group_id', $record->id)->orderBy('principal_id')->get();
        $names = [];
        if ($members->isNotEmpty()) {
            $query = $directory->query($request, $w);
            $identifier = $query->getModel()->getAuthIdentifierName();
            foreach ($query->whereIn($identifier, $members->pluck('principal_id'))->get() as $user) {
                $principal = Principal::fromUser($user);
                $names[$principal->key()] = app(config('media-studio.member_profiles.resolver', AttributeMemberProfileResolver::class))->resolve($user)['name'] ?? null;
            }
        }

        return response()->json(['members' => $members->map(fn (object $member): array => [
            'type' => $member->principal_type, 'id' => $member->principal_id,
            'name' => $names[$member->principal_key] ?? $member->principal_id,
        ])->all()])->header('Cache-Control', 'private, no-store');
    }

    public function save(Request $request, string $workspace, WorkspaceAccess $access, MemberDirectory $directory, ?string $group = null): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'], 'role' => ['required', 'in:editor,viewer'],
            'revision' => [$group === null ? 'prohibited' : 'required', 'integer', 'min:1'],
            'members' => ['present', 'array', 'list', 'max:100'],
            'members.*' => ['required', 'array:type,id'],
            'members.*.id' => ['required', 'string', 'max:191'],
            'members.*.type' => ['required', 'string', 'max:64'],
        ]);
        $name = trim($data['name']);
        $key = mb_strtolower($name, 'UTF-8');
        abort_if($key === '', 422);

        $id = DB::transaction(function () use ($request, $workspace, $access, $directory, $group, $name, $key, $data): string {
            [$w, $actor] = $this->resolve($request, $workspace, $access, true);
            $current = $group === null ? null : $this->groups($w)->where('public_id', $group)->first();
            abort_if($group !== null && $current === null, 404);
            abort_if($current !== null && (int) $current->revision !== (int) $data['revision'], 409, 'The group has changed.');
            abort_if($current === null && $this->groups($w)->count() >= 50, 422, 'The workspace group limit is 50.');
            abort_if($this->groups($w)->where('normalized_name', $key)->when($current !== null, fn ($q) => $q->where('id', '!=', $current->id))->exists(), 409, 'A group with that name exists.');

            $members = [];
            if ($data['members'] !== []) {
                $query = $directory->query($request, $w);
                $model = $query->getModel();
                $users = $query->whereIn($model->getAuthIdentifierName(), array_column($data['members'], 'id'))->get()
                    ->keyBy(fn ($user): string => (string) $user->getAuthIdentifier());
                foreach ($data['members'] as $record) {
                    $user = $users->get($record['id']);
                    abort_if($user === null, 404);
                    $member = Principal::fromUser($user);
                    abort_unless($member->type === $record['type'] && ! isset($members[$member->key()]), 422);
                    $members[$member->key()] = $member;
                }
            }
            $publicId = $current?->public_id ?? (string) Str::ulid();
            $values = ['name' => $name, 'normalized_name' => $key, 'role' => $data['role'], 'updated_at' => now()];
            if ($current === null) {
                $rowId = $this->groups($w)->insertGetId(['workspace_id' => $w->id, 'public_id' => $publicId, 'created_at' => now(), ...$values]);
            } else {
                $rowId = $current->id;
                $this->groups($w)->where('id', $rowId)->update([...$values, 'revision' => (int) $current->revision + 1]);
            }
            $links = DB::table('fms_workspace_group_members')->where('group_id', $rowId);
            $previous = $current === null ? [] : $links->pluck('principal_key')->all();
            $removed = array_diff($previous, array_keys($members));
            if ($removed !== []) {
                $links->whereIn('principal_key', $removed)->delete();
            }
            $added = array_diff_key($members, array_fill_keys($previous, true));
            if ($added !== []) {
                DB::table('fms_workspace_group_members')->insert(array_map(fn (Principal $member): array => [
                    'group_id' => $rowId, 'principal_key' => $member->key(), 'principal_type' => $member->type, 'principal_id' => $member->id,
                ], array_values($added)));
            }
            app(GovernanceAudit::class)->record($w, $actor, 'group.saved', 'group', $publicId, [
                'oldRole' => $current?->role, 'role' => $data['role'], 'added' => count($added), 'removed' => count($removed),
            ]);

            return $publicId;
        }, 3);

        return response()->json(['id' => $id], $group === null ? 201 : 200);
    }

    public function destroy(Request $request, string $workspace, string $group, WorkspaceAccess $access): JsonResponse
    {
        $data = $request->validate(['revision' => ['required', 'integer', 'min:1']]);
        DB::transaction(function () use ($request, $workspace, $group, $access, $data): void {
            [$w, $actor] = $this->resolve($request, $workspace, $access, true);
            $query = $this->groups($w)->where('public_id', $group);
            $current = (clone $query)->first();
            abort_if($current === null, 404);
            abort_unless((int) $current->revision === (int) $data['revision'], 409);
            $query->delete();
            app(GovernanceAudit::class)->record($w, $actor, 'group.deleted', 'group', $group, ['role' => $current->role]);
        }, 3);

        return response()->json(['deleted' => true]);
    }

    private function resolve(Request $request, string $workspace, WorkspaceAccess $access, bool $write = false): array
    {
        abort_unless(config('media-studio.workspaces.groups_enabled', false), 404);
        $actor = Principal::fromUser($request->user());
        $workspace = $access->resolve($actor, $workspace, write: $write, lock: $write);
        abort_unless(in_array($workspace->role, ['owner', 'admin'], true) && ($workspace->kind ?? 'team') === 'team', 403);
        app(StudioPermissions::class)->authorize($request->user(), 'members.manage', $workspace);

        return [$workspace, $actor];
    }

    private function groups(object $workspace): Builder
    {
        return DB::table('fms_workspace_groups')->where('workspace_id', $workspace->id);
    }
}
