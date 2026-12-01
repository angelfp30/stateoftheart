<?php

namespace App\Providers;

use App\Services\FileSearch\FileSearchTrial;
use App\Services\FileSearch\FileSearchTrialWorker;
use App\Services\Operations\SupervisedTrialRuntime;
use App\Services\Operations\SystemdWorkerBoundary;
use App\Services\Operations\WebAnalysisApproval;
use App\Support\TestingDatabaseGuard;
use Carbon\CarbonImmutable;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(WebAnalysisApproval::class, fn () => WebAnalysisApproval::installed());
        $this->app->singleton(FileSearchTrial::class);
        $this->app->singleton(FileSearchTrialWorker::class);
        $this->app->singleton(SystemdWorkerBoundary::class);
        $this->app->singleton(SupervisedTrialRuntime::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if (! $this->app->environment('testing')) {
            SupervisedTrialRuntime::closeDefaults(); // Discard stale enabled flags/keys from older caches, including FPM.
        }
        $this->configureDefaults();
        $this->app->setLocale('es');
        config(['app.name' => 'State of the Art']);

        if ($this->app->environment('testing')) {
            $application = $this->app;
            if (! $application instanceof Application) {
                throw new \RuntimeException('Testing requires a Laravel application.');
            }
            TestingDatabaseGuard::assertSafe($application);
            $kernel = $application->make(ConsoleKernel::class);
            // Laravel disables these events in testing by default. The guard
            // must also protect programmatic Artisan calls and --database.
            $kernel->rerouteSymfonyCommandEvents();
            Event::listen(CommandStarting::class, function (CommandStarting $event) use ($application): void {
                if (str_starts_with($event->command, 'migrate') || in_array($event->command, ['db:wipe', 'db:seed'], true)) {
                    $connection = $event->input->getOptions()['database'] ?? null;
                    if ($connection !== null && ! is_string($connection)) {
                        throw new \RuntimeException('Only the authorized testing connection is allowed.');
                    }
                    TestingDatabaseGuard::assertSafe($application, $connection);
                }
            });
        }
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): Password => Password::min(8)->mixedCase()->numbers());
    }
}
