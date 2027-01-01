<?php

namespace Tests\Feature;

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

class OpenApiTest extends TestCase
{
    public function test_every_api_route_is_documented(): void
    {
        $documented = [];
        foreach (Yaml::parseFile(base_path('docs/openapi.yaml'))['paths'] as $path => $operations) {
            foreach (array_intersect(array_keys($operations), ['get', 'post', 'put', 'patch', 'delete']) as $verb) {
                $documented[] = strtoupper($verb).' '.$path;
            }
        }

        $routes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn (RoutingRoute $route) => str_starts_with($route->uri(), 'api/v1/'))
            ->flatMap(fn (RoutingRoute $route) => array_map(
                fn ($verb) => $verb.' '.substr($route->uri(), strlen('api/v1')),
                array_diff($route->methods(), ['HEAD']),
            ))
            ->all();

        $this->assertEqualsCanonicalizing($routes, $documented);
    }
}
