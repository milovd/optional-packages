<?php

declare(strict_types=1);

namespace Agovena\Extensions\PaymenterImporter;

use App\Agovena\Imports\Contracts\ImportSourceReader;
use App\Agovena\Imports\Sources\SourceRecord;
use Generator;

/**
 * Reads a Paymenter database (schema of release 1.6.1) and hands every record to Core in
 * Agovena's import shape. Large tables are read in batches by id; the small catalog tables
 * (plans, prices, configurable options) are read once.
 *
 * What is never read: stored payment methods (billing agreements), gateway and server
 * settings, API keys, OAuth data, sessions, reset tokens, two-factor secrets and passkeys.
 */
final class PaymenterReader implements ImportSourceReader
{
    private const BATCH = 500;

    /**
     * The model names the source stores in its polymorphic columns. These are values in the
     * source data, read to follow its relations.
     */
    private const MORPH_USER = 'App\\Models\\User';

    private const MORPH_SERVICE = 'App\\Models\\Service';

    private const MORPH_PRODUCT = 'App\\Models\\Product';

    private const MORPH_CONFIG_OPTION = 'App\\Models\\ConfigOption';

    /** Customer properties that make up the address, by Agovena address field. */
    private const ADDRESS_KEYS = [
        'company' => 'company_name',
        'line1' => 'address',
        'line2' => 'address2',
        'city' => 'city',
        'region' => 'state',
        'postal_code' => 'zip',
        'country' => 'country',
        'phone' => 'phone',
    ];

    private const INTERVALS = ['day', 'week', 'month', 'year'];

    private const OPTION_TYPES = ['select', 'radio', 'checkbox', 'slider', 'text', 'number'];

    /** @var array<string, string>|null */
    private ?array $settings = null;

    /** @var array{products: array<string, array<string, string|null>>, plans: array<string, list<array<string, string|null>>>, prices: array<string, list<array<string, string|null>>>}|null */
    private ?array $catalog = null;

    /** @var array{options: array<string, array<string, string|null>>, children: array<string, list<array<string, string|null>>>, byProduct: array<string, list<string>>}|null */
    private ?array $configOptions = null;

    public function __construct(private readonly PaymenterDatabase $db) {}

    public function entities(): array
    {
        return ['category', 'product', 'customer', 'discount_code', 'order', 'invoice', 'credit_balance', 'subscription', 'service', 'ticket'];
    }

    public function count(string $entity): int
    {
        return match ($entity) {
            'category' => $this->countRows('SELECT COUNT(*) FROM categories'),
            'product' => count(iterator_to_array($this->productRows(), false)),
            'customer' => $this->countRows('SELECT COUNT(*) FROM users'),
            'discount_code' => $this->countRows('SELECT COUNT(*) FROM coupons'),
            'order' => $this->countRows('SELECT COUNT(*) FROM orders'),
            'invoice' => $this->countRows('SELECT COUNT(*) FROM invoices'),
            'credit_balance' => $this->countRows('SELECT COUNT(*) FROM credits WHERE amount > 0'),
            'subscription' => $this->countRows(
                "SELECT COUNT(*) FROM services s JOIN plans p ON p.id = s.plan_id WHERE p.type = 'recurring' AND p.billing_unit IN ('day', 'week', 'month', 'year')",
            ),
            'service' => $this->countRows('SELECT COUNT(*) FROM services'),
            'ticket' => $this->countRows('SELECT COUNT(*) FROM tickets'),
            default => 0,
        };
    }

    public function records(string $entity): iterable
    {
        return match ($entity) {
            'category' => $this->categories(),
            'product' => $this->products(),
            'customer' => $this->customers(),
            'discount_code' => $this->coupons(),
            'order' => $this->orders(),
            'invoice' => $this->invoices(),
            'credit_balance' => $this->credits(),
            'subscription' => $this->subscriptions(),
            'service' => $this->services(),
            'ticket' => $this->tickets(),
            default => [],
        };
    }

    public function close(): void
    {
        $this->db->close();
    }

    /** @return Generator<SourceRecord> */
    private function categories(): Generator
    {
        $rows = [];
        foreach ($this->db->select('SELECT id, name, description, parent_id FROM categories ORDER BY id') as $row) {
            $rows[(string) $row['id']] = $row;
        }

        // A parent before its children, whatever their ids.
        $emitted = [];
        $emit = function (string $id, array $trail = []) use (&$emit, &$emitted, $rows): Generator {
            if (isset($emitted[$id]) || ! isset($rows[$id]) || in_array($id, $trail, true)) {
                return;
            }
            $row = $rows[$id];
            $parent = $row['parent_id'] !== null ? (string) $row['parent_id'] : null;
            if ($parent !== null) {
                yield from $emit($parent, [...$trail, $id]);
            }
            $emitted[$id] = true;
            yield new SourceRecord('category', $id, (string) $row['name'], [
                'name' => (string) $row['name'],
                'description' => self::plainText($row['description']),
                'parent' => $parent !== null && isset($rows[$parent]) ? $parent : null,
            ]);
        };
        foreach (array_keys($rows) as $id) {
            yield from $emit((string) $id);
        }
    }

