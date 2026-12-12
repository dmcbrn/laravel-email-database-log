<?php

namespace Dmcbrn\LaravelEmailDatabaseLog;

use Dmcbrn\LaravelEmailDatabaseLog\Console\PruneEmailLog;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;
use Illuminate\Mail\Events\MessageSending;

class LaravelEmailDatabaseLogServiceProvider extends ServiceProvider
{

    public function register()
    {
//        $this->app->make('Dmcbrn\LaravelEmailDatabaseLog\EmailLogController');

        $this->app['events']->listen(MessageSending::class, EmailLogger::class);

        $this->loadViewsFrom(__DIR__ . '/../views','email-logger');

        $this->mergeConfigFrom(
            __DIR__ . '/../config/email_log.php', 'email_log'
        );
    }

    /**
     * Register any other events for your application.
     *
     * @return void
     */
    public function boot()
    {
        $this->loadRoutesFrom(__DIR__ . '/../routes/web.php');
        $this->loadRoutesFrom(__DIR__ . '/../routes/api.php');
        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');
        $this->publishes([
            __DIR__ . '/../config/email_log.php' => config_path('email_log.php'),
        ]);

        if ($this->app->runningInConsole()) {
            $this->commands([PruneEmailLog::class]);
        }

        //the automatic cleanup runs once a day, but only when EMAIL_LOG_MAX_AGE_DAYS or
        //EMAIL_LOG_MAX_SIZE_MB is set; it needs the app's scheduler (schedule:run)
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            if (PruneEmailLog::hasLimits()) {
                $schedule->command('email-log:prune')->dailyAt(PruneEmailLog::time());
            }
        });
    }
}
