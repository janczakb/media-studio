<?php

namespace UseFlex\MediaStudio\Standalone;

use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;
use Laravel\Fortify\Contracts\SuccessfulPasswordResetLinkRequestResponse;

final class ResetLinkResponse implements FailedPasswordResetLinkRequestResponse, SuccessfulPasswordResetLinkRequestResponse
{
    public function __construct(public ?string $status = null) {}

    public function toResponse($request)
    {
        $message = __('media-studio::pages.password_reset_sent');

        return $request->wantsJson() ? response()->json(['message' => $message], 202) : back()->with('status', $message);
    }
}
