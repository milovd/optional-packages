<?php

declare(strict_types=1);

namespace Agovena\Modules\Provisioning\Contributions;

use Agovena\Modules\Provisioning\Models\ServiceInstance;
use App\Agovena\Recurring\Contracts\SubscriptionResourceSource;
use Illuminate\Support\Collection;

/**
 * Links service instances to the subscription that bills them and lists them on the
 * customer's subscription page.
 */
final class ProvisioningSubscriptionServices implements SubscriptionResourceSource
{
    public function moduleId(): string
    {
        return 'provisioning';
    }

    public function linkOrderItem(int $subscriptionId, int $orderItemId): void
    {
        ServiceInstance::query()
            ->where('order_item_id', $orderItemId)
            ->whereNull('subscription_id')
            ->toBase()
            ->update([
                'subscription_id' => $subscriptionId,
                'updated_at' => now(),
            ]);
    }

    public function forSubscription(int $subscriptionId): Collection
    {
        return ServiceInstance::query()
            ->where('subscription_id', $subscriptionId)
            ->orderByDesc('id')
            ->toBase()
            ->get(['id', 'number', 'status', 'product_id']);
    }
}
