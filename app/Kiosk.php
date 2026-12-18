<?php
namespace App;

use Illuminate\Http\Request;

final class Kiosk
{
    public const SITES = ['Գրասենյակ', 'Արտադրամաս 1', 'Արտադրամաս 2'];

    public static function active(): bool
    {
        return auth()->user()->currentAccessToken()?->name === 'kiosk';
    }

    public function handle(Request $request, $next)
    {
        if (self::active()) {
            $route = $request->route()->uri();
            abort_unless($request->user()->role === 'worker' && (
                ($route === 'api/state' && !$request->filled('day')) ||
                $route === 'api/logout' ||
                ($route === 'api/runs/{id}' && in_array($request->input('action'), ['save','submit'], true))
            ), 403);
        }
        return $next($request);
    }
}
