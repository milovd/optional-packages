<?php

declare(strict_types=1);

namespace Agovena\Modules\Provisioning\Contributions;

use Agovena\Modules\Provisioning\Models\ServiceInstance;
use App\Agovena\Imports\Contracts\ImportTarget;
use App\Agovena\Imports\Contracts\RollsBackSourceImports;
use App\Agovena\Imports\ImportCandidate;
use App\Agovena\Imports\ImportReferences;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * The import target on a Core that imports from other platforms (Core 0.1.0 and later). It
 * imports like ProvisioningImportTarget and can also roll back a service such an import created:
 * the service may carry the status and remote reference the import gave it, but nothing may
 * have changed or used it since. Only registered when Core has RollsBackSourceImports.
 */
final class ProvisioningSourceImportTarget implements ImportTarget, RollsBackSourceImports
{
    public function __construct(private readonly ProvisioningImportTarget $target = new ProvisioningImportTarget) {}

    public function moduleId(): string
    {
        return $this->target->moduleId();
    }

    public function entities(): array
    {
        return $this->target->entities();
    }

    public function create(ImportCandidate $candidate, ImportReferences $references): array
    {
        return $this->target->create($candidate, $references);
    }

    public function rollsBack(string $modelType): bool
    {
        return $this->target->rollsBack($modelType);
    }

    public function rollback(string $modelType, int $id): void
    {
        $this->target->rollback($modelType, $id);
    }

    public function rollbackSourceImport(string $modelType, int $id, DateTimeInterface $importedAt): void
    {
        $service = ServiceInstance::query()->lockForUpdate()->find($id);
        if ($service === null) {
            return;
        }

        $updatedAt = $service->updated_at;
        if (($updatedAt !== null && $updatedAt->getTimestamp() > $importedAt->getTimestamp())
            || $service->provider_key !== null
            || $service->provisioning_server_id !== null
            || $service->order_item_id !== null
            || $service->provisioning_at !== null
            || $service->failed_at !== null
            || (Schema::hasTable('service_instance_runtime_secrets')
                && DB::table('service_instance_runtime_secrets')->where('service_instance_id', $service->id)->exists())
        ) {
            throw new RuntimeException('Imported service '.$service->number.' changed after the import or was taken over by a provider, so it cannot be rolled back safely.');
        }

        $service->delete();
    }
}
