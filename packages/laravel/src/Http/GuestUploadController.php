<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Http;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use UseFlex\MediaStudio\Access\SourcePolicy;
use UseFlex\MediaStudio\Access\WorkspaceAccess;
use UseFlex\MediaStudio\Identity\Principal;
use UseFlex\MediaStudio\Identity\TenantIdentity;
use UseFlex\MediaStudio\Library\ResolveFolders;
use UseFlex\MediaStudio\Library\UploadAsset;
use UseFlex\MediaStudio\Sharing\GuestUploadPolicy;
use UseFlex\MediaStudio\Sharing\Shares;
use UseFlex\MediaStudio\Uploads\UploadSessions;

final class GuestUploadController
{
    public function __construct(
        private Shares $shares,
        private WorkspaceAccess $access,
        private UploadSessions $sessions,
    ) {}

    public function policy(Request $request, string $token)
    {
        [$share, $workspace] = $this->context($request, $token);
        $policy = $this->sessions->policy($workspace);
        $limit = GuestUploadPolicy::maxBytes($share);

        return response()->json([
            ...$policy,
            'accept' => implode(',', array_map(fn (string $ext) => '.'.$ext, GuestUploadPolicy::extensions($share, $workspace))),
            'maxBytes' => min($policy['maxBytes'], $limit),
            'ordinaryMaxBytes' => min($policy['ordinaryMaxBytes'], $limit),
            'multipartThresholdBytes' => null,
            'allowFolders' => $share->allow_upload_folders,
        ]);
    }

    public function store(Request $request, string $token, UploadAsset $uploads)
    {
        [$share, $workspace, $principal] = $this->context($request, $token);
        $limit = min($this->sessions->policy($workspace)['ordinaryMaxBytes'], GuestUploadPolicy::maxBytes($share));
        try {
            $data = $request->validate(['parent' => ['nullable', 'ulid'], 'file' => ['required', 'file', 'max:'.intdiv($limit, 1024)]]);
        } catch (ValidationException $error) {
            $error->redirectTo($this->shares->url($token));
            throw $error;
        }
        $this->admit($request, $share);
        $folder = $this->destination($share, $workspace, $principal, $data['parent'] ?? null);
        $recheck = $this->resolver($request, $token, $share, $folder->public_id);
        $clientKey = $request->header('Idempotency-Key') ?? $request->input('uploadKey') ?? (string) Str::ulid();
        abort_unless(is_string($clientKey) && preg_match('/\A[a-zA-Z0-9_-]{16,128}\z/', $clientKey), 422);
        $file = $data['file'];
        try {
            GuestUploadPolicy::assertName($share, $workspace, $file->getClientOriginalName());
            abort_if($file->getSize() > $limit, 422, 'File exceeds the upload limit.');
            $entry = $uploads->execute($workspace, $principal, $folder->id, $file, hash('sha256', $share->public_id.':'.$clientKey),
                beforePublish: fn () => $this->reserve($share, (int) $file->getSize()),
                workspaceResolver: $recheck, activityActor: new Principal('guest', $share->public_id));
        } catch (HttpException $error) {
            if ($request->expectsJson() || ! in_array($error->getStatusCode(), [409, 422], true)) {
                throw $error;
            }

            return redirect($this->shares->url($token).'?parent='.rawurlencode($folder->public_id))
                ->withErrors(['file' => __('media-studio::pages.guest_upload_failed')]);
        }

        if (! $request->expectsJson()) {
            return redirect($this->shares->url($token).'?parent='.rawurlencode($folder->public_id))
                ->with('media-studio-share-success', __('media-studio::pages.file_uploaded'));
        }

        return response()->json($this->entry($entry), 201);
    }

    public function folders(Request $request, string $token, ResolveFolders $folders)
    {
        [$share, $workspace, $principal] = $this->context($request, $token);
        abort_unless($share->allow_upload_folders, 403);
        $data = $request->validate(['parent' => ['nullable', 'ulid'], 'paths' => ['required', 'array', 'list', 'max:100'], 'paths.*' => ['required', 'string', 'max:4096']]);
        $parent = $this->destination($share, $workspace, $principal, $data['parent'] ?? null);
        $items = $folders->execute($principal, $workspace->public_id, $parent->public_id, $data['paths'],
            workspaceResolver: $this->resolver($request, $token, $share, $parent->public_id, folders: true),
            checkExisting: fn (object $row) => $this->shares->entry($share, $workspace, $principal, $row->public_id),
            reserveFolder: fn () => $this->reserve($share, null));

        return response()->json(['items' => $items]);
    }

    public function create(Request $request, string $token)
    {
        [$share, $workspace, $principal] = $this->context($request, $token);
        $data = $request->validate([
            'parent' => ['nullable', 'ulid'], 'name' => ['required', 'string', 'max:191'],
            'size' => ['required', 'integer', 'min:1', 'max:'.GuestUploadPolicy::maxBytes($share)],
            'key' => ['required', 'string', 'regex:/\A[a-zA-Z0-9_-]{16,128}\z/'],
        ]);
        GuestUploadPolicy::assertName($share, $workspace, $data['name']);
        $this->admit($request, $share);
        $folder = $this->destination($share, $workspace, $principal, $data['parent'] ?? null);
        $result = $this->sessions->create($principal, $workspace->public_id, [...$data, 'parent' => $folder->public_id],
            $this->scope($request, $share), $this->resolver($request, $token, $share, $folder->public_id));

        return response()->json($this->publicSession($result), 201);
    }

    public function status(Request $request, string $token, string $session)
    {
        [$row] = $this->session($request, $token, $session);

        return response()->json($this->publicSession($this->sessions->card($row)));
    }

