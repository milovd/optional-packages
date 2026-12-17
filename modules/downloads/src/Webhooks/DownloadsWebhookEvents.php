<?php

declare(strict_types=1);

namespace Agovena\Modules\Digital\Webhooks;

use App\Agovena\Webhooks\Contracts\WebhookEventSource;
use App\Agovena\Webhooks\WebhookEventDefinition;
use App\Agovena\Webhooks\WebhookField;

/**
 * Webhook events of downloads. Download links and tokens are never part of a payload.
 */
final class DownloadsWebhookEvents implements WebhookEventSource
{
    public function moduleId(): string
    {
        return 'downloads';
    }

    public function events(): array
    {
        return [
            self::event('downloads.granted', 'downloads_granted', 'A paid order gave the customer access to downloads. Links are never sent.', 'success', [
                new WebhookField('order_id', 'integer', 'Order id.'),
                new WebhookField('order_number', 'string', 'Order number.', label: 'admin.webhooks.fields.order_number'),
                new WebhookField('file_count', 'integer', 'Files the customer can download now.', label: 'digital::admin.webhooks.fields.file_count'),
                ...self::customer(),
            ], 'admin.orders.show', 'order_id', 'order_number'),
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
            label: 'digital::admin.webhooks.events.'.$key,
            groupLabel: 'digital::admin.webhooks.group',
            description: $description,
            fields: $fields,
            tone: $tone,
            adminRoute: $adminRoute,
            adminRouteField: $adminRouteField,
            headlineField: $headlineField,
        );
    }
}
