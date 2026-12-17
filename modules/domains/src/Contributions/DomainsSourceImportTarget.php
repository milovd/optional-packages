<?php

declare(strict_types=1);

namespace Agovena\Modules\Domains\Contributions;

use Agovena\Modules\Domains\DomainName;
use Agovena\Modules\Domains\Enums\DomainRegistrationStatus;
use Agovena\Modules\Domains\Models\DomainRegistration;
use App\Agovena\Imports\Contracts\ImportTarget;
use App\Agovena\Imports\Contracts\RollsBackSourceImports;
use App\Agovena\Imports\ImportCandidate;
use App\Agovena\Imports\ImportReferences;
use App\Agovena\Modules\ModuleManager;
use App\Agovena\Security\SensitiveDataRedactor;
use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Imports domain registrations from another platform (Core 0.1.0 and later) and rolls them back.
 * An imported domain keeps its status, registration and expiry date, but no registrar or DNS
 * provider is linked: nothing contacts a registrar, the refresh command skips it and Agovena
 * does not renew it until the merchant connects a registrar. Only registered when Core has
 * RollsBackSourceImports.
 */
final class DomainsSourceImportTarget implements ImportTarget, RollsBackSourceImports
{
    /**
     * Statuses an imported domain can have. "checking" and "registering" mean a registrar is
     * working on it, which is never true for an imported domain.
     */
    private const STATUSES = [
        DomainRegistrationStatus::Pending,
        DomainRegistrationStatus::Active,
        DomainRegistrationStatus::RenewalDue,
        DomainRegistrationStatus::TransferPending,
        DomainRegistrationStatus::Expired,
        DomainRegistrationStatus::Cancelled,
    ];

    /** Statuses of a registration that still holds its domain in this store. */
    private const HOLDING = [
        DomainRegistrationStatus::Pending,
        DomainRegistrationStatus::Checking,
        DomainRegistrationStatus::Registering,
        DomainRegistrationStatus::Active,
        DomainRegistrationStatus::RenewalDue,
        DomainRegistrationStatus::TransferPending,
    ];

    public function moduleId(): string
    {
        return 'domains';
    }

    public function entities(): array
    {
        return ['domain'];
    }

    public function create(ImportCandidate $candidate, ImportReferences $references): array
    {
        // A long-running process keeps this target after the Module is disabled.
        if (! app(ModuleManager::class)->isEnabled('domains')) {
            throw new InvalidArgumentException('The domains module must be enabled before importing domains.');
        }

        return DB::transaction(function () use ($candidate, $references): array {
            $customer = $references->customer($candidate);
            $order = $references->optionalOrder($candidate);
            if ($order !== null && (int) $order->customer_id !== (int) $customer->id) {
                throw new InvalidArgumentException('Imported domain customer does not match its order.');
            }
            $product = $references->optionalProduct($candidate);

            $status = DomainRegistrationStatus::tryFrom(strtolower(trim((string) ($candidate->payload['status'] ?? ''))));
            if ($status === null || ! in_array($status, self::STATUSES, true)) {
                throw new InvalidArgumentException('Imported domain status is invalid.');
            }
            $domain = DomainName::normalize((string) ($candidate->payload['domain_name'] ?? ''));
            if ($domain === null) {
                throw new InvalidArgumentException('Imported domain name is invalid.');
            }
            $number = trim((string) ($candidate->payload['number'] ?? ''));
            if ($number === '' || mb_strlen($number) > 32) {
                throw new InvalidArgumentException('Imported domain number is invalid.');
            }
            if (DomainRegistration::query()->where('number', $number)->exists()) {
                throw new InvalidArgumentException('Imported domain number already exists.');
            }
            if (in_array($status, self::HOLDING, true) && DomainRegistration::query()
                ->where('domain_name', $domain)
                ->whereIn('status', self::HOLDING)
                ->exists()) {
                throw new InvalidArgumentException('Imported domain already exists in this store.');
            }

            $registration = DomainRegistration::query()->create([
                'number' => $number,
                'order_id' => $order?->id,
                'order_item_id' => null,
                'product_id' => $product?->id,
                'customer_id' => $customer->id,
                'customer_email' => $customer->email,
                'customer_name' => $customer->name,
                'unit_index' => 1,
                'domain_name' => $domain,
                'status' => $status,
                'provider_key' => null,
                'registrar_key' => null,
                'dns_provider_key' => null,
                'provider_reference' => null,
                'auto_renew' => in_array(strtolower(trim((string) ($candidate->payload['auto_renew'] ?? ''))), ['1', 'true'], true),
                'meta' => SensitiveDataRedactor::redact(
                    $references->jsonObject($candidate->payload['meta_json'] ?? null, 'Domain metadata'),
                ),
                'registered_at' => $this->date($candidate, 'registered_at'),
                'expires_at' => $this->date($candidate, 'expires_at'),
                'cancelled_at' => $this->date($candidate, 'cancelled_at'),
            ]);
            $createdAt = $this->date($candidate, 'created_at');
            if ($createdAt !== null) {
                $registration->forceFill(['created_at' => $createdAt])->saveQuietly();
            }

            return [DomainRegistration::class, (int) $registration->getKey()];
        });
    }

    public function rollsBack(string $modelType): bool
    {
        return $modelType === DomainRegistration::class;
    }

    /** Only through a platform import rollback: a domain is never removed without its import time. */
    public function rollback(string $modelType, int $id): void
    {
        throw new RuntimeException('Imported domains are only rolled back with the import that created them.');
    }

    public function rollbackSourceImport(string $modelType, int $id, DateTimeInterface $importedAt): void
    {
        $registration = DomainRegistration::query()->lockForUpdate()->find($id);
        if ($registration === null) {
            return;
        }

        $updatedAt = $registration->getAttribute('updated_at');
        if (($updatedAt instanceof DateTimeInterface && $updatedAt->getTimestamp() > $importedAt->getTimestamp())
            || trim((string) $registration->registrar_key) !== ''
            || trim((string) $registration->provider_key) !== ''
            || trim((string) $registration->dns_provider_key) !== ''
            || $registration->order_item_id !== null
            || $registration->failed_at !== null
        ) {
            throw new RuntimeException('Imported domain '.$registration->number.' changed after the import or was linked to a registrar, so it cannot be rolled back safely.');
        }

        $registration->delete();
    }

    private function date(ImportCandidate $candidate, string $key): ?Carbon
    {
        $value = trim((string) ($candidate->payload[$key] ?? ''));
        if ($value === '') {
            return null;
        }
        try {
            return Carbon::parse($value);
        } catch (Throwable) {
            throw new InvalidArgumentException('Imported domain date is invalid.');
        }
    }
}