    /**
     * One record per product and plan: a plan is what a customer buys (price and billing
     * period), and in Agovena price and period belong to the product.
     *
     * @return Generator<SourceRecord>
     */
    private function products(): Generator
    {
        $currency = $this->defaultCurrency();
        foreach ($this->productRows() as [$product, $plan, $planCount]) {
            $productId = (string) $product['id'];
            if ($plan === null) {
                yield new SourceRecord('product', $productId, (string) $product['name'], [], skipReason: 'paymenter-importer::messages.warnings.product_without_plan');

                continue;
            }

            $prices = $this->catalog()['prices'][(string) $plan['id']] ?? [];
            $main = null;
            foreach ($prices as $price) {
                if (strtoupper((string) $price['currency_code']) === $currency) {
                    $main = $price;
                }
            }
            $main ??= $prices[0] ?? ['price' => '0', 'currency_code' => $currency, 'setup_fee' => null];
            $warnings = [];
            foreach ($prices as $price) {
                if (self::minor($price['setup_fee']) > 0) {
                    $warnings[] = 'setup_fee_dropped';
                    break;
                }
            }

            $unpriced = false;
            $recurring = $plan['type'] === 'recurring';
            $label = $planCount > 1 ? $product['name'].' ('.$this->planLabel($plan).')' : (string) $product['name'];
            yield new SourceRecord('product', self::productKey($product['id'], $plan['id']), $label, [
                'name' => $label,
                'description' => self::plainText($product['description']),
                'category' => $product['category_id'],
                'price' => self::minor($main['price']),
                'currency' => strtoupper((string) $main['currency_code']),
                'prices' => array_values(array_map(static fn (array $price): array => [
                    'currency' => strtoupper((string) $price['currency_code']),
                    'amount' => self::minor($price['price']),
                ], $prices)),
                'billing' => $recurring ? 'recurring' : 'one_time',
                'interval' => $recurring ? (string) $plan['billing_unit'] : null,
                'interval_count' => $recurring ? max(1, (int) $plan['billing_period']) : null,
                'options' => $this->productOptions($productId, $plan, strtoupper((string) $main['currency_code']), $unpriced),
            ], array_values(array_unique([...$warnings, ...($unpriced ? ['paymenter-importer::messages.warnings.option_price_missing'] : [])])));
        }
    }

    /** @return Generator<SourceRecord> */
    private function customers(): Generator
    {
        foreach ($this->batches('SELECT id, first_name, last_name, email, role_id, email_verified_at, password, created_at FROM users') as $users) {
            $properties = $this->properties(self::MORPH_USER, array_column($users, 'id'));
            foreach ($users as $user) {
                $id = (string) $user['id'];
                $values = $properties[$id] ?? [];
                $name = trim(trim((string) $user['first_name']).' '.trim((string) $user['last_name']));
                $email = (string) $user['email'];
                if ($name === '') {
                    $name = strstr($email, '@', true) ?: $email;
                }
                $staff = $user['role_id'] !== null && $user['role_id'] !== '';

                $address = [];
                foreach (self::ADDRESS_KEYS as $field => $key) {
                    if (isset($values[$key]) && trim($values[$key]) !== '') {
                        $address[$field] = trim($values[$key]);
                    }
                }
                $other = array_diff_key($values, array_flip(self::ADDRESS_KEYS));

                yield new SourceRecord('customer', $id, $email, array_filter([
                    'email' => $email,
                    'name' => $name,
                    // A source staff account never brings its password: it only becomes a customer.
                    'password_hash' => $staff ? null : $user['password'],
                    'email_verified_at' => $user['email_verified_at'],
                    'created_at' => $user['created_at'],
                    'address' => $address,
                    'properties' => $other,
                ], static fn (mixed $value): bool => $value !== null && $value !== []), $staff ? ['staff_account'] : []);
            }
        }
    }

    /** @return Generator<SourceRecord> */
    private function coupons(): Generator
    {
        $currency = $this->defaultCurrency();
        foreach ($this->batches('SELECT id, type, applies_to, recurring, code, value, max_uses, max_uses_per_user, starts_at, expires_at FROM coupons') as $coupons) {
            $restricted = [];
            foreach ($this->in('SELECT DISTINCT coupon_id FROM coupon_products WHERE coupon_id IN', array_column($coupons, 'id')) as $row) {
                $restricted[(string) $row['coupon_id']] = true;
            }
            foreach ($coupons as $coupon) {
                $id = (string) $coupon['id'];
                $code = (string) $coupon['code'];
                $percent = $coupon['type'] === 'percentage';
                if (! $percent && $coupon['type'] !== 'fixed') {
                    yield new SourceRecord('discount_code', $id, $code, [], skipReason: 'paymenter-importer::messages.warnings.coupon_type');

                    continue;
                }
                $value = (string) ($coupon['value'] ?? '0');
                if ($percent && self::minor($value) % 100 !== 0) {
                    yield new SourceRecord('discount_code', $id, $code, [], skipReason: 'paymenter-importer::messages.warnings.coupon_fraction');

                    continue;
                }

                $warnings = [];
                $limited = isset($restricted[$id]) || ! in_array($coupon['applies_to'], ['all', 'price'], true);
                if ($limited) {
                    $warnings[] = 'coupon_restricted_inactive';
                }
                // 0 applies to every renewal and N above 1 to N billing periods; empty or 1 to the first only.
                $recurring = $coupon['recurring'];
                if ($recurring !== null && $recurring !== '' && ((int) $recurring === 0 || (int) $recurring > 1)) {
                    $warnings[] = 'coupon_recurring';
                }

                yield new SourceRecord('discount_code', $id, $code, [
                    'code' => $code,
                    'type' => $percent ? 'percent' : 'fixed',
                    'value' => $percent ? intdiv(self::minor($value), 100) : self::minor($value),
                    'currency' => $percent ? null : $currency,
                    'starts_at' => $coupon['starts_at'],
                    'ends_at' => $coupon['expires_at'],
                    'max_uses' => self::optionalCount($coupon['max_uses']),
                    'max_uses_per_customer' => self::optionalCount($coupon['max_uses_per_user']),
                    'active' => ! $limited,
                ], $warnings);
            }
        }
    }

