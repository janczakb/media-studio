<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use UseFlex\MediaStudio\Access\WorkspaceAccess;
use UseFlex\MediaStudio\Activity\GovernanceAudit;
use UseFlex\MediaStudio\Identity\Principal;
use UseFlex\MediaStudio\Library\CreateFolder;
use UseFlex\MediaStudio\Library\Entries;
use UseFlex\MediaStudio\Library\ResolveFolders;
use UseFlex\MediaStudio\Navigation\FolderNavigation;
use UseFlex\MediaStudio\Navigation\NavigationOperations;
use UseFlex\MediaStudio\Trash\TreeOperations;

final class FolderNavigationController
{
    public function __construct(private WorkspaceAccess $access, private Entries $entries) {}

    public function undoNavigation(Request $request, string $workspace, string $operation, NavigationOperations $operations): JsonResponse
    {
        return response()->json($operations->undo(Principal::fromUser($request->user()), $workspace, $operation))->header('Cache-Control', 'private, no-store');
    }

    public function navigationChanges(Request $request, string $workspace, FolderNavigation $navigation): JsonResponse
    {
        $data = $request->validate(['after' => ['required', 'integer', 'min:0', 'max:9007199254740991']]);

        return response()->json($navigation->changes(Principal::fromUser($request->user()), $workspace, (int) $data['after']))->header('Cache-Control', 'private, no-store');
    }

    public function folderContext(Request $request, string $workspace, string $entry, FolderNavigation $navigation): JsonResponse
    {
        return response()->json($navigation->context(Principal::fromUser($request->user()), $workspace, $entry))->header('Cache-Control', 'private, no-store');
    }

    public function folderAncestors(Request $request, string $workspace, string $entry, FolderNavigation $navigation): JsonResponse
    {
        $data = $request->validate(['cursor' => ['required', 'string', 'max:4096'], 'limit' => ['nullable', 'integer', 'min:1', 'max:100']]);

        return response()->json($navigation->ancestors(Principal::fromUser($request->user()), $workspace, $entry, $data['cursor'], (int) ($data['limit'] ?? 50)))->header('Cache-Control', 'private, no-store');
    }

    public function applyFolderTemplate(Request $request, string $workspace, ResolveFolders $folders): JsonResponse
    {
        $data = $request->validate(['template' => ['required', 'string', 'regex:/\A[a-z][a-z0-9_-]{0,63}\z/']]);
        $templates = (array) config('media-studio.workspaces.folder_templates', []);
        $template = $templates[$data['template']] ?? null;
        abort_unless(is_array($template) && is_array($template['paths'] ?? null) && $template['paths'] !== []
            && count(array_filter($template['paths'], 'is_string')) === count($template['paths']), 404);
        $principal = Principal::fromUser($request->user());

        $items = DB::transaction(function () use ($request, $workspace, $folders, $principal, $template, $data): array {
            $w = $this->access->resolve($principal, $workspace, write: true, lock: true);
            abort_unless(in_array($w->role, ['owner', 'admin'], true), 403);
            $result = $folders->execute($principal, $workspace, null, array_values($template['paths']));
            app(GovernanceAudit::class)->record($w, $principal, 'template.applied', 'workspace', $workspace, [
                'template' => $data['template'], 'paths' => count($result),
            ]);

            return $result;
        }, 3);

        return response()->json(['items' => $items])->header('Cache-Control', 'private, no-store');
    }

    public function resolveFolders(Request $request, string $workspace, ResolveFolders $folders): JsonResponse
    {
        $data = $request->validate(['parent' => ['nullable', 'ulid'], 'paths' => ['required', 'array', 'max:100'], 'paths.*' => ['required', 'string', 'max:4096']]);
        $items = $folders->execute(Principal::fromUser($request->user()), $workspace, $data['parent'] ?? null, $data['paths']);

        return response()->json(['items' => $items]);
    }

    public function createFolder(Request $request, string $workspace, CreateFolder $folders): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:191'], 'parent' => ['nullable', 'ulid']]);
        $row = $folders->execute(Principal::fromUser($request->user()), $workspace, $data['name'], $data['parent'] ?? null);

        return response()->json($this->entries->card($row, $workspace), 201);
    }

    public function treeOperation(Request $request, string $workspace, string $operation): JsonResponse
    {
        return response()->json(app(TreeOperations::class)->status(Principal::fromUser($request->user()), $workspace, $operation));
    }

    public function advanceTreeOperation(Request $request, string $workspace, string $operation): JsonResponse
    {
        return response()->json(app(TreeOperations::class)->advance(Principal::fromUser($request->user()), $workspace, $operation));
    }

    public function cancelTreeOperation(Request $request, string $workspace, string $operation): JsonResponse
    {
        return response()->json(app(TreeOperations::class)->cancel(Principal::fromUser($request->user()), $workspace, $operation));
    }
}
