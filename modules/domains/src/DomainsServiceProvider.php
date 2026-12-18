<?php

declare(strict_types=1);

namespace Agovena\Modules\Domains;

use Agovena\Modules\Domains\Catalog\DomainNameOption;
use Agovena\Modules\Domains\Console\DetectExpiringDomainsCommand;
use Agovena\Modules\Domains\Console\RefreshDomainRegistrationsCommand;
use Agovena\Modules\Domains\Contributions\DomainsSourceImportTarget;
use Agovena\Modules\Domains\ProductProviders\DomainDnsProviderProductSource;
use Agovena\Modules\Domains\ProductProviders\DomainRegistrarProductSource;
use Agovena\Modules\Domains\Providers\DemoDnsProvider;
use Agovena\Modules\Domains\Providers\DemoDomainRegistrar;
use Agovena\Modules\Domains\Webhooks\DomainsWebhooks;
use App\Agovena\Catalog\Capabilities\ProductProviderRegistry;
use App\Agovena\Extensions\RuntimeRegistry;
use App\Agovena\Imports\Contracts\RollsBackSourceImports;
use App\Agovena\Imports\ImportTargets;
use App\Agovena\Modules\Contracts\Module;
use App\Models\ProductCapability;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

final class DomainsServiceProvider extends ServiceProvider
{
    private const OPTION_LISTENER = 'agovena.domains.domain-name-option-listener';

    public function register(): void
    {
        $this->app->singleton(DomainRegistrarRegistry::class);
        $this->app->singleton(DomainDnsProviderRegistry::class);
        $this->app->singleton(DomainsModule::class);
        $this->app->singleton(DomainService::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'domains');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'domains');
        $this->keepDomainNameOption();
        $registrars = app(DomainRegistrarRegistry::class);
        $dnsProviders = app(DomainDnsProviderRegistry::class);
        if (! $this->app->environment('production')) {
            // Demo adapters simulate registration; a production store must use a real registrar.
            $registrars->register(new DemoDomainRegistrar);
            $dnsProviders->register(new DemoDnsProvider);
        }
        app(RuntimeRegistry::class)->register($registrars);
        app(RuntimeRegistry::class)->register($dnsProviders);
        // Core before the product provider registry cannot list these itself; it falls back to reading the registries by class name.
        if (class_exists(ProductProviderRegistry::class)) {
            $productProviders = app(ProductProviderRegistry::class);
            $productProviders->register(app(DomainRegistrarProductSource::class));
            $productProviders->register(app(DomainDnsProviderProductSource::class));
        }
        // Cores that import from other platforms (0.1.0 and later) hand imported domains to this Module.
        if (class_exists(ImportTargets::class) && interface_exists(RollsBackSourceImports::class)) {
            app(ImportTargets::class)->register(new DomainsSourceImportTarget);
        }
        DomainsWebhooks::register();
        $this->commands([RefreshDomainRegistrationsCommand::class, DetectExpiringDomainsCommand::class]);
        $this->app->booted(function (): void {
            $this->app->make(Schedule::class)
                ->command('agovena:refresh-domain-registrations')
                ->everyFiveMinutes()
                ->withoutOverlapping();
            $this->app->make(Schedule::class)
                ->command('agovena:detect-expiring-domains')
                ->dailyAt('08:15')
                ->withoutOverlapping();
        });
    }

    public function module(): Module
    {
        return $this->app->make(DomainsModule::class);
    }

    /**
     * A domain product made or saved in the Admin gets its "domain_name" purchase option, so the
     * domain search can put the chosen name in the cart. Registered once per application: the
     * Module can boot again after a package change.
     */
    private function keepDomainNameOption(): void
    {
        if ($this->app->bound(self::OPTION_LISTENER)) {
            return;
        }
        $this->app->instance(self::OPTION_LISTENER, true);

        ProductCapability::saved(static function (ProductCapability $capability): void {
            if ($capability->capability === 'domain_registration') {
                app(DomainNameOption::class)->ensureFor((int) $capability->product_id);
            }
        });
    }
}
