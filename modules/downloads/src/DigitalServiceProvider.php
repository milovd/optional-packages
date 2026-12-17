<?php

declare(strict_types=1);

namespace Agovena\Modules\Digital;

use Agovena\Modules\Digital\Contributions\DownloadsGettingStartedStep;
use Agovena\Modules\Digital\Webhooks\DownloadsWebhooks;
use App\Agovena\Admin\GettingStartedSteps;
use App\Agovena\Modules\Contracts\Module;
use Illuminate\Support\ServiceProvider;

final class DigitalServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(DigitalModule::class);
        $this->app->singleton(DigitalDeliveryService::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'digital');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'digital');
        // Core before the getting started registry adds this step itself.
        if (class_exists(GettingStartedSteps::class)) {
            app(GettingStartedSteps::class)->register(new DownloadsGettingStartedStep);
        }
        DownloadsWebhooks::register();
    }

    public function module(): Module
    {
        return $this->app->make(DigitalModule::class);
    }
}
