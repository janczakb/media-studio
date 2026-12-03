<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Http;

use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use UseFlex\MediaStudio\Access\StudioPermissions;
use UseFlex\MediaStudio\Access\WorkspaceAccess;
use UseFlex\MediaStudio\Activity\GovernanceAudit;
use UseFlex\MediaStudio\Activity\ScopedCursor;
use UseFlex\MediaStudio\Delivery\Delivery;
use UseFlex\MediaStudio\Identity\Principal;
use UseFlex\MediaStudio\Identity\TenantIdentity;
use UseFlex\MediaStudio\Library\AssetRights;
use UseFlex\MediaStudio\Library\EntryOperations;
use UseFlex\MediaStudio\Sharing\PinnedShareVersion;
use UseFlex\MediaStudio\Sharing\ShareEngagement;
use UseFlex\MediaStudio\Sharing\GuestUploadPolicy;
use UseFlex\MediaStudio\Sharing\SharedPortalAssets;
use UseFlex\MediaStudio\Sharing\Shares;

final class SharedPortalController
{
    public function __construct(private Shares $shares) {}

    /** A functional no-JavaScript guest reader; applications may replace it using the public JSON routes. */
    public function show(Request $request, string $token, ShareEngagement $engagement): Response
    {
        [$share, $workspace, $principal] = $this->shares->context($request, $token, password: false);
        $locked = $share->password_hash !== null && (int) $request->session()->get($this->shares->grantKey($share), 0) !== (int) $share->revision;
        $page = $locked ? null : $this->publicPage($request, $token, $share, $workspace, $principal, includePath: true);
        $ticket = null;
        if (! $locked && $page['items'] !== [] && ! $request->headers->has('X-FMS-Portal-Refresh')) {
            try {
                $ticket = $engagement->visit($request, $share);
            } catch (QueryException $error) {
                report($error);
            }
        }
        $nonce = base64_encode(random_bytes(18));
        $origins = implode(' ', app(Delivery::class)->origins());

        return response()->view('media-studio::shared-collection', [
            'uploadAccept' => $locked || ! $share->allow_upload ? '' : implode(',', array_map(fn (string $ext) => '.'.$ext, GuestUploadPolicy::extensions($share, $workspace))),
            'share' => $share, 'page' => $page, 'locked' => $locked, 'nonce' => $nonce,
            'portalAssetUrls' => $locked ? [] : SharedPortalAssets::urls(),
            'portalName' => $locked ? null : $workspace->portal_name, 'portalIntro' => $locked ? null : $workspace->portal_intro,
            'folderName' => $page['folderName'] ?? null,
            'folderPath' => $page['folderPath'] ?? [],
            'sharePublicId' => $share->public_id,
            'portalAccent' => ! $locked && preg_match('/\A#[0-9a-fA-F]{6}\z/', $workspace->portal_accent ?? '') ? $workspace->portal_accent : null,
            'collectionUrl' => $this->shares->url($token), 'token' => $token,
            'parent' => $request->query('parent'), 'engagementTicket' => $ticket,
            'mayCopy' => ! $locked && $request->user() && $share->allow_download && $share->allow_copy && $share->visibility === 'publish',
            'mayRename' => $request->user() && $share->recipient_permission === 'edit',
            'mayComment' => ! $locked && $this->mayComment($request, $share),
            'copyWorkspaces' => $this->copyWorkspaces($request, $share, $locked),
        ])->withHeaders([
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'X-Robots-Tag' => ! $locked && $share->visibility === 'publish' && $share->allow_indexing ? 'index, follow' : 'noindex, nofollow',
            'Referrer-Policy' => 'no-referrer', 'Content-Security-Policy' => "default-src 'none'; img-src 'self' {$origins}; media-src 'self' {$origins}; frame-src 'self'; style-src 'self' 'nonce-{$nonce}'; form-action 'self'; script-src 'self' 'nonce-{$nonce}'; connect-src 'self'; frame-ancestors 'none'; base-uri 'none'",
        ]);
    }

