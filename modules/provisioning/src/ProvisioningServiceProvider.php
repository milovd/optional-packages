<?php

declare(strict_types=1);

namespace Agovena\Modules\Provisioning;

use Agovena\Modules\Provisioning\Console\RecoverPlanChangeCompensationsCommand;
use Agovena\Modules\Provisioning\Contributions\ProvisioningActiveServiceCount;
use Agovena\Modules\Provisioning\Contributions\ProvisioningGettingStartedStep;
use Agovena\Modules\Provisioning\Contributions\ProvisioningImportTarget;
use Agovena\Modules\Provisioning\Contributions\ProvisioningSourceImportTarget;
use Agovena\Modules\Provisioning\Contributions\ProvisioningSubscriptionServices;
use Agovena\Modules\Provisioning\Webhooks\ProvisioningWebhooks;
use App\Agovena\Admin\ActiveServiceCounts;
use App\Agovena\Admin\GettingStartedSteps;
use App\Agovena\Imports\Contracts\RollsBackSourceImports;
use App\Agovena\Imports\ImportTargets;
use App\Agovena\Modules\Contracts\Module;
use App\Agovena\Provisioning\Contracts\PollsProvisionedInstances;
use App\Agovena\Provisioning\Contracts\ResolvesProvisionedServices;
use App\Agovena\Recurring\SubscriptionResources;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

final class ProvisioningServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ProvisioningModule::class);
        $this->app->singleton(ProvisioningService::class);
        $this->app->singleton(ProvisioningInstanceMutex::class);
        $this->app->singleton(ServiceInstanceRuntimeSecretStore::class);
        $this->app->singleton(PlanChangeCompensationJournal::class);
        $this->app->singleton(PlanChangeCompensationRecovery::class);
        $this->app->bind(ResolvesProvisionedServices::class, EloquentProvisionedServiceResolver::class);
        $this->app->bind(PollsProvisionedInstances::class, ProvisioningService::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'provisioning');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'provisioning');
        // Core before these registries reads the service_instances table and imports service instances itself instead.
        if (class_exists(ActiveServiceCounts::class)) {
            app(ActiveServiceCounts::class)->register(new ProvisioningActiveServiceCount);
        }
        if (class_exists(GettingStartedSteps::class)) {
            app(GettingStartedSteps::class)->register(new ProvisioningGettingStartedStep);
        }
        if (class_exists(SubscriptionResources::class)) {
            app(SubscriptionResources::class)->register(new ProvisioningSubscriptionServices);
        }
        if (class_exists(ImportTargets::class)) {
            // A Core that imports from other platforms can also roll back what such an import created.
            app(ImportTargets::class)->register(interface_exists(RollsBackSourceImports::class)
                ? new ProvisioningSourceImportTarget
                : new ProvisioningImportTarget);
        }
        ProvisioningWebhooks::register();
        $this->commands([RecoverPlanChangeCompensationsCommand::class]);
        $this->app->booted(function (): void {
            $this->app->make(Schedule::class)
                ->command('agovena:recover-plan-change-compensations')
                ->everyMinute();
        });
    }

    public function module(): Module
    {
        return $this->app->make(ProvisioningModule::class);
    }
}
