<?php

namespace Atannex\Matrix\Tests\Feature;

use Atannex\Matrix\Tests\TestCase;
use Illuminate\Support\Facades\Route;

class RoutesDisabledTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('matrix.routes.enabled', false);
    }

    public function test_no_route_is_registered_when_routes_are_off(): void
    {
        $this->assertFalse(Route::has('matrix.batch'));
        $this->assertFalse(Route::has('matrix.show'));
    }
}
