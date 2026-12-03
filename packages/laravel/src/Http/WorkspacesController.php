<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use UseFlex\MediaStudio\Access\StudioPermissions;
use UseFlex\MediaStudio\Access\WorkspaceAccess;
use UseFlex\MediaStudio\Activity\GovernanceAudit;
use UseFlex\MediaStudio\Identity\AttributeMemberProfileResolver;
use UseFlex\MediaStudio\Identity\Principal;
use UseFlex\MediaStudio\Workspaces\CreateWorkspace;
use UseFlex\MediaStudio\Workspaces\DefaultWorkspace;

final class WorkspacesController
{
    public function __construct(private WorkspaceAccess $access) {}

    public function workspaces(Request $request): JsonResponse
    {
        $principal = Principal::fromUser($request->user());
        $default = app(DefaultWorkspace::class)->ensure($request->user());
        $rows = $this->access->query($principal)->orderByRaw('CASE WHEN w.id = ? THEN 0 ELSE 1 END', [$default ?? 0])->orderBy('w.id')->limit(100)->get();
        foreach ($rows as $row) {
            $row->is_default = (int) $row->id === $default;
        }

        $limit = max(1, (int) config('media-studio.workspaces.max_owned', 10));
        $enabled = (bool) config('media-studio.workspaces.enabled', true);
        $creationAllowed = $enabled && (bool) config('media-studio.workspace_creation')
            && app(StudioPermissions::class)->allows($request->user(), 'workspaces.create');
        $canCreate = $creationAllowed && ! $this->access->owned($principal)->orderBy('w.id')->offset($limit - 1)->limit(1)->exists();

        return response()->json(['workspaceIdentity' => true, 'canAdminister' => AdministrationController::available($request), 'appearance' => ['primaryColor' => config('media-studio.appearance.primary_color', '#0866ff')], 'viewer' => app(config('media-studio.member_profiles.resolver', AttributeMemberProfileResolver::class))->resolve($request->user()), 'items' => $rows->map(fn ($w): array => $this->workspaceCard($request, $w)), 'workspacesEnabled' => $enabled, 'workspaceLimit' => $limit, 'workspaceCreationAllowed' => $creationAllowed, 'canCreate' => $canCreate]);
    }

    public function workspace(Request $request, string $workspace): JsonResponse
    {
        return response()->json($this->workspaceCard(
            $request,
            $this->access->resolve(Principal::fromUser($request->user()), $workspace),
        ));
    }

    public function createWorkspace(Request $request, CreateWorkspace $workspaces): JsonResponse
    {
        $request->merge(['name' => is_string($request->input('name')) ? trim($request->input('name')) : $request->input('name')]);
        $data = $request->validate(['name' => ['required', 'string', 'min:3', 'max:15'], 'emoji' => $this->workspaceEmojiRules(), 'kind' => ['sometimes', 'in:personal,team'], 'requestKey' => ['sometimes', 'uuid']]);

        return response()->json($this->workspaceCard($request, $workspaces->execute($request->user(), $data['name'], $data['requestKey'] ?? null, array_intersect_key($data, array_flip(['emoji', 'kind'])))), 201);
    }

    public function updateWorkspace(Request $request, string $workspace): JsonResponse
    {
        $request->merge(['name' => is_string($request->input('name')) ? trim($request->input('name')) : $request->input('name')]);
        $data = $request->validate([
            'name' => ['required', 'string', 'min:3', 'max:15'], 'emoji' => $this->workspaceEmojiRules(),
            'portal' => ['sometimes', 'array:name,intro,accent'],
            'portal.name' => ['present_with:portal', 'nullable', 'string', 'max:100'],
            'portal.intro' => ['present_with:portal', 'nullable', 'string', 'max:500'],
            'portal.accent' => ['present_with:portal', 'nullable', 'string', 'regex:/\A#[0-9a-fA-F]{6}\z/'],
        ]);
        $principal = Principal::fromUser($request->user());
        $updated = DB::transaction(function () use ($principal, $workspace, $data): object {
            $w = $this->access->resolve($principal, $workspace, write: true, lock: true);
            abort_unless($w->role === 'owner', 403);
            $changes = ['name' => $data['name'], 'updated_at' => now()];
            if (array_key_exists('emoji', $data)) {
                $changes['emoji'] = $data['emoji'];
            }
            if (isset($data['portal'])) {
                $changes += [
                    'portal_name' => $data['portal']['name'] ?? null,
                    'portal_intro' => $data['portal']['intro'] ?? null,
                    'portal_accent' => $data['portal']['accent'] ?? null,
                ];
            }
            DB::table('fms_workspaces')->where('id', $w->id)->update($changes);
            if (isset($data['portal']) && array_filter(['portal_name', 'portal_intro', 'portal_accent'], fn ($key) => $changes[$key] !== $w->{$key}) !== []) {
                app(GovernanceAudit::class)->record($w, $principal, 'portal.updated', 'workspace', $w->public_id, []);
            }


            return (object) [...(array) $w, ...$changes];
        }, 3);

        return response()->json($this->workspaceCard($request, $updated));
    }

