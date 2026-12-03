<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use UseFlex\MediaStudio\Comments\FileComments;

final class CommentsController
{
    public function __construct(private FileComments $comments) {}

    public function index(Request $request, string $workspace, string $entry): JsonResponse
    {
        $data = $request->validate(['filter' => 'nullable|in:all,open,resolved', 'anchorVersion' => 'nullable|ulid', 'cursor' => 'nullable|string|max:4096']);

        return response()->json($this->comments->index($request->user(), $workspace, $entry, $data))->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, string $workspace, string $entry): JsonResponse
    {
        $data = $request->validate(['body' => 'required|string|max:5000', 'anchor' => 'sometimes|array:versionId,x,y', 'anchor.versionId' => 'required_with:anchor|ulid', 'anchor.x' => 'required_with:anchor|integer|min:0|max:1000', 'anchor.y' => 'required_with:anchor|integer|min:0|max:1000', 'document' => 'sometimes|string|json|max:50000', 'mentions' => 'sometimes|array|max:10', 'mentions.*' => ['string', 'regex:/\A[0-9]{1,20}\z/', 'distinct'], 'key' => 'required|string|min:16|max:100']);

        return response()->json($this->comments->store($request->user(), $workspace, $entry, $data), 201)->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request, string $workspace, string $entry, string $comment): JsonResponse
    {
        $data = $request->validate(['revision' => 'required|integer|min:1', 'body' => 'required_with:mentions|sometimes|required|string|max:5000', 'document' => 'sometimes|string|json|max:50000', 'mentions' => 'sometimes|array|max:10', 'mentions.*' => ['string', 'regex:/\A[0-9]{1,20}\z/', 'distinct'], 'resolved' => 'sometimes|boolean', 'delete' => 'sometimes|boolean']);

        return response()->json($this->comments->update($request->user(), $workspace, $entry, $comment, $data))->header('Cache-Control', 'private, no-store');
    }

    public function mentions(Request $request, string $workspace, string $entry): JsonResponse
    {
        $data = $request->validate(['search' => 'nullable|string|max:100']);

        return response()->json($this->comments->mentions($request->user(), $workspace, $entry, $data))->header('Cache-Control', 'private, no-store');
    }
}
