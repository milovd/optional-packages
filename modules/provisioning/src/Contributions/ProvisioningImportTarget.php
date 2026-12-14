<?php

declare(strict_types=1);

namespace Agovena\Modules\Provisioning\Contributions;

use Agovena\Modules\Provisioning\Enums\ServiceInstanceStatus;
use Agovena\Modules\Provisioning\Models\ServiceInstance;
use App\Agovena\Imports\Contracts\ImportTarget;
use App\Agovena\Imports\ImportCandidate;
use App\Agovena\Imports\ImportReferences;
use App\Agovena\Modules\ModuleManager;
use App\Agovena\Recurring\Models\Subscription;
use App\Agovena\Security\SensitiveDataRedactor;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Imports service instances from another platform and rolls them back. An imported service
 * keeps its source status and remote reference but is never provisioned by the import, and
 * only a pending service without any lifecycle history can be rolled back.
 */
final class ProvisioningImportTarget implements ImportTarget
{
    public function moduleId(): string
    {
        return 'provisioning';
    }

    public function entities(): array
    {
        return ['service_instance', 'service'];
    }

    public function create(ImportCandidate $candidate, ImportReferences $references): array
    {
        // A long-running process keeps this target after the Module is disabled.
        if (! app(ModuleManager::class)->isEnabled('provisioning')) {
            throw new InvalidArgumentException('The provisioning module must be enabled before importing service instances.');
        }

        return DB::transaction(function () use ($candidate, $references): array {
            $customer = $references->customer($candidate);
            $order = $references->optionalOrder($candidate);
            if ($order !== null && (int) $order->customer_id !== (int) $customer->id) {
                throw new InvalidArgumentException('Imported service customer does not match its order.');
            }
            $product = $references->optionalProduct($candidate);
            $status = ServiceInstanceStatus::tryFrom(strtolower(trim((string) ($candidate->payload['status'] ?? 'pending'))));
            if ($status === null) {
                throw new InvalidArgumentException('Service instance status is invalid.');
            }
            $subscriptionId = null;
            $subscriptionExternalId = trim((string) ($candidate->payload['subscription_external_id'] ?? ''));
            if ($subscriptionExternalId !== '') {
                $subscriptionId = $references->importedModelId($candidate, $subscriptionExternalId, Subscription::class);
                $subscription = Subscription::query()->find($subscriptionId);
                if ($subscription === null) {
                    throw new InvalidArgumentException('Imported subscription mapping is unavailable.');
                }
                if ((int) $subscription->customer_id !== (int) $customer->id) {
                    throw new InvalidArgumentException('Imported service subscription customer does not match the service customer.');
                }
                if ($product === null || (int) $subscription->product_id !== (int) $product->id) {
                    throw new InvalidArgumentException('Imported service subscription product does not match the service product.');
                }
            }
            $number = trim((string) ($candidate->payload['number'] ?? ''));
            if ($number === '') {
                $number = 'IMP-SVC-'.strtoupper(substr(hash('sha256', $candidate->externalId), 0, 16));
            }
            if (ServiceInstance::query()->where('number', $number)->exists()) {
                throw new InvalidArgumentException('Imported service instance number already exists.');
            }

            $service = ServiceInstance::query()->create([
                'number' => $number,
                'order_id' => $order?->id,
                'order_item_id' => null,
                'product_id' => $product?->id,
                'customer_id' => $customer->id,
                'customer_email' => $customer->email,
                'customer_name' => $customer->name,
                'subscription_id' => $subscriptionId,
                'status' => $status,
                'provider_key' => trim((string) ($candidate->payload['provider_key'] ?? '')) ?: null,
                'external_ref' => trim((string) ($candidate->payload['external_ref'] ?? '')) ?: null,
                'meta' => SensitiveDataRedactor::redact(
                    $references->jsonObject($candidate->payload['meta_json'] ?? null, 'Service metadata'),
                ),
            ]);

            return [ServiceInstance::class, (int) $service->getKey()];
        });
    }

    public function rollsBack(string $modelType): bool
    {
        return $modelType === ServiceInstance::class;
    }

    public function rollback(string $modelType, int $id): void
    {
        $service = ServiceInstance::query()->lockForUpdate()->find($id);
        if ($service === null) {
            return;
        }

        if (
            $service->status !== ServiceInstanceStatus::Pending
            || $service->order_id !== null
            || $service->order_item_id !== null
            || $service->subscription_id !== null
            || $service->external_ref !== null
            || $service->provisioning_server_id !== null
            || $service->provisioning_at !== null
            || $service->activated_at !== null
            || $service->suspended_at !== null
            || $service->terminated_at !== null
            || $service->failed_at !== null
            || $service->failure_message !== null
            || ($service->customer_id !== null && ! $service->customer()->exists())
            || ($service->product_id !== null && ! $service->product()->exists())
        ) {
            throw new RuntimeException('Imported service instance has dependencies or lifecycle history and cannot be rolled back safely.');
        }

        $service->delete();
    }
}
