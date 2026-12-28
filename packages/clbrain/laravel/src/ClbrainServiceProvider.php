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
        $this->app->singleton(Brain::class, function ($app) {
            $config = (array) $app['config']->get('clbrain', []);
            // 0.3.0: settings the CLBrain Platform tab sent (setup call) are laid over .env.
            $config = Settings::apply($config, Settings::load($app['db'], $config['connection'] ?? null));
            $app['config']->set('clbrain', $config);

            return new Brain($app['db'], $config);
        });
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');
        if (strlen((string) config('clbrain.setup_key', '')) >= 32) {
            $this->loadRoutesFrom(__DIR__ . '/../routes/clbrain.php');
        }
        if (!$this->app->runningInConsole()) {
            return;
        }
        $this->publishes([__DIR__ . '/../config/clbrain.php' => config_path('clbrain.php')], 'clbrain-config');
        $this->commands([ClbrainCommand::class]);

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $brain = $this->app->make(Brain::class); // reads settings sent by the setup call too
            if (!config('clbrain.schedule', true) || (!$brain->configured() && !$brain->multi())) {
                return;
            }
            $schedule->command('clbrain send')->everyMinute()->withoutOverlapping()->runInBackground();
            $schedule->command('clbrain stuck')->dailyAt('07:00');
            $schedule->command('clbrain prune')->weekly();
        });
    }
}
