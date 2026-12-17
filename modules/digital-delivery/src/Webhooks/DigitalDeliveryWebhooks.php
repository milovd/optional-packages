<?php

declare(strict_types=1);

namespace Agovena\Modules\DigitalDelivery\Webhooks;

use App\Agovena\Webhooks\Contracts\WebhookEventSource;
use App\Agovena\Webhooks\WebhookEventCatalog;
use App\Agovena\Webhooks\WebhookEventPublisher;
use Throwable;

/**
 * Connects the Digital delivery Module to Core webhooks. Core before webhook events (v0.0.x) has
 * no catalog or publisher: then nothing is registered or sent and the Module works as before.
 */
final class DigitalDeliveryWebhooks
{
    public static function register(): void
    {
        if (! self::supported()) {
            return;
        }

        app(WebhookEventCatalog::class)->register(new DigitalDeliveryWebhookEvents);
    }

    /**
     * Send a webhook event. Only fields declared in DigitalDeliveryWebhookEvents are delivered.
     *
     * @param  array<string, mixed>  $data
     */
    public static function publish(string $event, array $data): void
    {
        if (! self::supported()) {
            return;
        }

        // A webhook problem must never undo or block the Digital delivery action itself.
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

    /** Core v0.0.x has an older publisher without a catalog contract: send nothing there. */
    private static function supported(): bool
    {
        return interface_exists(WebhookEventSource::class)
            && class_exists(WebhookEventCatalog::class)
            && method_exists(WebhookEventPublisher::class, 'publishOnce');
    }
}
