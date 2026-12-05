<?php

declare(strict_types=1);

namespace Atannex\Matrix;

use Atannex\Matrix\Console\PruneCommand;
use Atannex\Matrix\Console\RecountCommand;
use Atannex\Matrix\Console\SignalsCommand;
use Atannex\Matrix\Console\StatsCommand;
use Atannex\Matrix\Contracts\ResolvesActors;
use Atannex\Matrix\Listeners\ClaimGuestActivity;
use Atannex\Matrix\Signals\BookmarkSignal;
use Atannex\Matrix\Signals\ClickSignal;
use Atannex\Matrix\Signals\CommentSignal;
use Atannex\Matrix\Signals\FollowSignal;
use Atannex\Matrix\Signals\RatingSignal;
use Atannex\Matrix\Signals\ReactionSignal;
use Atannex\Matrix\Signals\ReadSignal;
use Atannex\Matrix\Signals\Registry;
use Atannex\Matrix\Signals\ReportSignal;
use Atannex\Matrix\Signals\ReviewSignal;
use Atannex\Matrix\Signals\ShareSignal;
use Atannex\Matrix\Signals\ViewSignal;
use Atannex\Matrix\Support\ActorResolver;
use Atannex\Matrix\Support\Counters;
use Atannex\Matrix\Support\Moderation;
use Atannex\Matrix\Support\Presenter;
use Atannex\Matrix\Support\Throttle;
use Atannex\Matrix\Support\Tokens;
use Illuminate\Auth\Events\Login;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Model;
use Spatie\LaravelPackageTools\Commands\InstallCommand;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

class MatrixServiceProvider extends PackageServiceProvider
{
    /**
     * The built-in signals, in recount order.
     *
     * @var array<int, class-string<Signals\Signal>>
     */
    public const SIGNALS = [
        ViewSignal::class,
        ReadSignal::class,
        ClickSignal::class,
        ShareSignal::class,
        ReactionSignal::class,
        RatingSignal::class,
        ReviewSignal::class,
        CommentSignal::class,
        BookmarkSignal::class,
        FollowSignal::class,
        ReportSignal::class,
    ];

    public function configurePackage(Package $package): void
    {
        $package
            ->name('matrix')
            ->hasConfigFile()
            ->hasRoute('matrix')
            ->hasCommands([
                RecountCommand::class,
                StatsCommand::class,
                SignalsCommand::class,
                PruneCommand::class,
            ])
            ->hasInstallCommand(fn (InstallCommand $command) => $command
                ->publishConfigFile()
                ->publish('js')
                ->askToRunMigrations()
                ->askToStarRepoOnGitHub('atannex/matrix'));
    }

    public function packageRegistered(): void
    {
        $this->app->singleton(Registry::class, fn () => new Registry(array_map(fn (string $class) => new $class, self::SIGNALS)));
        $this->app->singleton(Counters::class);
        $this->app->singleton(Moderation::class);
        $this->app->singleton(Throttle::class);
        $this->app->singleton(Tokens::class, fn ($app) => new Tokens((string) $app['config']->get('app.key')));
        $this->app->singleton(ResolvesActors::class, ActorResolver::class);
        $this->app->singleton(Matrix::class);
        $this->app->singleton(Presenter::class);

        // Built-in signals resolve to their registered instance.
        foreach (self::SIGNALS as $class) {
            $this->app->bind($class, fn ($app) => $app->make(Matrix::class)->signal($class));
        }
    }

    public function packageBooted(): void
    {
        // Migrations run from the package and publish under their own names:
        // package tools would publish them with new timestamps, and the same
        // migration would then run twice under two names.
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../database/migrations' => database_path('migrations')], 'matrix-migrations');
            $this->publishes([__DIR__.'/../resources/js/matrix.js' => resource_path('js/vendor/matrix.js')], 'matrix-js');
        }

        $this->forgetDeletedUsers();

        if (config('matrix.claim_on_login', true)) {
            $this->app->make(Dispatcher::class)->listen(Login::class, ClaimGuestActivity::class);
        }
    }

    /**
     * Before an account is deleted for good (the database would cascade or
     * null its rows behind the counters' back), clean up after it.
     */
    private function forgetDeletedUsers(): void
    {
        $model = config('matrix.user_model');

        if (! is_string($model) || ! class_exists($model) || ! is_subclass_of($model, Model::class)) {
            return;
        }

        $this->app->make(Dispatcher::class)->listen("eloquent.deleting: {$model}", function (Model $user) {
            $soft = method_exists($user, 'isForceDeleting') && ! $user->isForceDeleting();

            if (! $soft && config('matrix.cleanup_on_delete', true)) {
                $this->app->make(Matrix::class)->forgetUser($user->getKey());
            }
        });
    }
}
