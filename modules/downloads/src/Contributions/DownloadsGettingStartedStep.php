<?php

declare(strict_types=1);

namespace Agovena\Modules\Digital\Contributions;

use App\Agovena\Admin\Contracts\GettingStartedStepSource;
use App\Agovena\Admin\GettingStartedItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

/**
 * The getting started step that asks for a first downloadable file asset.
 */
final class DownloadsGettingStartedStep implements GettingStartedStepSource
{
    public function moduleId(): string
    {
        return 'downloads';
    }

    public function position(): int
    {
        return 200;
    }

    public function item(): GettingStartedItem
    {
        return new GettingStartedItem(
            id: 'downloads',
            labelKey: 'digital::admin.getting_started.step',
            href: Route::has('admin.digital.assets')
                ? route('admin.digital.assets')
                : route('admin.modules.index'),
            done: Schema::hasTable('digital_assets') && DB::table('digital_assets')->exists(),
            descriptionKey: 'digital::admin.getting_started.step_description',
        );
    }
}