    /**
     * Orders carry no status at the source: the status of the order's first invoice decides
     * (paid, cancelled or still open). An order without invoices is paid when one of its
     * services ever ran, and pending otherwise.
     *
     * @return Generator<SourceRecord>
     */
    private function orders(): Generator
    {
        foreach ($this->batches('SELECT id, user_id, currency_code, created_at FROM orders') as $orders) {
            $ids = array_column($orders, 'id');
            $services = $this->servicesByOrder($ids);
            $configuration = $this->serviceConfiguration(array_merge(...array_map(static fn (array $rows): array => array_column($rows, 'id'), array_values($services)) ?: [[]]));
            $firstInvoices = $this->firstInvoices($ids);

            foreach ($orders as $order) {
                $id = (string) $order['id'];
                $rows = $services[$id] ?? [];
                $label = 'PM-'.$id;
                if ($rows === []) {
                    yield new SourceRecord('order', $id, $label, [], skipReason: 'paymenter-importer::messages.warnings.order_without_services');

                    continue;
                }

                $status = match ($firstInvoices[$id]['status'] ?? null) {
                    'paid' => 'paid',
                    'cancelled' => 'cancelled',
                    'pending' => 'pending',
                    default => array_intersect(array_column($rows, 'status'), ['active', 'suspended', 'cancelled']) !== [] ? 'paid' : 'pending',
                };

                $items = [];
                foreach ($rows as $service) {
                    $product = $this->catalog()['products'][(string) $service['product_id']] ?? null;
                    $items[] = [
                        'product' => self::productKey($service['product_id'], $service['plan_id']),
                        'label' => $this->serviceLabel($service, $product),
                        'quantity' => max(1, (int) $service['quantity']),
                        'unit_amount' => self::minor($service['price']),
                        'options' => $configuration[(string) $service['id']] ?? [],
                    ];
                }

                yield new SourceRecord('order', $id, $label, [
                    'number' => $label,
                    'customer' => $order['user_id'],
                    'currency' => strtoupper((string) $order['currency_code']),
                    'status' => $status,
                    'created_at' => $order['created_at'],
                    'items' => $items,
                ]);
            }
        }
    }

