<?php
declare(strict_types=1);

namespace CLBrain\Laravel;

use CLBrain\Laravel\Console\ClbrainCommand;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

final class ClbrainServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/clbrain.php', 'clbrain');
        $this->app->singleton(Brain::class, fn ($app) => new Brain($app['db'], (array) $app['config']->get('clbrain', [])));
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');
        if (!$this->app->runningInConsole()) {
            return;
        }
        $this->publishes([__DIR__ . '/../config/clbrain.php' => config_path('clbrain.php')], 'clbrain-config');
        $this->commands([ClbrainCommand::class]);

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            if (!config('clbrain.schedule', true) || trim((string) config('clbrain.url', '')) === '') {
                return;
            }
            $schedule->command('clbrain send')->everyMinute()->withoutOverlapping()->runInBackground();
            $schedule->command('clbrain stuck')->dailyAt('07:00');
            $schedule->command('clbrain prune')->weekly();
        });
    }
}
