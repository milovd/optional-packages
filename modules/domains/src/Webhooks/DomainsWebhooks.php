<?php

declare(strict_types=1);

namespace Agovena\Modules\Domains\Webhooks;

use Agovena\Modules\Domains\Models\DomainRegistration;
use App\Agovena\Webhooks\Contracts\WebhookEventSource;
use App\Agovena\Webhooks\WebhookEventCatalog;
use App\Agovena\Webhooks\WebhookEventPublisher;
use Throwable;

/**
 * Connects the domains Module to Core webhooks. Core before webhook events (v0.0.x) has
 * no catalog or publisher: then nothing is registered or sent and the Module works as before.
 */
final class DomainsWebhooks
{
    /** Days before expiry when domain.expiring_soon is sent. */
    public const EXPIRING_WITHIN_DAYS = 30;

    public static function register(): void
    {
        if (! self::supported()) {
            return;
        }

        app(WebhookEventCatalog::class)->register(new DomainsWebhookEvents);
    }

    /**
     * Send a webhook event. Only fields declared in DomainsWebhookEvents are delivered.
     *
     * @param  array<string, mixed>  $data
     */
    public static function publish(string $event, array $data): void
    {
        if (! self::supported()) {
            return;
        }

        // A webhook problem must never undo or block the domains action itself.
        try {
            app(WebhookEventPublisher::class)->publish($event, $data);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * Send an event found by a scan only once for this key.
     *
     * @param  array<string, mixed>  $data
     */
    public static function publishOnce(string $event, string $dedupeKey, array $data): void
    {
        if (! self::supported()) {
            return;
        }

        try {
            app(WebhookEventPublisher::class)->publishOnce($event, $dedupeKey, $data);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * Payload data of a registration. It lives here, not on DomainsWebhookEvents, so building
     * it never loads that class on a Core without the webhook contract.
     *
     * @return array<string, mixed>
     */
    public static function payload(DomainRegistration $registration): array
    {
        return [
            'registration_id' => $registration->id,
            'registration_number' => $registration->number,
            'domain_name' => $registration->domain_name,
            'status' => $registration->status->value,
            'expires_at' => $registration->expires_at,
            'auto_renew' => (bool) $registration->auto_renew,
            'order_id' => $registration->order_id,
            'customer_id' => $registration->customer_id,
            'customer_name' => $registration->customer_name,
            'customer_email' => $registration->customer_email,
        ];
    }

    /** Core v0.0.x has an older publisher without a catalog contract: send nothing there. */
    private static function supported(): bool
    {
        return interface_exists(WebhookEventSource::class)
            && class_exists(WebhookEventCatalog::class)
            && method_exists(WebhookEventPublisher::class, 'publishOnce');
    }
}
