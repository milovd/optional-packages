<?php

declare(strict_types=1);

namespace Agovena\Modules\DigitalDelivery\Webhooks;

use App\Agovena\Webhooks\Contracts\WebhookEventSource;
use App\Agovena\Webhooks\WebhookEventDefinition;
use App\Agovena\Webhooks\WebhookField;

/**
 * Webhook events of digital delivery. Keys, codes, licences and credentials are secrets and are
 * never part of a payload, not even masked: an event only says how many were delivered.
 */
final class DigitalDeliveryWebhookEvents implements WebhookEventSource
{
    public function moduleId(): string
    {
        return 'digital-delivery';
    }

    public function events(): array
    {
        $fields = static fn (string $countField, string $countDescription): array => [
            new WebhookField('order_id', 'integer', 'Order id.'),
            new WebhookField('order_number', 'string', 'Order number.', label: 'admin.webhooks.fields.order_number'),
            new WebhookField($countField, 'integer', $countDescription, label: 'digital-delivery::admin.webhooks.fields.'.$countField),
            ...self::customer(),
        ];

        return [
            self::event('digital_delivery.delivered', 'digital_delivery_delivered', 'Codes or keys were delivered to the customer. The values are never sent.', 'success', $fields('delivered_count', 'Items delivered by this action.'), 'admin.orders.show', 'order_id', 'order_number'),
            self::event('digital_delivery.awaiting_manual', 'digital_delivery_awaiting_manual', 'A paid order waits for staff to assign codes, because the pool ran out or delivery is manual.', 'warning', $fields('pending_count', 'Items waiting for staff.'), 'admin.orders.show', 'order_id', 'order_number'),
        ];
    }

    /** @return list<WebhookField> */
    private static function customer(): array
    {
        return [
            new WebhookField('customer_id', 'integer', 'Customer id, when the customer has an account.', nullable: true),
            new WebhookField('customer_name', 'string', 'Customer name. Personal: only sent when the webhook includes customer details.', personal: true, nullable: true, label: 'admin.webhooks.fields.customer_name'),
            new WebhookField('customer_email', 'email', 'Customer email address. Personal: only sent when the webhook includes customer details.', personal: true, nullable: true, label: 'admin.webhooks.fields.customer_email'),
        ];
    }

    /** @param list<WebhookField> $fields */
    private static function event(string $name, string $key, string $description, string $tone, array $fields, ?string $adminRoute, ?string $adminRouteField, ?string $headlineField): WebhookEventDefinition
    {
        return new WebhookEventDefinition(
            name: $name,
            group: 'digital',
            label: 'digital-delivery::admin.webhooks.events.'.$key,
            groupLabel: 'digital-delivery::admin.webhooks.group',
            description: $description,
            fields: $fields,
            tone: $tone,
            adminRoute: $adminRoute,
            adminRouteField: $adminRouteField,
            headlineField: $headlineField,
        );
    }
}