    /**
     * Invoices keep their number. The first invoice of an order belongs to that order; any
     * later invoice (a renewal) gets an order of its own, as Agovena does for renewals.
     *
     * @return Generator<SourceRecord>
     */
    private function invoices(): Generator
    {
        $includesTax = ($this->settings()['tax_type'] ?? 'inclusive') !== 'exclusive';
        $gateways = [];
        foreach ($this->db->select("SELECT id, name, extension FROM extensions WHERE type = 'gateway'") as $gateway) {
            $gateways[(string) $gateway['id']] = (string) ($gateway['extension'] ?: $gateway['name']);
        }

        foreach ($this->batches('SELECT id, number, status, due_at, currency_code, user_id, created_at FROM invoices') as $invoices) {
            $ids = array_column($invoices, 'id');
            $items = $this->grouped('invoice_id', $this->in('SELECT id, invoice_id, price, quantity, description, reference_type, reference_id FROM invoice_items WHERE invoice_id IN', $ids, 'ORDER BY id'));
            $transactions = $this->grouped('invoice_id', $this->in('SELECT invoice_id, gateway_id, amount, refunded_amount, transaction_id, status, created_at, is_credit_transaction FROM invoice_transactions WHERE invoice_id IN', $ids, 'ORDER BY id'));
            $snapshots = [];
            foreach ($this->in('SELECT invoice_id, name, properties, tax_name, tax_rate, tax_country FROM invoice_snapshots WHERE invoice_id IN', $ids, 'ORDER BY id') as $snapshot) {
                $snapshots[(string) $snapshot['invoice_id']] = $snapshot;
            }
            $adjusted = [];
            foreach ($this->in('SELECT DISTINCT invoice_id FROM adjustment_notes WHERE invoice_id IN', $ids) as $row) {
                $adjusted[(string) $row['invoice_id']] = true;
            }
            $orderOf = $this->invoiceOrders($ids);

            foreach ($invoices as $invoice) {
                $id = (string) $invoice['id'];
                $number = trim((string) ($invoice['number'] ?? '')) !== '' ? trim((string) $invoice['number']) : $id;
                if ($invoice['status'] === 'draft') {
                    yield new SourceRecord('invoice', $id, $number, [], skipReason: 'draft_invoice_skipped');

                    continue;
                }
                $status = match ($invoice['status']) {
                    'paid' => 'paid',
                    'cancelled' => 'void',
                    default => 'issued',
                };

                $snapshot = $snapshots[$id] ?? null;
                $billing = [];
                if ($snapshot !== null) {
                    $properties = json_decode((string) ($snapshot['properties'] ?? ''), true);
                    $properties = is_array($properties) ? $properties : [];
                    $billing = array_filter(['name' => $snapshot['name']], static fn (mixed $value): bool => is_string($value) && trim($value) !== '');
                    foreach (self::ADDRESS_KEYS as $field => $key) {
                        if (isset($properties[$key]) && is_scalar($properties[$key]) && trim((string) $properties[$key]) !== '') {
                            $billing[$field] = trim((string) $properties[$key]);
                        }
                    }
                }
                $rate = $snapshot !== null && $snapshot['tax_rate'] !== null ? (int) round(((float) $snapshot['tax_rate']) * 100) : 0;

                $data = [
                    'number' => $number,
                    'customer' => $invoice['user_id'],
                    'currency' => strtoupper((string) $invoice['currency_code']),
                    'status' => $status,
                    'issued_at' => $invoice['created_at'],
                    'due_at' => $invoice['due_at'],
                    'items' => array_map(static fn (array $item): array => [
                        'label' => trim((string) $item['description']) !== '' ? (string) $item['description'] : 'Item '.$item['id'],
                        'quantity' => max(1, (int) $item['quantity']),
                        'unit_amount' => self::minor($item['price']),
                    ], $items[$id] ?? []),
                    'prices_include_tax' => $includesTax,
                    'tax_rate_name' => $rate > 0 ? $snapshot['tax_name'] : null,
                    'tax_rate_bps' => $rate,
                    'billing' => $billing,
                    'transactions' => array_map(static fn (array $transaction): array => [
                        'amount' => self::minor($transaction['amount']),
                        'refunded_amount' => self::minor($transaction['refunded_amount']),
                        'status' => $transaction['status'] === 'succeeded' ? 'succeeded' : (string) $transaction['status'],
                        'reference' => $transaction['transaction_id'],
                        'gateway' => (int) $transaction['is_credit_transaction'] === 1
                            ? 'credit'
                            : ($gateways[(string) $transaction['gateway_id']] ?? 'paymenter'),
                        'paid_at' => $transaction['created_at'],
                    ], $transactions[$id] ?? []),
                ];
                if (isset($orderOf[$id])) {
                    $data['order'] = $orderOf[$id];
                } else {
                    $data['order_number'] = 'PM-INV-'.$number;
                }

                yield new SourceRecord('invoice', $id, $number, $data, isset($adjusted[$id]) ? ['adjustment_notes_not_imported'] : []);
            }
        }
    }

    /** @return Generator<SourceRecord> */
    private function credits(): Generator
    {
        foreach ($this->batches('SELECT id, user_id, currency_code, amount FROM credits WHERE amount > 0') as $credits) {
            foreach ($credits as $credit) {
                yield new SourceRecord('credit_balance', (string) $credit['id'], (string) $credit['amount'].' '.$credit['currency_code'], [
                    'customer' => $credit['user_id'],
                    'amount' => self::minor($credit['amount']),
                    'currency' => strtoupper((string) $credit['currency_code']),
                ]);
            }
        }
    }

    /**
     * A service on a plan that renews by day, week, month or year is also a subscription: the
     * period it is paid for and its status. Hourly plans have no Agovena interval.
     *
     * @return Generator<SourceRecord>
     */
    private function subscriptions(): Generator
    {
        $sql = 'SELECT s.id, s.status, s.order_id, s.product_id, s.user_id, s.currency_code, s.quantity, s.price, s.plan_id, s.expires_at, s.created_at, s.updated_at, p.billing_period, p.billing_unit'
            ." FROM services s JOIN plans p ON p.id = s.plan_id WHERE p.type = 'recurring' AND p.billing_unit IN ('day', 'week', 'month', 'year')";
        foreach ($this->batches($sql, 's.id') as $services) {
            $cancellations = $this->cancellations(array_column($services, 'id'));
            foreach ($services as $service) {
                $id = (string) $service['id'];
                $status = match ($service['status']) {
                    'active' => 'active',
                    'suspended' => 'past_due',
                    'cancelled' => 'cancelled',
                    default => 'pending',
                };
                $end = $service['expires_at'];
                $start = $end !== null ? self::subtractPeriod($end, (string) $service['billing_unit'], max(1, (int) $service['billing_period'])) : null;
                $cancelledAt = $status === 'cancelled' ? ($cancellations[$id] ?? $service['updated_at']) : null;

                yield new SourceRecord('subscription', $id, 'PM-SUB-'.$id, [
                    'number' => 'PM-SUB-'.$id,
                    'customer' => $service['user_id'],
                    'product' => self::productKey($service['product_id'], $service['plan_id']),
                    'order' => $service['order_id'],
                    'status' => $status,
                    'interval' => (string) $service['billing_unit'],
                    'interval_count' => max(1, (int) $service['billing_period']),
                    'price' => self::minor($service['price']),
                    'currency' => strtoupper((string) $service['currency_code']),
                    'quantity' => max(1, (int) $service['quantity']),
                    'current_period_start' => $start,
                    'current_period_end' => $end,
                    'next_billing_at' => in_array($status, ['active', 'past_due'], true) ? $end : null,
                    'cancelled_at' => $cancelledAt,
                    'ended_at' => $status === 'cancelled' && $end !== null && strtotime($end) < time() ? $end : null,
                ]);
            }
        }
    }

