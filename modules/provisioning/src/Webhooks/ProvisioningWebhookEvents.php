<?php

declare(strict_types=1);

namespace Agovena\Modules\Provisioning\Webhooks;

use App\Agovena\Webhooks\Contracts\WebhookEventSource;
use App\Agovena\Webhooks\WebhookEventDefinition;
use App\Agovena\Webhooks\WebhookField;

/**
 * Webhook events of service instances. Provider details, credentials, hostnames, failure
 * messages and runtime secrets are never part of a payload.
 */
final class ProvisioningWebhookEvents implements WebhookEventSource
{
    public function moduleId(): string
    {
        return 'provisioning';
    }

    public function events(): array
    {
        $fields = static fn (): array => [
            new WebhookField('service_id', 'integer', 'Service instance id.'),
            new WebhookField('service_number', 'string', 'Service number shown to staff and customers.', label: 'provisioning::admin.webhooks.fields.service_number'),
            new WebhookField('status', 'enum', 'Service status: pending, provisioning, active, suspended, terminated, failed or manual_review.', label: 'admin.webhooks.fields.status'),
            new WebhookField('product_id', 'integer', 'Product id.', nullable: true),
            new WebhookField('product_name', 'string', 'Product name.', nullable: true, label: 'admin.webhooks.fields.product'),
            new WebhookField('order_id', 'integer', 'Order that created the service.', nullable: true),
            new WebhookField('subscription_id', 'integer', 'Subscription that renews the service.', nullable: true),
            ...self::customer(),
        ];

        return [
            self::event('service.provisioned', 'service_provisioned', 'A service instance became active.', 'success', $fields(), 'admin.provisioning.show', 'service_id', 'service_number'),
            self::event('service.suspended', 'service_suspended', 'A service instance was suspended.', 'warning', $fields(), 'admin.provisioning.show', 'service_id', 'service_number'),
            self::event('service.unsuspended', 'service_unsuspended', 'A suspended service instance is active again.', 'info', $fields(), 'admin.provisioning.show', 'service_id', 'service_number'),
            self::event('service.terminated', 'service_terminated', 'A service instance was terminated.', 'neutral', $fields(), 'admin.provisioning.show', 'service_id', 'service_number'),
            self::event('service.provisioning_failed', 'service_provisioning_failed', 'Provisioning failed. The failure message stays in the Admin because it can hold provider details.', 'danger', $fields(), 'admin.provisioning.show', 'service_id', 'service_number'),
            self::event('service.manual_review', 'service_manual_review', 'A service instance needs a decision from staff.', 'warning', $fields(), 'admin.provisioning.show', 'service_id', 'service_number'),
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
            group: 'services',
            label: 'provisioning::admin.webhooks.events.'.$key,
            groupLabel: 'provisioning::admin.webhooks.group',
            description: $description,
            fields: $fields,
            tone: $tone,
            adminRoute: $adminRoute,
            adminRouteField: $adminRouteField,
            headlineField: $headlineField,
        );
    }
}
