<?php

declare(strict_types=1);

namespace Agovena\Modules\Domains\ProductProviders;

use Agovena\Modules\Domains\Contracts\DomainDnsProvider;
use Agovena\Modules\Domains\DomainDnsProviderRegistry;
use App\Agovena\Catalog\Capabilities\ProductProviderOption;
use App\Agovena\Catalog\Capabilities\ProductProviderRegistry;
use App\Agovena\Catalog\Contracts\ProductProviderSource;
use App\Agovena\Extensions\ExtensionConfigurationStatus;

/**
 * Offers the registered DNS providers to the Core product form.
 */
final class DomainDnsProviderProductSource implements ProductProviderSource
{
    public function __construct(
        private readonly DomainDnsProviderRegistry $providers,
        private readonly ExtensionConfigurationStatus $configuration,
    ) {}

    public function kind(): string
    {
        return ProductProviderRegistry::DOMAIN_DNS_PROVIDER;
    }

    public function options(): array
    {
        return array_values(array_map(
            fn (DomainDnsProvider $provider): ProductProviderOption => new ProductProviderOption(
                key: $provider->key(),
                capabilities: array_values(array_map('strval', $provider->capabilities())),
                configured: $this->configuration->runtimeIsConfigured($provider),
            ),
            $this->providers->all(),
        ));
    }
}
