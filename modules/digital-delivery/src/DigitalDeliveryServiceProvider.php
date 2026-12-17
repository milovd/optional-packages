<?php

declare(strict_types=1);

namespace Agovena\Modules\DigitalDelivery;

use Agovena\Modules\DigitalDelivery\Contributions\DigitalDeliveryGettingStartedStep;
use Agovena\Modules\DigitalDelivery\Webhooks\DigitalDeliveryWebhooks;
use App\Agovena\Admin\GettingStartedSteps;
use App\Agovena\Modules\Contracts\Module;
use Illuminate\Support\ServiceProvider;

final class DigitalDeliveryServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(DigitalDeliveryModule::class);
        $this->app->singleton(DigitalSecretFulfillmentService::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'digital-delivery');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'digital-delivery');
        // Core before the getting started registry adds this step itself.
        if (class_exists(GettingStartedSteps::class)) {
            app(GettingStartedSteps::class)->register(new DigitalDeliveryGettingStartedStep);
        }
        DigitalDeliveryWebhooks::register();
    }

    public function module(): Module
    {
        return $this->app->make(DigitalDeliveryModule::class);
    }
}
