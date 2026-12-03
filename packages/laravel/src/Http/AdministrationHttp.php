<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Http;

use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use UseFlex\MediaStudio\Access\StudioPermissions;
use UseFlex\MediaStudio\Activity\ScopedCursor;
use UseFlex\MediaStudio\Identity\Principal;

abstract class AdministrationHttp
{
    protected const PAGE_SIZE = 40;

    public static function available(Request $request): bool
    {
        if (config('media-studio.administration.enabled') !== true) {
            return false;
        }
        $gate = config('media-studio.administration.host_gate');
        if ($gate !== null || config('media-studio.tenancy.resolver') !== null) {
            if (! is_string($gate) || $gate === '' || ! Gate::forUser($request->user())->allows($gate)) {
                return false;
            }
        }

        return app(StudioPermissions::class)->allows($request->user(), 'administration.view');
    }

    protected function authorize(Request $request): void
    {
        abort_unless(self::available($request), 403);
    }

    protected function page(Request $request, string $view, array $data, Builder|Closure $query, array $columns, callable $map, string|array $orderColumn = 'id'): JsonResponse
    {
        $filters = array_diff_key($data, ['cursor' => true]);
        $scope = new ScopedCursor('administration:'.$view.':'.Principal::fromUser($request->user())->key().':'.hash('sha256', json_encode($filters, JSON_THROW_ON_ERROR)));
        $cursor = $scope->decode($data['cursor'] ?? null);
        $query = $query instanceof Closure ? $query($cursor) : $query;
        foreach ((array) $orderColumn as $column) {
            $query->orderByDesc($column);
        }
        $page = $query->cursorPaginate(self::PAGE_SIZE, $columns, 'cursor', $cursor);

        return $this->json([
            'items' => array_map($map, $page->items()),
            'nextCursor' => $scope->encode($page->nextCursor()),
            'previousCursor' => $scope->encode($page->previousCursor()),
            'hasMore' => $page->hasMorePages(),
        ]);
    }

    protected function json(array $data): JsonResponse
    {
        return response()->json($data)->header('Cache-Control', 'private, no-store');
    }
}