    /**
     * Services keep their reference to the server at the provider: Paymenter's server
     * integrations find a server by the service id, so that is the external reference. The
     * import never contacts the provider.
     *
     * @return Generator<SourceRecord>
     */
    private function services(): Generator
    {
        $servers = [];
        foreach ($this->db->select("SELECT id, extension FROM extensions WHERE type = 'server'") as $server) {
            $servers[(string) $server['id']] = (string) $server['extension'];
        }
        $recurringPlans = [];
        foreach ($this->catalog()['plans'] as $plans) {
            foreach ($plans as $plan) {
                if ($plan['type'] === 'recurring' && in_array($plan['billing_unit'], self::INTERVALS, true)) {
                    $recurringPlans[(string) $plan['id']] = true;
                }
            }
        }

        foreach ($this->batches('SELECT id, status, order_id, product_id, user_id, plan_id, label, expires_at, created_at, updated_at FROM services') as $services) {
            $ids = array_column($services, 'id');
            $configuration = $this->serviceConfiguration($ids);
            $properties = $this->properties(self::MORPH_SERVICE, $ids);
            $cancellations = $this->cancellations($ids);
            foreach ($services as $service) {
                $id = (string) $service['id'];
                $product = $this->catalog()['products'][(string) $service['product_id']] ?? null;
                $server = $product !== null && $product['server_id'] !== null ? ($servers[(string) $product['server_id']] ?? null) : null;
                $status = match ($service['status']) {
                    'active' => 'active',
                    'suspended' => 'suspended',
                    'cancelled' => 'terminated',
                    default => 'pending',
                };

                yield new SourceRecord('service', $id, 'PM-SVC-'.$id, [
                    'number' => 'PM-SVC-'.$id,
                    'customer' => $service['user_id'],
                    'status' => $status,
                    'product' => self::productKey($service['product_id'], $service['plan_id']),
                    'order' => $service['order_id'],
                    'subscription' => isset($recurringPlans[(string) $service['plan_id']]) ? $id : null,
                    'external_ref' => $server !== null ? $id : null,
                    'meta' => array_filter([
                        'source' => 'paymenter',
                        'source_service_id' => $id,
                        'source_server' => $server,
                        'label' => $service['label'],
                        'expires_at' => $service['expires_at'],
                        'configuration' => $configuration[$id] ?? [],
                        'properties' => $properties[$id] ?? [],
                    ], static fn (mixed $value): bool => $value !== null && $value !== [] && $value !== ''),
                    'created_at' => $service['created_at'],
                    'activated_at' => in_array($service['status'], ['active', 'suspended'], true) ? $service['created_at'] : null,
                    'terminated_at' => $status === 'terminated' ? ($cancellations[$id] ?? $service['updated_at']) : null,
                ], $server !== null ? ['service_unmanaged'] : []);
            }
        }
    }

    /** @return Generator<SourceRecord> */
    private function tickets(): Generator
    {
        foreach ($this->batches('SELECT id, subject, status, priority, department, user_id, service_id, created_at FROM tickets') as $tickets) {
            $ids = array_column($tickets, 'id');
            $messages = $this->grouped('ticket_id', $this->in('SELECT id, ticket_id, user_id, message, created_at FROM ticket_messages WHERE ticket_id IN', $ids, 'ORDER BY id'));
            $attachments = [];
            if ($this->db->hasTable('ticket_message_attachments')) {
                foreach ($this->in('SELECT DISTINCT m.ticket_id FROM ticket_message_attachments a JOIN ticket_messages m ON m.id = a.ticket_message_id WHERE m.ticket_id IN', $ids) as $row) {
                    $attachments[(string) $row['ticket_id']] = true;
                }
            }
            foreach ($tickets as $ticket) {
                $id = (string) $ticket['id'];
                yield new SourceRecord('ticket', $id, 'PM-T-'.$id.' '.$ticket['subject'], [
                    'number' => 'PM-T-'.$id,
                    'customer' => $ticket['user_id'],
                    'subject' => (string) $ticket['subject'],
                    'status' => match ($ticket['status']) {
                        'replied' => 'answered',
                        'closed' => 'closed',
                        default => 'open',
                    },
                    'priority' => match ($ticket['priority']) {
                        'low' => 'low',
                        'high' => 'high',
                        default => 'normal',
                    },
                    'department' => $ticket['department'],
                    'created_at' => $ticket['created_at'],
                    'service' => $ticket['service_id'],
                    'messages' => array_map(static fn (array $message): array => [
                        'author' => (string) $message['user_id'] === (string) $ticket['user_id'] ? 'customer' : 'staff',
                        'body' => (string) $message['message'],
                        'created_at' => $message['created_at'],
                    ], $messages[$id] ?? []),
                ], isset($attachments[$id]) ? ['attachments_not_imported'] : []);
            }
        }
    }

