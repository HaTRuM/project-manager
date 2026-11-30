<?php

declare(strict_types=1);

namespace App\Modules\Clients\Support;

use Inertia\Inertia;

/** Flash a toast the frontend shows (resources/js/lib/flashToast.ts). */
final class Toast
{
    public static function success(string $message): void
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);
    }

    public static function warning(string $message): void
    {
        Inertia::flash('toast', ['type' => 'warning', 'message' => $message]);
    }
}
