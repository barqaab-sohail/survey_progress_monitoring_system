<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$actor = App\Models\User::where('role', 'super_admin')->firstOrFail();
Illuminate\Support\Facades\Auth::setUser($actor);
$request = Illuminate\Http\Request::create('/mdb-workflow', 'GET');
$request->setUserResolver(fn () => $actor);
$request->setLaravelSession($app->make('session')->driver());
$route = $app->make('router')->getRoutes()->match($request);
$request->setRouteResolver(fn () => $route);
$app->instance('request', $request);
Illuminate\Support\Facades\View::share('errors', new Illuminate\Support\ViewErrorBag);
$started = microtime(true);
$view = $app->make(App\Http\Controllers\MdbWorkflowController::class)->index($request);
$html = $view->render();
echo json_encode(['rendered' => str_contains($html, 'Validation checks'), 'batches_on_page' => $view->getData()['batches']->count(),
    'elapsed_seconds' => round(microtime(true) - $started, 2), 'peak_memory_mb' => round(memory_get_peak_usage(true) / 1048576, 1)], JSON_PRETTY_PRINT), PHP_EOL;