    public function engagement(Request $request, string $token, ShareEngagement $engagement): Response
    {
        [$share] = $this->shares->context($request, $token);
        $data = $request->validate(['ticket' => ['required', 'string', 'max:1024'], 'seconds' => ['required', 'integer', 'min:1', 'max:1800']]);
        $engagement->duration($share, $data['ticket'], (int) $data['seconds']);

        return response()->noContent();
    }

    public function decideReview(Request $request, string $token): RedirectResponse
    {
        abort_unless(config('media-studio.sharing.client_reviews', false), 404);
        $data = $request->validate(['decision' => ['required', 'in:approved,changes_requested']]);
        DB::transaction(function () use ($request, $token, $data): void {
            [$share, $workspace, $principal] = $this->shares->context($request, $token);
            abort_unless($request->user() && $share->recipient_email !== null && $share->recipient_permission === 'review', 403);
            app(WorkspaceAccess::class)->resolveForWorker($principal, $workspace->public_id, TenantIdentity::fromWorkspace($workspace), write: true, lock: true, operation: 'shares.manage');
            [$current] = $this->shares->context($request, $token);
            abort_unless((int) $current->revision === (int) $share->revision, 409);
            $entry = DB::table('fms_share_entries as se')->join('fms_entries as e', 'e.id', '=', 'se.entry_id')
                ->where('se.share_id', $share->id)->where('e.workspace_id', $workspace->id)
                ->whereNull('e.trashed_at')->whereNull('e.purging_at')->first(['e.id']);
            abort_unless($entry !== null && PinnedShareVersion::find($current, $entry) !== null, 409);
            AssetRights::assertAvailable([(int) $entry->id]);
            if ($current->review_decision === $data['decision']) {
                return;
            }
            abort_unless($current->review_decision === null, 409, 'The review is already complete.');
            DB::table('fms_shares')->where('id', $current->id)->update([
                'review_decision' => $data['decision'], 'review_decided_at' => now()->utc(), 'updated_at' => now(),
            ]);
            app(GovernanceAudit::class)->record($workspace, new Principal('review-recipient', $share->public_id), 'review.decided', 'share', $share->public_id, [
                'versionId' => $current->pinned_version_id, 'decision' => $data['decision'],
            ]);
        }, 3);

        return redirect($this->shares->url($token));
    }

    public function fileComments(Request $request, string $token, string $entry): JsonResponse
    {
        [$share, $workspace, $principal] = $this->shares->context($request, $token);
        abort_unless($this->mayComment($request, $share), 403);
        $file = $this->commentFile($share, $workspace, $principal, $entry);
        $data = $request->validate(['cursor' => ['nullable', 'string', 'max:2048']]);
        $scope = new ScopedCursor('share-comments:'.$share->public_id.':'.$share->revision.':'.$entry);
        $page = DB::table('fms_share_guest_comments')->where('share_id', $share->id)->where('entry_id', $file->id)
            ->orderByDesc('id')->cursorPaginate(30, ['id', 'body', 'created_at'], 'cursor', $scope->decode($data['cursor'] ?? null));

        return response()->json([
            'items' => array_map(fn (object $row): array => $this->shareCommentCard($share, $row), $page->items()),
            'nextCursor' => $scope->encode($page->nextCursor()),
            'hasMore' => $page->hasMorePages(), 'canCreate' => true,
        ]);
    }

    public function comment(Request $request, string $token, string $entry): JsonResponse
    {
        [$share, $workspace, $principal] = $this->shares->context($request, $token);
        abort_unless($this->mayComment($request, $share), 403);
        $data = $request->validate(['body' => ['required', 'string', 'max:2000']]);
        $row = DB::transaction(function () use ($request, $token, $share, $workspace, $principal, $entry, $data): object {
            app(WorkspaceAccess::class)->resolveForWorker($principal, $workspace->public_id, TenantIdentity::fromWorkspace($workspace), write: true, lock: true, operation: 'shares.manage');
            $current = DB::table('fms_shares')->where('id', $share->id)->lockForUpdate()->first();
            abort_unless($current && (int) $current->revision === (int) $share->revision, 409);
            $this->shares->context($request, $token);
            $file = $this->commentFile($current, $workspace, $principal, $entry);
            $comments = DB::table('fms_share_guest_comments')->where('share_id', $share->id);
            abort_if($comments->whereNotNull('entry_id')->count() >= 1000, 422);
            $record = ['share_id' => $share->id, 'entry_id' => $file->id, 'body' => $data['body'], 'created_at' => now()->utc()->toDateTimeString()];
            $id = DB::table('fms_share_guest_comments')->insertGetId($record);

            return (object) [...$record, 'id' => $id];
        });

        return response()->json($this->shareCommentCard($share, $row), 201);
    }