    public function deleteWorkspace(Request $request, string $workspace): JsonResponse
    {
        abort_unless(config('media-studio.workspaces.enabled', true), 403);
        $request->validate(['confirmName' => ['required', 'string', 'max:160']]);
        DB::transaction(function () use ($request, $workspace): void {
            $w = $this->access->resolve(Principal::fromUser($request->user()), $workspace, write: true, lock: true);
            abort_unless($w->role === 'owner', 403);
            abort_unless(hash_equals($w->name, $request->string('confirmName')->toString()), 422, 'Confirm the current workspace name.');
            abort_if(DB::table('fms_workspace_defaults')->where('workspace_id', $w->id)->exists(), 409, 'Choose a different default workspace first.');
            foreach (['fms_entries', 'fms_upload_sessions', 'fms_upload_receipts', 'fms_source_imports', 'fms_archive_jobs'] as $table) {
                abort_if(DB::table($table)->where('workspace_id', $w->id)->exists(), 409, 'This workspace contains files or processing records. Transfer or clean them before removing the workspace.');
            }
            DB::table('fms_workspaces')->where('id', $w->id)->delete();
        });

        return response()->json(['deleted' => true]);
    }

    public function makeDefaultWorkspace(Request $request, string $workspace): JsonResponse
    {
        abort_unless(config('media-studio.workspaces.enabled', true), 403);
        $principal = Principal::fromUser($request->user());
        $w = $this->access->resolve($principal, $workspace, write: true);
        abort_unless($w->role === 'owner', 403);
        app(DefaultWorkspace::class)->select($w, $principal);
        $w->is_default = true;

        return response()->json($this->workspaceCard($request, $w));
    }

    /** @return array{id: string, name: string, role: string} */
    private function workspaceEmojiRules(): array
    {
        return ['sometimes', 'nullable', 'string', 'max:64', 'regex:/\A(?=[\s\S]*(?:\p{Extended_Pictographic}|[\x{1F1E6}-\x{1F1FF}]|\x{20E3}))\X\z/u'];
    }

    private function workspaceCard(Request $request, object $w): array
    {
        $permissions = [];
        foreach (StudioPermissions::OPERATIONS as $operation) {
            $permissions[$operation] = ! (($w->kind ?? 'team') === 'personal' && in_array($operation, ['members.invite', 'members.manage'], true)) && app(StudioPermissions::class)->allows($request->user(), $operation, $w);
        }

        $templates = [];
        if (in_array($w->role, ['owner', 'admin'], true) && ($permissions['folders.create'] ?? false)) {
            foreach ((array) config('media-studio.workspaces.folder_templates', []) as $key => $template) {
                if (is_array($template) && is_string($template['label'] ?? null)) {
                    $templates[] = ['id' => $key, 'label' => $template['label']];
                }
            }
        }

        $hourCycle = match (config('media-studio.appearance.hour_cycle')) {
            12, '12' => 12,
            24, '24' => 24,
            default => null,
        };

        return ['folderTemplates' => $templates, 'groupsEnabled' => (bool) config('media-studio.workspaces.groups_enabled', false),
            'hourCycle' => $hourCycle,
            'portal' => ['name' => $w->portal_name ?? null, 'intro' => $w->portal_intro ?? null, 'accent' => $w->portal_accent ?? null],
            'emoji' => $w->emoji ?? null, 'workspaceType' => $w->kind ?? 'team', 'commentsEnabled' => (bool) config('media-studio.comments.enabled', true), 'isDefault' => (bool) ($w->is_default ?? false), 'permissions' => $permissions, 'id' => $w->public_id, 'name' => $w->name, 'role' => $w->role, 'updatedAt' => isset($w->updated_at) ? (string) $w->updated_at : null, 'indexedSearch' => config('media-studio.search.enabled') === true, 'semanticSearch' => config('media-studio.search.enabled') === true && config('media-studio.search.semantic.enabled') === true, 'backgroundArchives' => (bool) config('media-studio.downloads.background_enabled', false), 'guestUploads' => (bool) config('media-studio.sharing.guest_upload_enabled', false)];
    }
}
