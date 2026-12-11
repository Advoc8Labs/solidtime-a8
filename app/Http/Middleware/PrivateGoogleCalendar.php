<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Telescope\Telescope;
use STS\FilamentImpersonate\ImpersonateManager;
use Symfony\Component\HttpFoundation\Response;

class PrivateGoogleCalendar
{
    public function handle(Request $request, Closure $next): Response
    {
        // Calendar payloads, OAuth codes and tokens must never enter Telescope.
        if (class_exists(Telescope::class)) {
            Telescope::stopRecording();
        }
        abort_unless(config('services.google_calendar.enabled'), 404);
        abort_if(app(ImpersonateManager::class)->isImpersonating(), 403);
        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
