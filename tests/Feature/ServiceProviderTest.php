<?php

namespace Atannex\Matrix\Tests\Feature;

use Atannex\Matrix\Matrix;
use Atannex\Matrix\MatrixServiceProvider;
use Atannex\Matrix\Signals\ReactionSignal;
use Atannex\Matrix\Tests\TestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class ServiceProviderTest extends TestCase
{
    public function test_it_registers_the_engine_routes_and_commands(): void
    {
        $this->assertSame(app(Matrix::class), app(Matrix::class));
        $this->assertSame(app(Matrix::class)->signal(ReactionSignal::class), app(ReactionSignal::class));
        $this->assertSame('matrix_actor', config('matrix.cookie.name'));

        $this->assertTrue(Route::has('matrix.batch'));
        $this->assertSame('matrix/{token}/reactions', Route::getRoutes()->getByName('matrix.react')->uri());

        foreach (['matrix:install', 'matrix:recount', 'matrix:stats', 'matrix:signals', 'matrix:prune'] as $command) {
            $this->assertArrayHasKey($command, Artisan::all());
        }
    }

    public function test_it_publishes_config_migrations_and_the_client_under_their_own_names(): void
    {
        $paths = fn (string $tag) => array_map('basename', array_values(ServiceProvider::pathsToPublish(MatrixServiceProvider::class, $tag)));

        $this->assertSame(['matrix.php'], $paths('matrix-config'));
        $this->assertSame(['migrations'], $paths('matrix-migrations'), 'Published as a folder, so migration names stay the ones already run.');
        $this->assertSame(['matrix.js'], $paths('matrix-js'));
    }

    public function test_the_install_command_publishes_the_config_and_client(): void
    {
        $config = config_path('matrix.php');
        $client = resource_path('js/vendor/matrix.js');

        try {
            $this->artisan('matrix:install')
                ->expectsConfirmation('Would you like to run the migrations now?', 'no')
                ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
                ->assertSuccessful();

            $this->assertFileExists($config);
            $this->assertFileExists($client);
        } finally {
            @unlink($config);
            @unlink($client);
            @rmdir(dirname($client)); // only when empty
        }
    }
}
