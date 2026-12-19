<?php
namespace App;

use Illuminate\Http\Request;

final class Kiosk
{
    /** Sections shown on the kiosk: every site that has a checklist, in the order the admin created them. */
    public static function sites(): array
    {
        return \Illuminate\Support\Facades\DB::table('forms')->groupBy('site')
            ->orderByRaw('min(id)')->pluck('site')->all();
    }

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
