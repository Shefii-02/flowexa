<?php

use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| /api/v1/app/* — the Flutter app's copy of the API
|--------------------------------------------------------------------------
| Runs after routes/api.php is loaded. Every route under /api/v1/… gets a twin at /api/v1/app/… with the SAME controller action, middleware and
| URL rules, so the app talks to one base URL (/api/v1/app) while the web app keeps /api/v1 untouched. Routes already written for the app
| (routes/app.php) are left as they are, and inbound webhooks are not mirrored (providers call those at their own fixed URLs).
| To give the app a different behaviour for one endpoint, define it in routes/app.php — that route is registered first and wins.
*/
$router = app('router');
$taken = [];
foreach ($router->getRoutes()->getRoutes() as $r) { $taken[implode('|', $r->methods()) . ' ' . $r->uri()] = true; }

foreach ($router->getRoutes()->getRoutes() as $route) {
    /** @var LaravelRoute $route */
    $uri = $route->uri();
    if (!str_starts_with($uri, 'api/v1/') || str_starts_with($uri, 'api/v1/app/') || preg_match('#^api/v1/(webhook/|(.+/)?webhook$)#', $uri)) { continue; }   // inbound provider webhooks stay at their own URLs

    $twin = 'api/v1/app/' . substr($uri, strlen('api/v1/'));
    if (isset($taken[implode('|', $route->methods()) . ' ' . $twin])) { continue; }   // already defined for the app on purpose

    $action = $route->getAction();
    unset($action['as'], $action['prefix']);   // the twin has no name of its own, and its URI is already complete
    $copy = $router->match(array_diff($route->methods(), ['HEAD']), $twin, $action);
    $copy->wheres = $route->wheres;
    $copy->defaults = $route->defaults;
}
