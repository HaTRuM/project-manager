<?php

declare(strict_types=1);

namespace App\Modules\Clients\Http\Controllers\Widget;

use Illuminate\Http\Response;

/** Serves the embeddable widget script at a stable URL (/widget/v1.js). */
final class WidgetScriptController
{
    public function __invoke(): Response
    {
        $js = (string) file_get_contents(resource_path('widget/aims-widget-v1.js'));

        return new Response($js, 200, [
            'Content-Type' => 'application/javascript; charset=UTF-8',
            'Cache-Control' => 'public, max-age=3600',
            'Access-Control-Allow-Origin' => '*',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
