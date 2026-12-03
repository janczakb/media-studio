<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use UseFlex\MediaStudio\Access\StudioPermissions;
use UseFlex\MediaStudio\Activity\GovernanceAudit;
use UseFlex\MediaStudio\Activity\ScopedCursor;
use UseFlex\MediaStudio\Library\FileCategories;
use UseFlex\MediaStudio\Mail\StudioMail;
use UseFlex\MediaStudio\Sharing\PinnedShareVersion;
use UseFlex\MediaStudio\Sharing\ShareEngagement;
use UseFlex\MediaStudio\Sharing\GuestUploadPolicy;
use UseFlex\MediaStudio\Sharing\Shares;
use UseFlex\MediaStudio\Uploads\AcceptedFiles;

final class SharingController
{
    public function __construct(private Shares $shares) {}

    public function index(Request $request, string $workspace): JsonResponse
    {
        [$w, $principal] = $this->shares->workspace($request, $workspace);
        $data = $request->validate([
            'status' => ['sometimes', 'in:active,expired,revoked,all'], 'kind' => ['sometimes', 'in:all,file,folder,selection'],
            'summary' => ['sometimes', 'boolean'], 'audience' => ['sometimes', 'in:link,invite'], 'entry' => ['sometimes', 'ulid'], 'visibility' => ['sometimes', 'in:share,publish'], 'mine' => ['sometimes', 'boolean'], 'limit' => ['sometimes', 'integer', 'min:1', 'max:60'],
            'cursor' => ['nullable', 'string', 'max:2048'],
        ]);
        $query = DB::table('fms_shares')->where('workspace_id', $w->id);
        $status = $data['status'] ?? 'active';
        if ($status === 'active') {
            $query->whereNull('revoked_at')->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()->utc()));
        } elseif ($status === 'expired') {
            $query->whereNull('revoked_at')->where('expires_at', '<=', now()->utc());
        } elseif ($status === 'revoked') {
            $query->whereNotNull('revoked_at');
        }
        if (($data['kind'] ?? 'all') !== 'all') {
            $query->where('kind', $data['kind']);
        }
        if (($data['mine'] ?? false) || $w->role === 'viewer') {
            $query->where('creator_key', $principal->key());
        }
        if (isset($data['audience'])) {
            $data['audience'] === 'invite' ? $query->whereNotNull('recipient_email') : $query->whereNull('recipient_email');
        }
        if (isset($data['visibility'])) {
            $query->where('visibility', $data['visibility']);
        }
        if (isset($data['entry'])) {
            $query->whereIn('id', DB::table('fms_share_entries as links')
                ->join('fms_entries as entry', 'entry.id', '=', 'links.entry_id')
                ->where('entry.workspace_id', $w->id)->where('entry.public_id', $data['entry'])->select('links.share_id'));
        }
        $scope = new ScopedCursor(implode(':', ['share-list', $w->public_id, $principal->key(), $w->role, $status, $data['kind'] ?? 'all', (int) ($data['mine'] ?? false), $data['entry'] ?? '', $data['visibility'] ?? '', $data['audience'] ?? '']));
        $page = $query->orderByDesc('id')->cursorPaginate($data['limit'] ?? 40, ['*'], 'cursor', $scope->decode($data['cursor'] ?? null));

        $summaries = collect();
        if ($data['summary'] ?? false) {
            $ids = array_map(fn (object $row): int => (int) $row->id, array_filter($page->items(), fn (object $row): bool => $row->collect_analytics && $this->shares->canEdit($w, $principal, $row)));
            if ($ids !== []) {
                $summaries = DB::table('fms_share_daily')->whereIn('share_id', $ids)->whereBetween('day', [now()->utc()->subDays(29)->toDateString(), now()->utc()->toDateString()])
                    ->selectRaw('share_id, SUM(visits) AS visits, MAX(last_visited_at) AS last_visited_at')
                    ->groupBy('share_id')->get()->keyBy('share_id');
            }
        }

        return $this->json([
            'items' => array_map(function (object $share) use ($w, $principal, $summaries, $data): array {
                $summary = $summaries->get($share->id);

                return [...$this->shares->card($w, $principal, $share), ...(($data['summary'] ?? false) && $share->collect_analytics && $this->shares->canEdit($w, $principal, $share)
                    ? ['visits30d' => (int) ($summary->visits ?? 0), 'lastVisitedAt' => empty($summary->last_visited_at) ? null : Carbon::parse($summary->last_visited_at, 'UTC')->toIso8601String()] : [])];
            }, $page->items()),
            'nextCursor' => $scope->encode($page->nextCursor()), 'previousCursor' => $scope->encode($page->previousCursor()),
            'hasMore' => $page->hasMorePages(), 'canManage' => in_array($w->role, ['owner', 'admin', 'editor'], true),
            'clientReviews' => config('media-studio.sharing.client_reviews', false)
                && app(StudioPermissions::class)->allows($request->user(), 'reviews.request', $w),
            'publishReviews' => config('media-studio.sharing.client_reviews', false)
                && app(StudioPermissions::class)->allows($request->user(), 'reviews.publish', $w),
        ]);
    }

    public function uploadOptions(Request $request, string $workspace): JsonResponse
    {
        abort_unless(config('media-studio.sharing.guest_upload_enabled', false), 404);
        [$w] = $this->shares->workspace($request, $workspace, write: true);

        $extensions = AcceptedFiles::extensions($w);
        $categories = [];
        foreach (FileCategories::EXTENSIONS as $category => $members) {
            foreach (array_intersect($members, $extensions) as $extension) {
                $categories[$extension] = $category;
            }
        }

        return $this->json(['extensions' => $extensions, 'categories' => (object) $categories]);
    }

    public function store(Request $request, string $workspace): JsonResponse
    {
        $data = $request->validate([
            ...$this->fields(), 'title' => ['required', 'string', 'max:160'],
            'entryIds' => ['required', 'array', 'list', 'min:1', 'max:'.max(1, min(120, (int) config('media-studio.sharing.max_items', 120)))],
            'entryIds.*' => ['required', 'ulid', 'distinct'],
            'recipientPermission' => ['sometimes', 'in:view,comment,edit'],
        ]);
        $result = DB::transaction(function () use ($request, $workspace, $data): array {
            [$w, $principal] = $this->shares->workspace($request, $workspace, write: true, lock: true);

            return $this->shares->create($w, $principal, $data);
        });

        return $this->json($result, 201);
    }

    public function update(Request $request, string $workspace, string $share): JsonResponse
    {
        $data = $request->validate([...$this->fields(), 'revision' => ['required', 'integer', 'min:1'], 'unpublish' => ['sometimes', 'boolean'], 'revoked' => ['sometimes', 'boolean'], 'recipientPermission' => ['sometimes', 'nullable', 'in:view,comment,edit']]);
        $result = DB::transaction(function () use ($request, $workspace, $share, $data): array {
            [$w, $principal] = $this->shares->workspace($request, $workspace, write: true, lock: true);
            $row = $this->shares->record($w, $share);
            $this->shares->editable($w, $principal, $row, (int) $data['revision']);
            if ($row->pinned_version_id !== null) {
                abort_if(array_key_exists('recipientPermission', $data) || ($data['allowArchive'] ?? false) || ($data['allowCopy'] ?? false) || ($data['allowUpload'] ?? false), 422);
            }
            $values = ['revision' => $row->revision + 1, 'updated_at' => now()];
            foreach (['title' => 'title', 'allowDownload' => 'allow_download', 'allowArchive' => 'allow_archive', 'allowUpload' => 'allow_upload', 'collectAnalytics' => 'collect_analytics', 'allowIndexing' => 'allow_indexing', 'allowCopy' => 'allow_copy'] as $key => $column) {
                if (array_key_exists($key, $data)) {
                    $values[$column] = $data[$key];
                }
            }
            if (array_key_exists('uploadPolicy', $data)) {
                GuestUploadPolicy::validateWorkspaceExtensions($w, $data['uploadPolicy']);
                $values['guest_upload_policy'] = isset($data['uploadPolicy']) ? json_encode($data['uploadPolicy'], JSON_THROW_ON_ERROR) : null;
            }
            if (array_key_exists('recipientPermission', $data)) {
                abort_if($row->visibility !== 'share', 422);
                $values['recipient_permission'] = $data['recipientPermission'];
            }
            if ($data['allowUpload'] ?? false) {
                $roots = DB::table('fms_share_entries as s')->join('fms_entries as e', 'e.id', '=', 's.entry_id')->where('s.share_id', $row->id)->whereNull('e.trashed_at')->select('e.*')->get();
                abort_unless(config('media-studio.sharing.guest_upload_enabled', false) && $roots->count() === 1 && $roots->first()->kind === 'folder' && $roots->first()->source_kind === 'managed' && count($this->shares->accessible($w, $principal, $roots->all())) === 1, 422, 'Guest uploads require one managed folder.');
            }
            if (! ($data['allowDownload'] ?? $row->allow_download)) {
                $values['allow_archive'] = false;
                $values['allow_copy'] = false;
            }
            if (array_key_exists('password', $data)) {
                $values['password_hash'] = $data['password'] === null ? null : Shares::hashPassword($data['password']);
            }
            if ($row->visibility !== 'publish') {
                $values['allow_copy'] = false;
            }
            if ($row->recipient_email !== null || $row->visibility !== 'publish' || ($values['password_hash'] ?? (array_key_exists('password', $data) ? null : $row->password_hash)) !== null) {
                $values['allow_indexing'] = false;
            }
            if (array_key_exists('expiresAt', $data)) {
                $values['expires_at'] = $data['expiresAt'] === null ? null : Carbon::parse($data['expiresAt'])->utc();
            }
            if (array_key_exists('revoked', $data)) {
                $values['revoked_at'] = $data['revoked'] ? now() : null;
            }
            if ($data['unpublish'] ?? false) {
                abort_unless($row->visibility === 'publish', 422, 'Only published links can be unpublished.');
                // Removing publication also revokes its public URL. It must not
                // silently become a still-accessible ordinary share link.
                $values['visibility'] = 'share';
                $values['revoked_at'] = now();
                $values['allow_indexing'] = false;
                $values['allow_copy'] = false;
            }
            DB::table('fms_shares')->where('id', $row->id)->update($values);

            return $this->shares->card($w, $principal, $this->shares->record($w, $share));
        });

        return $this->json($result);
    }

    public function rotate(Request $request, string $workspace, string $share): JsonResponse
    {
        $data = $request->validate(['revision' => ['required', 'integer', 'min:1']]);
        $result = DB::transaction(function () use ($request, $workspace, $share, $data): array {
            [$w, $principal] = $this->shares->workspace($request, $workspace, write: true, lock: true);
            $row = $this->shares->record($w, $share);
            $this->shares->editable($w, $principal, $row, (int) $data['revision']);
            $token = bin2hex(random_bytes(32));
            DB::table('fms_shares')->where('id', $row->id)->update(['token_hash' => hash('sha256', $token), 'encrypted_token' => Crypt::encryptString($token), 'revision' => $row->revision + 1, 'updated_at' => now()]);

            return [...$this->shares->card($w, $principal, $this->shares->record($w, $share)), 'url' => $this->shares->url($token)];
        });

        return $this->json($result);
    }

    public function invite(Request $request, string $workspace): JsonResponse
    {
        $data = $request->validate([
            'emails' => ['required', 'array', 'list', 'min:1', 'max:10'],
            'emails.*' => ['required', 'string', 'email:rfc', 'max:254'],
            'permission' => ['required', 'in:view,comment,edit,review'],
            'expiresAt' => ['sometimes', 'nullable', 'date', 'after:now'],
            'title' => ['required', 'string', 'max:160'],
            'entryIds' => ['required', 'array', 'list', 'min:1', 'max:'.max(1, min(120, (int) config('media-studio.sharing.max_items', 120)))],
            'entryIds.*' => ['required', 'ulid', 'distinct'],
        ]);
        if ($data['permission'] === 'review') {
            abort_unless(config('media-studio.sharing.client_reviews', false), 403);
            abort_unless(isset($data['expiresAt']), 422, 'A review deadline is required.');
        }
        [$w, $principal] = $this->shares->workspace($request, $workspace, write: true);
        abort_if(RateLimiter::increment('fms-share-invite:'.$w->id.':'.$principal->key(), 60) > 5, 429);
        $emails = array_values(array_unique(array_map(fn (string $email): string => mb_strtolower(trim($email)), $data['emails'])));
        $links = DB::transaction(function () use ($request, $workspace, $data, $emails): array {
            [$w, $principal] = $this->shares->workspace($request, $workspace, write: true, lock: true);

            if ($data['permission'] === 'review') {
                app(StudioPermissions::class)->authorize($request->user(), 'reviews.request', $w);
            }

            return array_map(fn (string $email): array => $this->shares->create($w, $principal, [
                ...$data, 'recipientEmail' => $email, 'recipientPermission' => $data['permission'],
            ]), $emails);
        });
        $failed = [];
        foreach ($links as $link) {
            try {
                StudioMail::raw(
                    __('media-studio::pages.collection_invitation_email', ['url' => $link['url']]),
                    fn ($message) => $message->to($link['recipientEmail'])->subject(__('media-studio::pages.collection_invitation_subject')),
                );
            } catch (TransportExceptionInterface $error) {
                report($error);
                $failed[] = $link['recipientEmail'];
            }
        }

        return $this->json(['items' => array_map(fn (array $link) => Arr::except($link, 'url'), $links), 'failed' => $failed], 201);
    }

    public function publishReview(Request $request, string $workspace, string $share): JsonResponse
    {
        abort_unless(config('media-studio.sharing.client_reviews', false), 404);
        $link = DB::transaction(function () use ($request, $workspace, $share): array {
            [$w, $principal] = $this->shares->workspace($request, $workspace, write: true, lock: true);
            app(StudioPermissions::class)->authorize($request->user(), 'reviews.publish', $w);
            $review = $this->shares->record($w, $share);
            abort_unless($this->shares->canEdit($w, $principal, $review), 403);
            abort_unless($review->recipient_permission === 'review' && $review->revoked_at === null && $review->review_decision === 'approved', 409, 'An approved review is required.');
            abort_unless($review->review_publication_id === null, 409, 'This review has already been published.');
            $entry = DB::table('fms_share_entries as se')->join('fms_entries as e', 'e.id', '=', 'se.entry_id')
                ->where('se.share_id', $review->id)->where('e.workspace_id', $w->id)->first(['e.public_id', 'e.id']);
            abort_unless($entry !== null && PinnedShareVersion::find($review, $entry) !== null, 409);
            $link = $this->shares->create($w, $principal, [
                'title' => $review->title, 'entryIds' => [$entry->public_id],
                'visibility' => 'publish', 'pinnedVersionId' => $review->pinned_version_id,
            ]);
            DB::table('fms_shares')->where('id', $review->id)->update(['review_publication_id' => $link['id']]);
            app(GovernanceAudit::class)->record($w, $principal, 'review.published', 'share', $review->public_id, [
                'versionId' => $review->pinned_version_id, 'publicationId' => $link['id'],
            ]);

            return $link;
        }, 3);

        return $this->json($link, 201);
    }

    public function link(Request $request, string $workspace, string $share): JsonResponse
    {
        [$w, $principal] = $this->shares->workspace($request, $workspace, write: true);
        $row = $this->shares->record($w, $share);
        abort_unless($this->shares->canEdit($w, $principal, $row), 403);
        abort_if($row->encrypted_token === null || $row->revoked_at !== null, 404);
        $token = Crypt::decryptString($row->encrypted_token);
        abort_unless(hash_equals($row->token_hash, hash('sha256', $token)), 404);

        return $this->json(['url' => $this->shares->url($token)]);
    }

    public function analytics(Request $request, string $workspace, string $share, ShareEngagement $engagement): JsonResponse
    {
        $input = $request->validate(['days' => ['sometimes', 'integer', 'in:7,30,90']]);
        [$w, $principal] = $this->shares->workspace($request, $workspace);
        $row = $this->shares->record($w, $share);
        abort_unless($this->shares->canEdit($w, $principal, $row), 403);

        return $this->json($engagement->report($row, (int) ($input['days'] ?? 30)));
    }

    public function destroy(Request $request, string $workspace, string $share): JsonResponse
    {
        $data = $request->validate(['revision' => ['required', 'integer', 'min:1']]);
        DB::transaction(function () use ($request, $workspace, $share, $data): void {
            [$w, $principal] = $this->shares->workspace($request, $workspace, write: true, lock: true);
            $row = $this->shares->record($w, $share);
            $this->shares->editable($w, $principal, $row, (int) $data['revision']);
            DB::table('fms_shares')->where('id', $row->id)->delete();
        });

        return $this->json(['deleted' => true]);
    }

    public function roots(Request $request, string $workspace, string $share): JsonResponse
    {
        [$w, $principal] = $this->shares->workspace($request, $workspace);
        $row = $this->shares->record($w, $share);
        abort_unless($this->shares->canEdit($w, $principal, $row), 403);
        $roots = DB::table('fms_share_entries as s')->join('fms_entries as e', 'e.id', '=', 's.entry_id')
            ->where('s.share_id', $row->id)->where('e.workspace_id', $w->id)->whereNull('e.trashed_at')->orderBy('s.position')->limit(120)->select('e.*')->get();

        return $this->json(['items' => array_map(fn (object $entry): array => ['id' => $entry->public_id, 'name' => $entry->name, 'kind' => $entry->kind], $this->shares->accessible($w, $principal, $roots->all()))]);
    }

    private function fields(): array
    {
        return [...GuestUploadPolicy::rules(), 'title' => ['sometimes', 'required', 'string', 'max:160'], 'allowDownload' => ['sometimes', 'boolean'], 'allowArchive' => ['sometimes', 'boolean'], 'allowUpload' => ['sometimes', 'boolean'],
            'visibility' => ['sometimes', 'in:share,publish'], 'collectAnalytics' => ['sometimes', 'boolean'], 'allowIndexing' => ['sometimes', 'boolean'], 'allowCopy' => ['sometimes', 'boolean'],
            'password' => ['sometimes', 'nullable', 'string', 'min:8', 'max:128'],
            'expiresAt' => ['sometimes', 'nullable', 'date', 'after:now']];
    }

    private function json(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status)->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer')->header('X-Robots-Tag', 'noindex, nofollow');
    }
}
