<?php
use Illuminate\Foundation\Application;
return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__ . "/../routes/api.php",
        commands: __DIR__ . "/../routes/console.php",
        health: "/up",
    )
    ->withMiddleware(function ($m) {
        $m->redirectGuestsTo(fn() => null);
    })
    ->withProviders([Laravel\Sanctum\SanctumServiceProvider::class])
    ->withExceptions(function ($e) {
        $e->shouldRenderJsonWhen(fn() => true);
    })
    ->create();
