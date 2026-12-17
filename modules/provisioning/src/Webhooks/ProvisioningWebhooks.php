<?php

declare(strict_types=1);

namespace Agovena\Modules\Provisioning\Webhooks;

use Agovena\Modules\Provisioning\Models\ServiceInstance;
use App\Agovena\Webhooks\Contracts\WebhookEventSource;
use App\Agovena\Webhooks\WebhookEventCatalog;
use App\Agovena\Webhooks\WebhookEventPublisher;
use Throwable;

/**
 * Connects the provisioning Module to Core webhooks. Core before webhook events (v0.0.x) has
 * no catalog or publisher: then nothing is registered or sent and the Module works as before.
 */
final class ProvisioningWebhooks
{
    public static function register(): void
    {
        if (! self::supported()) {
            return;
        }

        app(WebhookEventCatalog::class)->register(new ProvisioningWebhookEvents);
    }

    /**
     * Send a webhook event. Only fields declared in ProvisioningWebhookEvents are delivered.
     *
     * @param  array<string, mixed>  $data
     */
    public static function publish(string $event, array $data): void
    {
        if (! self::supported()) {
            return;
        }

        // A webhook problem must never undo or block the provisioning action itself.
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
     * Payload data of a service instance. It lives here, not on ProvisioningWebhookEvents, so
     * building it never loads that class on a Core without the webhook contract.
     *
     * @return array<string, mixed>
     */
    public static function payload(ServiceInstance $instance): array
    {
        return [
            'service_id' => $instance->id,
            'service_number' => $instance->number,
            'status' => $instance->status->value,
            'product_id' => $instance->product_id,
            'product_name' => $instance->product?->name,
            'order_id' => $instance->order_id,
            'subscription_id' => $instance->subscription_id,
            'customer_id' => $instance->customer_id,
            'customer_name' => $instance->customer_name,
            'customer_email' => $instance->customer_email,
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
