<?php

declare(strict_types=1);

namespace Agovena\Modules\Events\Webhooks;

use App\Agovena\Webhooks\Contracts\WebhookEventSource;
use App\Agovena\Webhooks\WebhookEventDefinition;
use App\Agovena\Webhooks\WebhookField;

/**
 * Webhook events of ticket sales. Ticket tokens, QR codes and attendee lists are never part of
 * a payload: one message per order and event says how many tickets were issued.
 */
final class EventsWebhookEvents implements WebhookEventSource
{
    public function moduleId(): string
    {
        return 'events';
    }

    public function events(): array
    {
        return [
            self::event('event_tickets.issued', 'event_tickets_issued', 'Tickets for an event were issued after payment. One event per order and event.', 'success', [
                new WebhookField('event_id', 'integer', 'Event id.'),
                new WebhookField('event_name', 'string', 'Event name.', label: 'events::admin.webhooks.fields.event_name'),
                new WebhookField('ticket_count', 'integer', 'Tickets issued for this event in the order.', label: 'events::admin.webhooks.fields.ticket_count'),
                new WebhookField('starts_at', 'datetime', 'Start of the earliest performance in the order.', nullable: true, label: 'events::admin.webhooks.fields.starts_at'),
                new WebhookField('order_id', 'integer', 'Order id.'),
                new WebhookField('order_number', 'string', 'Order number.', label: 'admin.webhooks.fields.order_number'),
                ...self::customer(),
            ], 'admin.events.show', 'event_id', 'event_name'),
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
            group: 'events',
            label: 'events::admin.webhooks.events.'.$key,
            groupLabel: 'events::admin.webhooks.group',
            description: $description,
            fields: $fields,
            tone: $tone,
            adminRoute: $adminRoute,
            adminRouteField: $adminRouteField,
            headlineField: $headlineField,
        );
    }
}
