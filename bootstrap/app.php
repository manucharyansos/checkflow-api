<?php
use Illuminate\Foundation\Application;
return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__ . "/../routes/api.php",
        commands: __DIR__ . "/../routes/console.php",
        health: "/up",
        // Clean web addresses (/today, /issues …): serve the built web app.
        then: function () {
            Illuminate\Support\Facades\Route::get("/{path?}", function () {
                $file = public_path("index.html");
                abort_unless(is_file($file), 404);
                return response()->file($file, ["Cache-Control" => "no-store"]);
            })->where("path", "^(?!api(/|$)|up$).*");
        },
    )
    ->withMiddleware(function ($m) {
        $m->redirectGuestsTo(fn() => null);
    })
    ->withProviders([Laravel\Sanctum\SanctumServiceProvider::class])
    ->withExceptions(function ($e) {
        $e->shouldRenderJsonWhen(fn() => true);
    })
    ->create();
