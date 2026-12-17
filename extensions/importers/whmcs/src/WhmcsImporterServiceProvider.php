<?php

declare(strict_types=1);

namespace Agovena\Extensions\WhmcsImporter;

use App\Agovena\Extensions\Contracts\Extension;
use Illuminate\Support\ServiceProvider;

final class WhmcsImporterServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(WhmcsImporterExtension::class);
        $this->app->bindIf(WhmcsSource::class, static fn (): WhmcsSource => new WhmcsSource);
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(dirname(__DIR__).DIRECTORY_SEPARATOR.'lang', 'whmcs-importer');
    }

    public function extension(): Extension
    {
        return $this->app->make(WhmcsImporterExtension::class);
    }
}