    public function part(Request $request, string $token, string $session, int $part)
    {
        [, , $workspace, $principal, $scope, $resolve] = $this->session($request, $token, $session);
        $hash = $request->header('X-Part-SHA256');
        abort_if($hash !== null && ! preg_match('/\A[a-f0-9]{64}\z/', $hash), 422);
        $input = $request->getContent(true);
        try {
            $this->sessions->part($principal, $workspace->public_id, $session, $part, $input, $hash, $scope, $resolve);
        } finally {
            fclose($input);
        }

        return response()->noContent();
    }

    public function complete(Request $request, string $token, string $session)
    {
        [$row, $share, $workspace, $principal, $scope, $resolve] = $this->session($request, $token, $session);
        $entry = $this->sessions->complete($principal, $workspace->public_id, $session, $scope,
            authorizePublish: fn () => $this->reserve($share, (int) $row->size_bytes),
            workspaceResolver: $resolve, activityActor: new Principal('guest', $share->public_id));

        return response()->json($this->entry($entry), 201);
    }

    public function cancel(Request $request, string $token, string $session)
    {
        [, , $workspace, $principal, $scope, $resolve] = $this->session($request, $token, $session);
        $this->sessions->cancel($principal, $workspace->public_id, $session, $scope, $resolve);

        return response()->noContent();
    }

    private function context(Request $request, string $token): array
    {
        abort_unless(config('media-studio.sharing.guest_upload_enabled', false), 404);
        $context = $this->shares->context($request, $token);
        abort_unless($context[0]->allow_upload && $context[0]->kind === 'folder', 403);

        return $context;
    }

    private function session(Request $request, string $token, string $id): array
    {
        [$share, $workspace, $principal] = $this->context($request, $token);
        $scope = $this->scope($request, $share);
        $row = $this->sessions->resolve($principal, $workspace->public_id, $id, clientScope: $scope, workspaceResolver: fn () => $workspace);
        $parent = DB::table('fms_entries')->where('workspace_id', $workspace->id)->where('id', $row->parent_id)->value('public_id');
        abort_if($parent === null, 404);
        $this->destination($share, $workspace, $principal, $parent);

        return [$row, $share, $workspace, $principal, $scope, $this->resolver($request, $token, $share, $parent)];
    }

    private function destination(object $share, object $workspace, Principal $principal, ?string $parent): object
    {
        $parent ??= DB::table('fms_share_entries as s')->join('fms_entries as e', 'e.id', '=', 's.entry_id')
            ->where('s.share_id', $share->id)->where('e.workspace_id', $workspace->id)->whereNull('e.trashed_at')->value('e.public_id');
        abort_if($parent === null, 404);
        $folder = $this->shares->entry($share, $workspace, $principal, $parent);
        abort_unless($folder->kind === 'folder', 404);
        app(SourcePolicy::class)->managed($folder);

        return $folder;
    }

    private function resolver(Request $request, string $token, object $share, string $parent, bool $folders = false): callable
    {
        return function (bool $lock = false) use ($request, $token, $share, $parent, $folders): object {
            [$current, $workspace, $principal] = $this->context($request, $token);
            abort_unless((int) $current->revision === (int) $share->revision && (! $folders || $current->allow_upload_folders), 403);
            if ($lock) {
                $workspace = $this->access->resolveForWorker($principal, $workspace->public_id, TenantIdentity::fromWorkspace($workspace),
                    write: true, lock: true, operation: $folders ? 'folders.create' : 'uploads.create');
            }
            $this->destination($current, $workspace, $principal, $parent);

            return $workspace;
        };
    }

    private function reserve(object $share, ?int $bytes): void
    {
        $current = DB::table('fms_shares')->where('id', $share->id)->lockForUpdate()->first();
        abort_unless($current !== null && (int) $current->revision === (int) $share->revision && $current->allow_upload
            && $current->revoked_at === null && ($current->expires_at === null || strtotime($current->expires_at) > now()->getTimestamp()), 403);
        $update = DB::table('fms_shares')->where('id', $share->id);
        if ($bytes === null) {
            abort_if($current->guest_upload_folder_count >= max(0, (int) config('media-studio.sharing.guest_upload_max_folders', 250)), 422, 'This link has reached its folder upload limit.');
            $update->increment('guest_upload_folder_count');

            return;
        }
        $maxFiles = max(1, (int) config('media-studio.sharing.guest_upload_max_files', 1000));
        $maxBytes = max(1, (int) config('media-studio.sharing.guest_upload_max_total_bytes', 1073741824));
        abort_if($current->guest_upload_count >= $maxFiles || $bytes > $maxBytes - $current->guest_upload_bytes || $bytes > GuestUploadPolicy::maxBytes($current),
            422, 'This link has reached its upload limit.');
        $update->increment('guest_upload_count', 1, ['guest_upload_bytes' => $current->guest_upload_bytes + $bytes]);
    }

    private function admit(Request $request, object $share): void
    {
        $key = 'fms-share-upload:'.$share->public_id.':'.hash('sha256', (string) $request->ip());
        abort_if(RateLimiter::increment($key, 60) > 120, 429);
    }

    private function scope(Request $request, object $share): string
    {
        return hash('sha256', 'guest-share:'.$share->public_id.':'.$share->revision.':'.$request->session()->getId());
    }

    private function publicSession(array $session): array
    {
        if ($session['entry'] !== null) {
            $session['entry'] = array_intersect_key($session['entry'], ['id' => true, 'name' => true]);
        }

        return $session;
    }

    private function entry(object $entry): array
    {
        return ['id' => $entry->public_id, 'name' => $entry->name];
    }
}
