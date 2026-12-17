<?php

declare(strict_types=1);

namespace Agovena\Extensions\PaymenterImporter;

use App\Agovena\Extensions\Contracts\Extension;
use Illuminate\Support\ServiceProvider;

final class PaymenterImporterServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(PaymenterImporterExtension::class);
        $this->app->bindIf(PaymenterSource::class, static fn (): PaymenterSource => new PaymenterSource);
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(dirname(__DIR__).DIRECTORY_SEPARATOR.'lang', 'paymenter-importer');
    }

    public function extension(): Extension
    {
        return $this->app->make(PaymenterImporterExtension::class);
    }
}
