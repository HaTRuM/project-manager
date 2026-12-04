<?php

declare(strict_types=1);

namespace App\Http\Responses;

use Illuminate\Support\Facades\Password;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;
use Laravel\Fortify\Http\Responses\SuccessfulPasswordResetLinkRequestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Answers a failed reset-link request (unknown email, or a known one that
 * asked too recently) exactly like a successful one, so the form cannot be
 * used to find out which emails have an account.
 */
final class NeutralPasswordResetLinkResponse implements FailedPasswordResetLinkRequestResponse
{
    public function __construct(public readonly string $status) {}

    public function toResponse($request): Response
    {
        return (new SuccessfulPasswordResetLinkRequestResponse(Password::RESET_LINK_SENT))
            ->toResponse($request);
    }
}
