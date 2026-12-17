<?php

declare(strict_types=1);

namespace AgenticDev\Providers;

use AgenticDev\Console\ApplicationFactory;
use Illuminate\Console\Application as Artisan;
use Illuminate\Support\ServiceProvider;

/**
 * Découverte automatique Laravel : expose `php artisan agentic:<commande>`.
 * Ce fichier est le seul à dépendre de Laravel ; le Core et la CLI autonome n'en dépendent pas.
 */
final class AgenticServiceProvider extends ServiceProvider
{
    public function register(): void
    {
    }

    public function boot(): void
    {
        if (!$this->app->runningInConsole()) {
            return;
        }
        $base = static fn (): string => base_path();
        Artisan::starting(static function (Artisan $artisan) use ($base): void {
            foreach (ApplicationFactory::commands($base, 'agentic:') as $command) {
                method_exists($artisan, 'add') ? $artisan->add($command) : $artisan->addCommand($command);
            }
        });
    }
}