    public function rename(Request $request, string $token, string $entry, EntryOperations $entries): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:191'], 'revision' => ['required', 'integer', 'min:1']]);
        [$share, $workspace, $principal] = $this->shares->context($request, $token);
        abort_unless($request->user() && $share->recipient_permission === 'edit', 403);
        $entries->execute($principal, $workspace->public_id, $entry, 'update', $data, function (object $locked) use ($request, $token, $share, $entry): void {
            [$current, $w, $actor] = $this->shares->context($request, $token);
            abort_unless((int) $current->revision === (int) $share->revision && $w->id === $locked->id, 403);
            $this->shares->entry($current, $w, $actor, $entry);
            $permissions = app(StudioPermissions::class);
            $permissions->authorize($permissions->actor($actor), 'files.update', $w);
        });

        return redirect($this->shares->url($token));
    }

    public function unlock(Request $request, string $token): JsonResponse|RedirectResponse
    {
        [$share] = $this->shares->context($request, $token, password: false);
        try {
            $data = $request->validate(['password' => ['required', 'string', 'max:128']]);
        } catch (ValidationException $error) {
            $error->redirectTo($this->shares->url($token));
            throw $error;
        }
        $key = 'fms-share-password:'.$share->public_id.':'.hash('sha256', (string) $request->ip());
        $maximum = max(1, min(20, (int) config('media-studio.sharing.password_attempts', 5)));
        abort_if(RateLimiter::increment($key, 60) > $maximum, 429, 'Too many attempts. Try again shortly.');
        if ($share->password_hash !== null && ! Shares::checkPassword($data['password'], $share->password_hash)) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'The password is incorrect.'], 422);
            }

            return redirect($this->shares->url($token))->with('media-studio-share-error', 'The password is incorrect.');
        }
        RateLimiter::clear($key);
        $request->session()->put($this->shares->grantKey($share), (int) $share->revision);

        return $request->expectsJson() ? response()->json(['unlocked' => true]) : redirect($this->shares->url($token));
    }

    public function folders(Request $request, string $token): JsonResponse
    {
        [$share, $workspace, $principal] = $this->shares->context($request, $token);
        $data = $request->validate(['parent' => ['nullable', 'ulid'], 'limit' => ['sometimes', 'integer', 'min:1', 'max:60'], 'cursor' => ['nullable', 'string', 'max:2048']]);
        $page = $this->shares->page($share, $workspace, $principal, $data['parent'] ?? null, (int) ($data['limit'] ?? 40), $data['cursor'] ?? null, foldersOnly: true);
        $parentsWithFolders = $page['items'] === [] ? [] : DB::table('fms_entries')->where('workspace_id', $workspace->id)
            ->whereIn('parent_scope', array_column($page['items'], 'id'))->where('kind', 'folder')->whereNull('trashed_at')
            ->select('parent_scope')->distinct()->pluck('parent_scope')->flip()->all();
        $page['items'] = array_map(fn (object $folder) => [
            'id' => $folder->public_id, 'name' => $folder->name, 'kind' => 'folder',
            'hasChildFolders' => isset($parentsWithFolders[$folder->id]), 'readOnly' => true,
        ], $page['items']);
        unset($page['folderName']);

        return response()->json([...$page, 'canWrite' => false]);
    }

    public function publicEntries(Request $request, string $token): JsonResponse
    {
        [$share, $workspace, $principal] = $this->shares->context($request, $token);

        return response()->json($this->publicPage($request, $token, $share, $workspace, $principal));
    }

    private function shareCommentCard(object $share, object $row): array
    {
        return [
            'id' => hash_hmac('sha256', (string) $row->id, $share->token_hash),
            'body' => $row->body,
            'createdAt' => Carbon::parse($row->created_at, 'UTC')->toIso8601String(),
        ];
    }

    private function commentFile(object $share, object $workspace, Principal $principal, string $entry): object
    {
        $file = $this->shares->entry($share, $workspace, $principal, $entry);
        abort_unless($file->kind === 'file' && ($share->pinned_version_id === null || PinnedShareVersion::find($share, $file) !== null), 404);
        AssetRights::assertAvailable([(int) $file->id]);

        return $file;
    }

    private function mayComment(Request $request, object $share): bool
    {
        return $request->user() !== null && in_array($share->recipient_permission, ['comment', 'edit', 'review'], true);
    }

    private function publicPage(Request $request, string $token, object $share, object $workspace, Principal $principal, bool $includePath = false): array
    {
        $data = $request->validate(['parent' => ['nullable', 'ulid'], 'limit' => ['sometimes', 'integer', 'min:1', 'max:60'], 'cursor' => ['nullable', 'string', 'max:2048']]);
        $page = $this->shares->page($share, $workspace, $principal, $data['parent'] ?? null, (int) ($data['limit'] ?? 40), $data['cursor'] ?? null, includePath: $includePath);
        $page['items'] = array_map(fn (object $row): array => $this->publicCard($token, $share, $row), $page['items']);

        return ['title' => $share->title, 'allowDownload' => (bool) $share->allow_download, 'allowArchive' => (bool) $share->allow_archive, ...$page];
    }

    private function copyWorkspaces(Request $request, object $share, bool $locked): array
    {
        $user = $request->user();
        if (! $user || $locked || ! $share->allow_copy || ! $share->allow_download || $share->visibility !== 'publish') {
            return [];
        }
        $access = app(WorkspaceAccess::class);
        $principal = Principal::fromUser($user);
        $permissions = app(StudioPermissions::class);

        return $access->query($principal)->orderBy('w.id')->limit(100)->get()
            ->filter(fn (object $workspace): bool => in_array($workspace->role, ['owner', 'admin', 'editor'], true)
                && $permissions->allows($user, 'uploads.create', $workspace))
            ->map(fn (object $workspace): array => ['id' => $workspace->public_id, 'name' => $workspace->name])->values()->all();
    }

    private function publicCard(string $token, object $share, object $row): array
    {
        $url = fn (string $operation): string => route('media-studio.shared.content', ['token' => $token, 'entry' => $row->public_id, 'operation' => $operation]);
        $ready = $row->kind === 'file' && $row->current_version_id !== null;
        $thumbnail = $ready && $row->thumbnail_state === 'ready' && $row->thumbnail_version_id === $row->current_version_id;
        $hasPreviewRendition = $ready && $row->preview_state === 'ready' && $row->preview_version_id === $row->current_version_id;
        $preview = $ready && ($hasPreviewRendition || MediaResponse::allowsInline($row->mime_type));
        $previewMimeType = $hasPreviewRendition ? ($row->preview_mime_type ?? $row->mime_type) : $row->mime_type;

        if ($share->pinned_version_id !== null) {
            $version = PinnedShareVersion::find($share, $row);
            $ready = $version !== null;
            $thumbnail = false;
            $preview = $ready && MediaResponse::allowsInline($version->mime_type);
            if ($ready) {
                $row->mime_type = $version->mime_type;
                $previewMimeType = $version->mime_type;
                $row->size_bytes = $version->size_bytes;
            }
        }

        return ['id' => $row->public_id, 'name' => $row->name, 'kind' => $row->kind, 'revision' => (int) $row->revision, 'editable' => $row->source_kind === 'managed', 'mimeType' => $row->mime_type,
            'sizeBytes' => $row->size_bytes === null ? null : (int) $row->size_bytes,
            'thumbnailUrl' => $thumbnail ? $url('thumbnail') : null, 'previewUrl' => $preview ? $url('preview') : null,
            'previewMimeType' => $preview ? $previewMimeType : null,
            'downloadUrl' => $ready && $share->allow_download ? $url('download') : null];
    }
}
