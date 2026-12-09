<?php

declare(strict_types=1);

namespace Agovena\Modules\DigitalDelivery\Contributions;

use App\Agovena\Admin\Contracts\GettingStartedStepSource;
use App\Agovena\Admin\GettingStartedItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

/**
 * The getting started step that asks for digital keys or codes to deliver.
 */
final class DigitalDeliveryGettingStartedStep implements GettingStartedStepSource
{
    public function moduleId(): string
    {
        return 'digital-delivery';
    }

    public function position(): int
    {
        return 300;
    }

    public function item(): GettingStartedItem
    {
        return new GettingStartedItem(
            id: 'digital_delivery',
            labelKey: 'digital-delivery::admin.getting_started.step',
            href: Route::has('admin.digital-delivery.secrets')
                ? route('admin.digital-delivery.secrets')
                : route('admin.modules.index'),
            done: Schema::hasTable('digital_secret_items') && DB::table('digital_secret_items')->exists(),
            descriptionKey: 'digital-delivery::admin.getting_started.step_description',
        );
    }
}
