<?php

declare(strict_types=1);

namespace Agovena\Modules\Provisioning\Contributions;

use Agovena\Modules\Provisioning\Enums\ServiceInstanceStatus;
use Agovena\Modules\Provisioning\Models\ServiceInstance;
use App\Agovena\Admin\Contracts\ActiveServiceCountSource;
use App\Models\User;

/**
 * Active service instances for the Admin dashboard "Active services" tile.
 */
final class ProvisioningActiveServiceCount implements ActiveServiceCountSource
{
    public function moduleId(): string
    {
        return 'provisioning';
    }

    public function count(): int
    {
        return ServiceInstance::query()->where('status', ServiceInstanceStatus::Active->value)->count();
    }

    public function href(?User $user): ?string
    {
        return $user?->can('provisioning.view') ? route('admin.provisioning.index') : null;
    }
}
