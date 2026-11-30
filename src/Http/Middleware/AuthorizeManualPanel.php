<?php

declare(strict_types=1);

namespace Tahseel\Http\Middleware;

use Closure;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The panel decides who gets paid. It stays closed unless the application names
 * the ability that opens it, and a request with no signed-in user never passes,
 * whatever the ability says.
 */
final class AuthorizeManualPanel
{
    public function __construct(private readonly Gate $gate) {}

    public function handle(Request $request, Closure $next): Response
    {
        $ability = config('tahseel.drivers.manual.panel.ability');
        $user = $request->user();

        if (! is_string($ability) || trim($ability) === '' || $user === null || ! $this->gate->forUser($user)->allows($ability)) {
            abort(403);
        }

        return $next($request);
    }
}
