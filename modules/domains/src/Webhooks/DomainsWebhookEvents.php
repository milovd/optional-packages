<?php

declare(strict_types=1);

namespace Agovena\Modules\Domains\Webhooks;

use App\Agovena\Webhooks\Contracts\WebhookEventSource;
use App\Agovena\Webhooks\WebhookEventDefinition;
use App\Agovena\Webhooks\WebhookField;

/**
 * Webhook events of domain registrations. Registrar responses, EPP codes, contact details and
 * failure messages are never part of a payload. The domain name is personal: it often names
 * the customer.
 */
final class DomainsWebhookEvents implements WebhookEventSource
{
    public function moduleId(): string
    {
        return 'domains';
    }

    public function events(): array
    {
        $fields = static fn (array $extra = []): array => [
            new WebhookField('registration_id', 'integer', 'Domain registration id.'),
            new WebhookField('registration_number', 'string', 'Registration number shown to staff.', label: 'domains::admin.webhooks.fields.registration_number'),
            new WebhookField('domain_name', 'string', 'Domain name. Personal: only sent when the webhook includes customer details.', personal: true, nullable: true, label: 'domains::admin.webhooks.fields.domain_name'),
            new WebhookField('status', 'enum', 'Registration status, such as active, registering, failed or expired.', label: 'admin.webhooks.fields.status'),
            new WebhookField('expires_at', 'datetime', 'Expiry date reported by the registrar.', nullable: true, label: 'domains::admin.webhooks.fields.expires_at'),
            new WebhookField('auto_renew', 'boolean', 'Whether the store renews the domain automatically.', label: 'domains::admin.webhooks.fields.auto_renew'),
            ...$extra,
            new WebhookField('order_id', 'integer', 'Order that created the registration.', nullable: true),
            ...self::customer(),
        ];

        return [
            self::event('domain.registered', 'domain_registered', 'The registrar confirmed a new registration.', 'success', $fields(), 'admin.domains.index', null, 'registration_number'),
            self::event('domain.renewed', 'domain_renewed', 'A domain was renewed at the registrar.', 'success', $fields(), 'admin.domains.index', null, 'registration_number'),
            self::event('domain.registration_failed', 'domain_registration_failed', 'Registering or renewing a domain failed. The registrar message stays in the Admin.', 'danger', $fields(), 'admin.domains.index', null, 'registration_number'),
            self::event('domain.expiring_soon', 'domain_expiring_soon', 'An active domain expires within '.DomainsWebhooks::EXPIRING_WITHIN_DAYS.' days. Sent once per expiry date.', 'warning', $fields([
                new WebhookField('days_left', 'integer', 'Whole days until the expiry date.', label: 'domains::admin.webhooks.fields.days_left'),
            ]), 'admin.domains.index', null, 'registration_number'),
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
            group: 'domains',
            label: 'domains::admin.webhooks.events.'.$key,
            groupLabel: 'domains::admin.webhooks.group',
            description: $description,
            fields: $fields,
            tone: $tone,
            adminRoute: $adminRoute,
            adminRouteField: $adminRouteField,
            headlineField: $headlineField,
        );
    }
}