    /**
     * Rows of a table in batches by id, so a large source never sits in memory at once.
     *
     * @return Generator<list<array<string, string|null>>>
     */
    private function batches(string $select, string $idColumn = 'id'): Generator
    {
        $last = 0;
        $where = str_contains($select, ' WHERE ') ? ' AND ' : ' WHERE ';
        while (true) {
            $rows = $this->db->select($select.$where.$idColumn.' > ? ORDER BY '.$idColumn.' LIMIT '.self::BATCH, [$last]);
            if ($rows === []) {
                return;
            }
            yield $rows;
            $last = (int) end($rows)['id'];
            if (count($rows) < self::BATCH) {
                return;
            }
        }
    }

    /**
     * @param  list<string|null>  $ids
     * @return list<array<string, string|null>>
     */
    private function in(string $select, array $ids, string $suffix = ''): array
    {
        $ids = array_values(array_filter($ids, static fn (?string $id): bool => $id !== null && $id !== ''));
        if ($ids === []) {
            return [];
        }

        return $this->db->select($select.' ('.implode(', ', array_fill(0, count($ids), '?')).') '.$suffix, array_map('intval', $ids));
    }

    /**
     * @param  list<array<string, string|null>>  $rows
     * @return array<string, list<array<string, string|null>>>
     */
    private function grouped(string $key, array $rows): array
    {
        $grouped = [];
        foreach ($rows as $row) {
            $grouped[(string) $row[$key]][] = $row;
        }

        return $grouped;
    }

    /**
     * @param  list<string|null>  $ids
     * @return array<string, array<string, string>>
     */
    private function properties(string $type, array $ids): array
    {
        $values = [];
        $ids = array_values(array_filter($ids, static fn (?string $id): bool => $id !== null));
        if ($ids === []) {
            return [];
        }
        $rows = $this->db->select(
            'SELECT model_id, `key`, value FROM properties WHERE model_type = ? AND model_id IN ('.implode(', ', array_fill(0, count($ids), '?')).') ORDER BY id',
            [$type, ...array_map('intval', $ids)],
        );
        foreach ($rows as $row) {
            $key = (string) $row['key'];
            if (preg_match('/\A[A-Za-z0-9_.-]{1,64}\z/', $key) === 1 && $row['value'] !== null) {
                $values[(string) $row['model_id']][$key] = mb_substr((string) $row['value'], 0, 1000);
            }
        }

        return $values;
    }

    /**
     * @param  list<string|null>  $orderIds
     * @return array<string, list<array<string, string|null>>>
     */
    private function servicesByOrder(array $orderIds): array
    {
        return $this->grouped('order_id', $this->in('SELECT id, order_id, product_id, plan_id, quantity, price, status, label FROM services WHERE order_id IN', $orderIds, 'ORDER BY id'));
    }

    /**
     * The chosen configurable options of services, as label and value.
     *
     * @param  list<string|null>  $serviceIds
     * @return array<string, list<array{label: string, value: string}>>
     */
    private function serviceConfiguration(array $serviceIds): array
    {
        $ids = array_values(array_filter($serviceIds, static fn (?string $id): bool => $id !== null));
        if ($ids === []) {
            return [];
        }
        $options = $this->configOptions()['options'];
        $configuration = [];
        $rows = $this->db->select(
            'SELECT configurable_id, config_option_id, config_value_id FROM service_configs WHERE configurable_type = ? AND configurable_id IN ('.implode(', ', array_fill(0, count($ids), '?')).') ORDER BY id',
            [self::MORPH_SERVICE, ...array_map('intval', $ids)],
        );
        foreach ($rows as $row) {
            $option = $options[(string) $row['config_option_id']] ?? null;
            $value = $options[(string) $row['config_value_id']] ?? null;
            if ($option === null) {
                continue;
            }
            $configuration[(string) $row['configurable_id']][] = [
                'label' => (string) $option['name'],
                'value' => $value !== null ? (string) $value['name'] : (string) $row['config_value_id'],
            ];
        }

        return $configuration;
    }

    /**
     * The first issued invoice of each order (its id and status), found through the services
     * its lines are for.
     *
     * @param  list<string|null>  $orderIds
     * @return array<string, array{id: string, status: string}>
     */
    private function firstInvoices(array $orderIds): array
    {
        $first = [];
        $ids = array_values(array_filter($orderIds, static fn (?string $id): bool => $id !== null));
        if ($ids === []) {
            return [];
        }
        $rows = $this->db->select(
            "SELECT s.order_id, i.id, i.status FROM invoice_items ii JOIN services s ON s.id = ii.reference_id JOIN invoices i ON i.id = ii.invoice_id WHERE ii.reference_type = ? AND i.status <> 'draft' AND s.order_id IN (".implode(', ', array_fill(0, count($ids), '?')).') ORDER BY i.id',
            [self::MORPH_SERVICE, ...array_map('intval', $ids)],
        );
        foreach ($rows as $row) {
            $first[(string) $row['order_id']] ??= ['id' => (string) $row['id'], 'status' => (string) $row['status']];
        }

        return $first;
    }

