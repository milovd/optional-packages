<?php

declare(strict_types=1);

namespace Agovena\Extensions\WhmcsImporter;

use App\Agovena\Extensions\Contracts\Extension;
use App\Agovena\Extensions\ExtensionContext;

final class WhmcsImporterExtension implements Extension
{
    public function id(): string
    {
        return 'whmcs-importer';
    }

    public function register(ExtensionContext $context): void
    {
        // Cores before 0.1.0 have no import sources; the Extension then does nothing.
        if (method_exists($context, 'importSource')) {
            $context->importSource(app(WhmcsSource::class));
        }
    }
}
