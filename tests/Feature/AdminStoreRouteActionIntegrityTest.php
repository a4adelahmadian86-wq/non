<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class AdminStoreRouteActionIntegrityTest extends TestCase
{
    public function test_named_store_routes_resolve_to_existing_controller_actions(): void
    {
        $missingActions = [];

        foreach (Route::getRoutes() as $route) {
            $name = (string) ($route->getName() ?? '');
            if (! str_starts_with($name, 'admin.store.')) {
                continue;
            }

            $action = $route->getActionName();
            if ($action === 'Closure' || str_contains($action, '\\Closure')) {
                continue;
            }

            if (str_contains($action, '@')) {
                [$class, $method] = explode('@', $action, 2);
            } else {
                $class = $action;
                $method = '__invoke';
            }

            if (! class_exists($class) || ! method_exists($class, $method)) {
                $missingActions[] = $name.' -> '.$action;
            }
        }

        $this->assertSame([], $missingActions, 'Every named store route must point to an existing controller action.');
    }
}