    /**
     * For invoices that are the first invoice of an order: the order id.
     *
     * @param  list<string|null>  $invoiceIds
     * @return array<string, string>
     */
    private function invoiceOrders(array $invoiceIds): array
    {
        $ids = array_values(array_filter($invoiceIds, static fn (?string $id): bool => $id !== null));
        if ($ids === []) {
            return [];
        }
        $orders = array_column($this->db->select(
            'SELECT DISTINCT s.order_id FROM invoice_items ii JOIN services s ON s.id = ii.reference_id WHERE ii.reference_type = ? AND ii.invoice_id IN ('.implode(', ', array_fill(0, count($ids), '?')).')',
            [self::MORPH_SERVICE, ...array_map('intval', $ids)],
        ), 'order_id');
        $result = [];
        foreach ($this->firstInvoices($orders) as $orderId => $invoice) {
            $result[$invoice['id']] = (string) $orderId;
        }

        return $result;
    }

    /**
     * @param  list<string|null>  $serviceIds
     * @return array<string, string>
     */
    private function cancellations(array $serviceIds): array
    {
        $dates = [];
        foreach ($this->in('SELECT service_id, created_at FROM service_cancellations WHERE service_id IN', $serviceIds, 'ORDER BY id') as $row) {
            if ($row['created_at'] !== null) {
                $dates[(string) $row['service_id']] ??= (string) $row['created_at'];
            }
        }

        return $dates;
    }

    /**
     * Products with each of their plans (or null for a product without plans) and the plan count.
     *
     * @return Generator<array{0: array<string, string|null>, 1: array<string, string|null>|null, 2: int}>
     */
    private function productRows(): Generator
    {
        $catalog = $this->catalog();
        foreach ($catalog['products'] as $id => $product) {
            $plans = $catalog['plans'][$id] ?? [];
            if ($plans === []) {
                yield [$product, null, 0];

                continue;
            }
            foreach ($plans as $plan) {
                yield [$product, $plan, count($plans)];
            }
        }
    }

    /**
     * @return array{products: array<string, array<string, string|null>>, plans: array<string, list<array<string, string|null>>>, prices: array<string, list<array<string, string|null>>>}
     */
    private function catalog(): array
    {
        if ($this->catalog !== null) {
            return $this->catalog;
        }

        $products = [];
        foreach ($this->db->select('SELECT id, category_id, name, description, server_id FROM products ORDER BY id') as $product) {
            $products[(string) $product['id']] = $product;
        }
        $plans = $this->grouped('priceable_id', $this->db->select(
            'SELECT id, name, priceable_id, type, billing_period, billing_unit FROM plans WHERE priceable_type = ? ORDER BY sort, id',
            [self::MORPH_PRODUCT],
        ));
        $prices = $this->grouped('plan_id', $this->db->select('SELECT plan_id, price, setup_fee, currency_code FROM prices ORDER BY id'));

        return $this->catalog = ['products' => $products, 'plans' => $plans, 'prices' => $prices];
    }

    /**
     * @return array{options: array<string, array<string, string|null>>, children: array<string, list<array<string, string|null>>>, byProduct: array<string, list<string>>}
     */
    private function configOptions(): array
    {
        if ($this->configOptions !== null) {
            return $this->configOptions;
        }

        $options = [];
        $children = [];
        foreach ($this->db->select('SELECT id, name, env_variable, type, parent_id, hidden FROM config_options ORDER BY sort, id') as $option) {
            $options[(string) $option['id']] = $option;
            if ($option['parent_id'] !== null) {
                $children[(string) $option['parent_id']][] = $option;
            }
        }
        $byProduct = [];
        foreach ($this->db->select('SELECT config_option_id, product_id FROM config_option_products ORDER BY id') as $link) {
            $byProduct[(string) $link['product_id']][] = (string) $link['config_option_id'];
        }

        return $this->configOptions = ['options' => $options, 'children' => $children, 'byProduct' => $byProduct];
    }

    /**
     * Configurable options of a product, priced for the given plan: an option value costs what
     * its plan with the same billing period costs, in the product currency. $unpriced tells
     * whether a value has prices at the source but none for this period and currency.
     *
     * @param  array<string, string|null>  $plan
     * @return list<array<string, mixed>>
     */
    private function productOptions(string $productId, array $plan, string $currency, bool &$unpriced): array
    {
        $config = $this->configOptions();
        $optionPlans = null;
        $options = [];
        foreach ($config['byProduct'][$productId] ?? [] as $optionId) {
            $option = $config['options'][$optionId] ?? null;
            if ($option === null || $option['parent_id'] !== null || (int) $option['hidden'] === 1
                || ! in_array($option['type'], self::OPTION_TYPES, true)) {
                continue;
            }
            $optionPlans ??= $this->optionPrices();
            $entry = [
                'key' => trim((string) $option['env_variable']) !== '' ? (string) $option['env_variable'] : (string) $option['name'],
                'label' => (string) $option['name'],
                'type' => (string) $option['type'],
                'required' => in_array($option['type'], ['select', 'radio', 'slider'], true),
            ];
            if (in_array($option['type'], ['select', 'radio', 'checkbox', 'slider'], true)) {
                $choices = [];
                foreach ($config['children'][$optionId] ?? [] as $child) {
                    if ((int) $child['hidden'] === 1) {
                        continue;
                    }
                    $price = $optionPlans[(string) $child['id']][self::periodKey($plan)][$currency] ?? null;
                    // A value priced at the source, but not for this plan's period or currency.
                    if ($price === null && isset($optionPlans[(string) $child['id']])) {
                        $unpriced = true;
                    }
                    $choices[] = [
                        'value' => trim((string) $child['env_variable']) !== '' ? (string) $child['env_variable'] : (string) $child['id'],
                        'label' => (string) $child['name'],
                        'price' => $price ?? 0,
                    ];
                }
                if ($choices === []) {
                    continue;
                }
                $entry['choices'] = $choices;
            }
            $options[] = $entry;
        }

        return $options;
    }

