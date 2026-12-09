<?php

declare(strict_types=1);

namespace Agovena\Modules\Domains\ProductProviders;

use Agovena\Modules\Domains\Contracts\DomainRegistrar;
use Agovena\Modules\Domains\DomainRegistrarRegistry;
use App\Agovena\Catalog\Capabilities\ProductProviderOption;
use App\Agovena\Catalog\Capabilities\ProductProviderRegistry;
use App\Agovena\Catalog\Contracts\ProductProviderSource;
use App\Agovena\Extensions\ExtensionConfigurationStatus;

/**
 * Offers the registered domain registrars to the Core product form.
 */
final class DomainRegistrarProductSource implements ProductProviderSource
{
    public function __construct(
        private readonly DomainRegistrarRegistry $registrars,
        private readonly ExtensionConfigurationStatus $configuration,
    ) {}

    public function kind(): string
    {
        return ProductProviderRegistry::DOMAIN_REGISTRAR;
    }

    public function options(): array
    {
        return array_values(array_map(
            fn (DomainRegistrar $registrar): ProductProviderOption => new ProductProviderOption(
                key: $registrar->key(),
                capabilities: array_values(array_map('strval', $registrar->capabilities())),
                configured: $this->configuration->runtimeIsConfigured($registrar),
            ),
            $this->registrars->all(),
        ));
    }
}
