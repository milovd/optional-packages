<?php

declare(strict_types=1);

namespace Agovena\Modules\Provisioning\Contributions;

use App\Agovena\Admin\Contracts\GettingStartedStepSource;
use App\Agovena\Admin\GettingStartedItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

/**
 * The getting started step that asks for an active provisioning server.
 */
final class ProvisioningGettingStartedStep implements GettingStartedStepSource
{
    public function moduleId(): string
    {
        return 'provisioning';
    }

    public function position(): int
    {
        return 100;
    }

    public function item(): GettingStartedItem
    {
        return new GettingStartedItem(
            id: 'provisioning',
            labelKey: 'provisioning::admin.getting_started.step',
            href: Route::has('admin.provisioning.servers')
                ? route('admin.provisioning.servers')
                : route('admin.extensions.index'),
            done: Schema::hasTable('provisioning_servers')
                && DB::table('provisioning_servers')->where('is_active', true)->exists(),
            descriptionKey: 'provisioning::admin.getting_started.step_description',
        );
    }
}