    /**
     * Option value prices: option id, then billing period, then currency, in minor units.
     *
     * @return array<string, array<string, array<string, int>>>
     */
    private function optionPrices(): array
    {
        $prices = $this->grouped('plan_id', $this->db->select(
            'SELECT pr.plan_id, pr.price, pr.currency_code FROM prices pr JOIN plans p ON p.id = pr.plan_id WHERE p.priceable_type = ?',
            [self::MORPH_CONFIG_OPTION],
        ));
        $result = [];
        foreach ($this->db->select('SELECT id, priceable_id, type, billing_period, billing_unit FROM plans WHERE priceable_type = ?', [self::MORPH_CONFIG_OPTION]) as $plan) {
            foreach ($prices[(string) $plan['id']] ?? [] as $price) {
                $result[(string) $plan['priceable_id']][self::periodKey($plan)][strtoupper((string) $price['currency_code'])] = self::minor($price['price']);
            }
        }

        return $result;
    }

    /** @param  array<string, string|null>  $plan */
    private static function periodKey(array $plan): string
    {
        return $plan['type'] === 'recurring' ? $plan['billing_period'].' '.$plan['billing_unit'] : 'once';
    }

    /** @param  array<string, string|null>  $plan */
    private function planLabel(array $plan): string
    {
        if (trim((string) $plan['name']) !== '') {
            return trim((string) $plan['name']);
        }
        if ($plan['type'] !== 'recurring') {
            return __('paymenter-importer::messages.plans.once');
        }

        return trans_choice('paymenter-importer::messages.plans.'.$plan['billing_unit'], max(1, (int) $plan['billing_period']), ['count' => max(1, (int) $plan['billing_period'])]);
    }

    /**
     * @param  array<string, string|null>  $service
     * @param  array<string, string|null>|null  $product
     */
    private function serviceLabel(array $service, ?array $product): string
    {
        $name = $product !== null ? (string) $product['name'] : 'PM-SVC-'.$service['id'];
        $label = trim((string) ($service['label'] ?? ''));

        return $label !== '' ? $name.' ('.$label.')' : $name;
    }

    /** @return array<string, string> */
    private function settings(): array
    {
        if ($this->settings !== null) {
            return $this->settings;
        }
        $settings = [];
        foreach ($this->db->select("SELECT `key`, value FROM settings WHERE settingable_type IS NULL AND `key` IN ('default_currency', 'tax_type', 'tax_enabled')") as $row) {
            $settings[(string) $row['key']] = (string) $row['value'];
        }

        return $this->settings = $settings;
    }

    private function defaultCurrency(): string
    {
        $currency = strtoupper(trim($this->settings()['default_currency'] ?? ''));
        if (preg_match('/\A[A-Z]{3}\z/', $currency) === 1) {
            return $currency;
        }

        return strtoupper((string) ($this->db->value('SELECT code FROM currencies ORDER BY code LIMIT 1') ?? 'USD'));
    }

    private function countRows(string $sql): int
    {
        return (int) ($this->db->value($sql) ?? 0);
    }

    private static function productKey(?string $productId, ?string $planId): ?string
    {
        if ($productId === null || $productId === '') {
            return null;
        }

        return $planId !== null && $planId !== '' ? $productId.'-'.$planId : $productId;
    }

    /**
     * A decimal amount as integer minor units, exactly (no floating point): "11.5" is 1150,
     * "-0.02" is -2. Amounts with more than two decimals are rounded half up.
     */
    public static function minor(?string $amount): int
    {
        $amount = trim((string) $amount);
        if (preg_match('/\A(-?)(\d*)(?:\.(\d*))?\z/', $amount, $match) !== 1 || ($match[2] === '' && ($match[3] ?? '') === '')) {
            return 0;
        }
        $fraction = str_pad($match[3] ?? '', 3, '0');
        $cents = (int) $match[2] * 100 + (int) substr($fraction, 0, 2) + ((int) $fraction[2] >= 5 ? 1 : 0);

        return $match[1] === '-' ? -$cents : $cents;
    }

    private static function optionalCount(?string $value): ?int
    {
        return $value !== null && $value !== '' && (int) $value > 0 ? (int) $value : null;
    }

    private static function subtractPeriod(string $end, string $unit, int $count): ?string
    {
        $time = strtotime($end.' -'.$count.' '.$unit);

        return $time === false ? null : date('Y-m-d H:i:s', $time);
    }

    /** Descriptions are HTML at the source; Agovena shows plain text. */
    private static function plainText(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }
        $text = (string) preg_replace('/<\s*(br|\/p|\/div|\/li|\/h[1-6])\b[^>]*>/i', "\n", $value);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = (string) preg_replace("/[ \t]+/", ' ', $text);
        $text = trim((string) preg_replace("/\n\s*\n+/", "\n\n", $text));

        return $text === '' ? null : $text;
    }
}
