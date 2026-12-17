<?php

declare(strict_types=1);

namespace Agovena\Extensions\WhmcsImporter;

use App\Agovena\Imports\Contracts\ImportSourceReader;
use App\Agovena\Imports\Sources\SourceRecord;
use Generator;

/**
 * Reads a WHMCS database (8.0 to 9.0, as WHMCS documents its tables and API fields) and hands
 * every record to Core in Agovena's import shape. Large tables are read in batches by id; the
 * catalog (products, prices, configurable options) is read once.
 *
 * Every query names its columns. Never read: service passwords, card and bank fields, security
 * answers, two-factor data, reset and remember tokens, order transfer codes, fraud data, gateway
 * and server settings. WHMCS encrypts several of these; the importer does not decrypt anything.
 */
final class WhmcsReader implements ImportSourceReader
{
    private const BATCH = 500;

    /** Billing cycles with a price column, their Agovena interval and count, and setup fee column. */
    private const CYCLES = [
        'monthly' => ['Monthly', 'month', 1, 'msetupfee'],
        'quarterly' => ['Quarterly', 'month', 3, 'qsetupfee'],
        'semiannually' => ['Semi-Annually', 'month', 6, 'ssetupfee'],
        'annually' => ['Annually', 'year', 1, 'asetupfee'],
        'biennially' => ['Biennially', 'year', 2, 'bsetupfee'],
        'triennially' => ['Triennially', 'year', 3, 'tsetupfee'],
    ];

    /** Configurable option types by their stored number. */
    private const OPTION_TYPES = [1 => 'select', 2 => 'radio', 3 => 'checkbox', 4 => 'number'];

    /** @var array<string, string>|null */
    private ?array $settings = null;

    /** @var array{byId: array<string, string>, default: string}|null */
    private ?array $currencies = null;

    /** @var array<string, string> client id to currency code, per batch */
    private array $clientCurrency = [];

    /** @var array{products: array<string, array<string, string|null>>, prices: array<string, array<string, array<string, string|null>>>, used: array<string, array<string, true>>}|null */
    private ?array $catalog = null;

    /** @var list<array{0: array<string, string|null>, 1: string, 2: int, 3: string|null}>|null */
    private ?array $productRows = null;

    /** @var array<string, true> product keys that get a product record */
    private array $productKeys = [];

    /** @var array<string, bool> */
    private array $optionalTables = [];

    /** @var array{options: array<string, array<string, string|null>>, subs: array<string, list<array<string, string|null>>>, byProduct: array<string, list<string>>, prices: array<string, array<string, array<string, string|null>>>}|null */
    private ?array $configOptions = null;

    public function __construct(private readonly WhmcsDatabase $db) {}

    public function entities(): array
    {
        return ['category', 'product', 'customer', 'discount_code', 'order', 'invoice', 'credit_balance', 'subscription', 'service', 'domain', 'ticket'];
    }

    public function count(string $entity): int
    {
        return match ($entity) {
            'category' => $this->countRows('SELECT COUNT(*) FROM tblproductgroups'),
            'product' => count($this->productRows()),
            'customer' => $this->countRows('SELECT COUNT(*) FROM tblclients'),
            'discount_code' => $this->countRows('SELECT COUNT(*) FROM tblpromotions'),
            'order' => $this->countRows('SELECT COUNT(*) FROM tblorders'),
            'invoice' => $this->countRows('SELECT COUNT(*) FROM tblinvoices'),
            'credit_balance' => $this->countRows('SELECT COUNT(*) FROM tblclients WHERE credit > 0'),
            'subscription' => $this->countRows('SELECT COUNT(*) FROM tblhosting WHERE billingcycle IN ('.self::recurringCycleList().')'),
            'service' => $this->countRows('SELECT COUNT(*) FROM tblhosting'),
            'domain' => $this->countRows('SELECT COUNT(*) FROM tbldomains'),
            'ticket' => $this->countRows('SELECT COUNT(*) FROM tbltickets'),
            default => 0,
        };
    }

    public function records(string $entity): iterable
    {
        return match ($entity) {
            'category' => $this->categories(),
            'product' => $this->products(),
            'customer' => $this->customers(),
            'discount_code' => $this->promotions(),
            'order' => $this->orders(),
            'invoice' => $this->invoices(),
            'credit_balance' => $this->credits(),
            'subscription' => $this->subscriptions(),
            'service' => $this->services(),
            'domain' => $this->domains(),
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
        foreach ($this->db->select('SELECT id, name FROM tblproductgroups ORDER BY id') as $group) {
            yield new SourceRecord('category', (string) $group['id'], (string) $group['name'], [
                'name' => (string) $group['name'],
            ]);
        }
    }

    /**
     * One record per product and billing cycle: in Agovena price and period belong to the
     * product. A recurring product gets a record for every cycle it offers in the default
     * currency, and for a cycle existing services still use.
     *
     * @return Generator<SourceRecord>
     */
    private function products(): Generator
    {
        $currency = $this->currencies()['default'];
        $counts = [];
        foreach ($this->productRows() as [$product]) {
            $counts[(string) $product['id']] = ($counts[(string) $product['id']] ?? 0) + 1;
        }

        foreach ($this->productRows() as [$product, $cycle, , $skip]) {
            $productId = (string) $product['id'];
            if ($skip !== null) {
                yield new SourceRecord('product', $productId, (string) $product['name'], [], skipReason: $skip);

                continue;
            }

            $prices = $this->catalog()['prices'][$productId] ?? [];
            $warnings = [];
            $main = $this->cyclePrice($prices[$currency] ?? null, $cycle);
            if ($main === null) {
                $main = 0;
                $warnings[] = 'whmcs-importer::messages.warnings.cycle_not_offered';
            }
            $others = [];
            foreach ($prices as $code => $row) {
                $amount = $this->cyclePrice($row, $cycle);
                if ($code !== $currency && $amount !== null) {
                    $others[] = ['currency' => $code, 'amount' => $amount];
                }
                $setup = self::CYCLES[$cycle][3] ?? 'msetupfee';
                if (self::minor($row[$setup] ?? null) > 0) {
                    $warnings[] = 'setup_fee_dropped';
                }
            }

            $recurring = isset(self::CYCLES[$cycle]);
            $label = $counts[$productId] > 1 ? $product['name'].' ('.__('whmcs-importer::messages.cycles.'.$cycle).')' : (string) $product['name'];
            $unpriced = false;
            yield new SourceRecord('product', self::productKey($productId, $cycle), $label, [
                'name' => $label,
                'description' => self::plainText($product['description']),
                'category' => $product['gid'] !== null && (int) $product['gid'] > 0 ? (string) $product['gid'] : null,
                'price' => $main,
                'currency' => $currency,
                'prices' => $others,
                'billing' => $recurring ? 'recurring' : 'one_time',
                'interval' => $recurring ? self::CYCLES[$cycle][1] : null,
                'interval_count' => $recurring ? self::CYCLES[$cycle][2] : null,
                'options' => $this->productOptions($productId, $cycle, $currency, $unpriced),
            ], array_values(array_unique([...$warnings, ...($unpriced ? ['whmcs-importer::messages.warnings.option_quantity_price'] : [])])));
        }
    }

    /** @return Generator<SourceRecord> */
    private function customers(): Generator
    {
        $taxId = $this->hasOptional('tblclients', ['tax_id']);
        $sql = 'SELECT id, firstname, lastname, companyname, email, address1, address2, city, state, postcode, country, phonenumber, currency, status, datecreated'.($taxId ? ', tax_id' : '').' FROM tblclients';
        foreach ($this->batches($sql) as $clients) {
            $ids = array_column($clients, 'id');
            $owners = [];
            foreach ($this->in('SELECT uc.client_id, u.email, u.password, u.email_verified_at FROM tblusers_clients uc JOIN tblusers u ON u.id = uc.auth_user_id WHERE uc.owner = 1 AND uc.client_id IN', $ids, 'ORDER BY uc.id') as $owner) {
                $owners[(string) $owner['client_id']] ??= $owner;
            }
            $others = [];
            foreach ($this->in('SELECT DISTINCT client_id FROM tblusers_clients WHERE owner = 0 AND client_id IN', $ids) as $row) {
                $others[(string) $row['client_id']] = true;
            }
            $contacts = $this->grouped('userid', $this->in('SELECT id, userid, firstname, lastname, companyname, address1, address2, city, state, postcode, country, phonenumber FROM tblcontacts WHERE userid IN', $ids, 'ORDER BY id'));

            foreach ($clients as $client) {
                $id = (string) $client['id'];
                $email = trim((string) $client['email']);
                $name = trim(trim((string) $client['firstname']).' '.trim((string) $client['lastname']));
                if ($name === '') {
                    $name = trim((string) $client['companyname']) ?: (strstr($email, '@', true) ?: $email);
                }

                $warnings = [];
                $owner = $owners[$id] ?? null;
                $sameLogin = $owner !== null && strcasecmp(trim((string) $owner['email']), $email) === 0;
                $closed = $client['status'] === 'Closed';
                if ($owner !== null && ! $sameLogin) {
                    $warnings[] = 'whmcs-importer::messages.warnings.owner_email_differs';
                }
                if ($closed) {
                    $warnings[] = 'whmcs-importer::messages.warnings.closed_account';
                }
                if (isset($others[$id])) {
                    $warnings[] = 'whmcs-importer::messages.warnings.additional_users';
                }

                yield new SourceRecord('customer', $id, $email, array_filter([
                    'email' => $email,
                    'name' => $name,
                    // Only the password of the login that is this account: another login (a
                    // reseller, a colleague) must not become this account's password.
                    'password_hash' => $sameLogin && ! $closed ? $owner['password'] : null,
                    'email_verified_at' => $sameLogin ? self::date($owner['email_verified_at']) : null,
                    'created_at' => self::date($client['datecreated']),
                    'address' => self::address($client),
                    'properties' => $taxId && trim((string) $client['tax_id']) !== '' ? ['tax_id' => trim((string) $client['tax_id'])] : [],
                    'addresses' => array_values(array_filter(array_map(static function (array $contact): array {
                        $contactName = trim(trim((string) $contact['firstname']).' '.trim((string) $contact['lastname']));

                        return array_filter(['label' => $contactName, 'name' => $contactName, ...self::address($contact)]);
                    }, $contacts[$id] ?? []), static fn (array $address): bool => count($address) > 2)),
                ], static fn (mixed $value): bool => $value !== null && $value !== [] && $value !== ''), $warnings);
            }
        }
    }

    /**
     * Promotions. Percentages and fixed amounts become discount codes; a fixed amount is in the
     * default currency. A promotion limited to products, cycles, new or existing clients, or
     * other services is imported switched off, because a wider discount would cost money.
     *
     * @return Generator<SourceRecord>
     */
    private function promotions(): Generator
    {
        $currency = $this->currencies()['default'];
        $sql = 'SELECT id, code, type, recurring, value, cycles, appliesto, requires, requiresexisting, startdate, expirationdate, maxuses, newsignups, existingclient, onceperclient FROM tblpromotions';
        foreach ($this->batches($sql) as $promotions) {
            foreach ($promotions as $promotion) {
                $id = (string) $promotion['id'];
                $code = (string) $promotion['code'];
                $percent = $promotion['type'] === 'Percentage';
                if (! $percent && $promotion['type'] !== 'Fixed Amount') {
                    yield new SourceRecord('discount_code', $id, $code, [], skipReason: 'whmcs-importer::messages.warnings.coupon_type');

                    continue;
                }
                $value = self::minor($promotion['value']);
                if ($percent && $value % 100 !== 0) {
                    yield new SourceRecord('discount_code', $id, $code, [], skipReason: 'whmcs-importer::messages.warnings.coupon_fraction');

                    continue;
                }

                $limited = trim((string) $promotion['appliesto']) !== ''
                    || trim((string) $promotion['cycles']) !== ''
                    || trim((string) $promotion['requires']) !== ''
                    || self::flag($promotion['requiresexisting'])
                    || self::flag($promotion['newsignups'])
                    || self::flag($promotion['existingclient']);
                $warnings = [];
                if ($limited) {
                    $warnings[] = 'coupon_restricted_inactive';
                }
                if (self::flag($promotion['recurring'])) {
                    $warnings[] = 'coupon_recurring';
                }

                yield new SourceRecord('discount_code', $id, $code, [
                    'code' => $code,
                    'type' => $percent ? 'percent' : 'fixed',
                    'value' => $percent ? intdiv($value, 100) : $value,
                    'currency' => $percent ? null : $currency,
                    'starts_at' => self::date($promotion['startdate']),
                    'ends_at' => self::date($promotion['expirationdate']),
                    'max_uses' => (int) $promotion['maxuses'] > 0 ? (int) $promotion['maxuses'] : null,
                    'max_uses_per_customer' => self::flag($promotion['onceperclient']) ? 1 : null,
                    'active' => ! $limited,
                ], $warnings);
            }
        }
    }

    /**
     * Orders with their services and domains as items. The order's invoice decides whether it
     * was paid; a cancelled or fraud order is cancelled; a free order that went active is paid.
     *
     * @return Generator<SourceRecord>
     */
    private function orders(): Generator
    {
        foreach ($this->batches('SELECT id, ordernum, userid, date, amount, invoiceid, status FROM tblorders') as $orders) {
            $ids = array_column($orders, 'id');
            $this->loadClientCurrencies(array_column($orders, 'userid'));
            $services = $this->grouped('orderid', $this->in('SELECT id, orderid, packageid, billingcycle, firstpaymentamount, domain FROM tblhosting WHERE orderid IN', $ids, 'ORDER BY id'));
            $domains = $this->grouped('orderid', $this->in('SELECT id, orderid, type, domain, firstpaymentamount, registrationperiod FROM tbldomains WHERE orderid IN', $ids, 'ORDER BY id'));
            $configuration = $this->serviceConfiguration(array_merge(...array_map(static fn (array $rows): array => array_column($rows, 'id'), array_values($services)) ?: [[]]));
            $invoiceStatus = [];
            foreach ($this->in('SELECT id, status FROM tblinvoices WHERE id IN', array_column($orders, 'invoiceid')) as $invoice) {
                $invoiceStatus[(string) $invoice['id']] = (string) $invoice['status'];
            }
            $addons = $this->addonsByOrder($ids);

            foreach ($orders as $order) {
                $id = (string) $order['id'];
                $number = self::orderNumber($order);
                if (! isset($services[$id]) && ! isset($domains[$id])) {
                    yield new SourceRecord('order', $id, $number, [], skipReason: 'whmcs-importer::messages.warnings.order_without_items');

                    continue;
                }

                $items = [];
                foreach ($services[$id] ?? [] as $service) {
                    $product = $this->catalog()['products'][(string) $service['packageid']] ?? null;
                    $label = $product !== null ? (string) $product['name'] : 'Service '.$service['id'];
                    $items[] = [
                        'product' => $this->serviceProductKey($service),
                        'label' => trim((string) $service['domain']) !== '' ? $label.' ('.trim((string) $service['domain']).')' : $label,
                        'quantity' => 1,
                        'unit_amount' => max(0, self::minor($service['firstpaymentamount'])),
                        'options' => $configuration[(string) $service['id']] ?? [],
                    ];
                }
                foreach ($domains[$id] ?? [] as $domain) {
                    $items[] = [
                        'product' => null,
                        'label' => trim((string) $domain['domain']).' ('.trim((string) $domain['type'].', '.max(1, (int) $domain['registrationperiod']).'y', ', ').')',
                        'quantity' => 1,
                        'unit_amount' => max(0, self::minor($domain['firstpaymentamount'])),
                        'options' => [],
                    ];
                }

                $invoice = $invoiceStatus[(string) $order['invoiceid']] ?? null;
                $status = match (true) {
                    in_array($order['status'], ['Cancelled', 'Fraud'], true) => 'cancelled',
                    in_array($invoice, ['Paid', 'Refunded'], true) => 'paid',
                    $invoice === 'Cancelled' => 'cancelled',
                    $invoice === null && $order['status'] === 'Active' => 'paid',
                    default => 'pending',
                };
                $warnings = [];
                if (array_sum(array_column($items, 'unit_amount')) !== self::minor($order['amount'])) {
                    $warnings[] = 'whmcs-importer::messages.warnings.order_total_differs';
                }
                if (isset($addons[$id])) {
                    $warnings[] = 'whmcs-importer::messages.warnings.addons_not_imported';
                }

                yield new SourceRecord('order', $id, $number, [
                    'number' => $number,
                    'customer' => $order['userid'],
                    'currency' => $this->clientCurrency((string) $order['userid']),
                    'status' => $status,
                    'created_at' => self::date($order['date']),
                    'items' => $items,
                ], $warnings);
            }
        }
    }

    /**
     * Invoices keep their number (the sequential number when WHMCS assigned one, else the id).
     * The invoice an order created belongs to that order; any other invoice (a renewal) gets an
     * order of its own. Totals are passed exactly as WHMCS stored them, and Core refuses an
     * invoice whose lines, tax and credit do not add up to that total.
     *
     * @return Generator<SourceRecord>
     */
    private function invoices(): Generator
    {
        $includesTax = strcasecmp($this->settings()['TaxType'] ?? 'Exclusive', 'Inclusive') === 0;
        $sql = 'SELECT id, userid, invoicenum, date, duedate, datepaid, subtotal, credit, tax, tax2, total, taxrate, taxrate2, status FROM tblinvoices';
        foreach ($this->batches($sql) as $invoices) {
            $ids = array_column($invoices, 'id');
            $this->loadClientCurrencies(array_column($invoices, 'userid'));
            $items = $this->grouped('invoiceid', $this->in('SELECT id, invoiceid, type, relid, description, amount FROM tblinvoiceitems WHERE invoiceid IN', $ids, 'ORDER BY id'));
            $transactions = $this->grouped('invoiceid', $this->in('SELECT id, invoiceid, gateway, date, amountin, amountout, transid, refundid FROM tblaccounts WHERE invoiceid IN', $ids, 'ORDER BY id'));
            $orderOf = [];
            $orders = $this->in('SELECT id, invoiceid FROM tblorders WHERE invoiceid IN', $ids, 'ORDER BY id');
            $withItems = $this->ordersWithItems(array_column($orders, 'id'));
            foreach ($orders as $order) {
                if (isset($withItems[(string) $order['id']])) {
                    $orderOf[(string) $order['invoiceid']] ??= (string) $order['id'];
                }
            }

            foreach ($invoices as $invoice) {
                $id = (string) $invoice['id'];
                $number = trim((string) $invoice['invoicenum']) !== '' ? trim((string) $invoice['invoicenum']) : $id;
                if ($invoice['status'] === 'Draft') {
                    yield new SourceRecord('invoice', $id, $number, [], skipReason: 'draft_invoice_skipped');

                    continue;
                }
                $warnings = [];
                $status = match ($invoice['status']) {
                    'Paid', 'Refunded' => 'paid',
                    'Cancelled' => 'void',
                    default => 'issued',
                };
                if ($invoice['status'] === 'Collections') {
                    $warnings[] = 'whmcs-importer::messages.warnings.collections';
                }

                $lines = array_map(static fn (array $item): array => [
                    'label' => trim((string) $item['description']) !== '' ? mb_substr(trim((string) $item['description']), 0, 255) : 'Item '.$item['id'],
                    'quantity' => 1,
                    'unit_amount' => self::minor($item['amount']),
                ], $items[$id] ?? []);
                $sum = array_sum(array_column($lines, 'unit_amount'));
                $tax = self::minor($invoice['tax']) + self::minor($invoice['tax2']);
                $credit = self::minor($invoice['credit']);
                $total = self::minor($invoice['total']);
                $rate = (int) round(((float) $invoice['taxrate'] + (float) $invoice['taxrate2']) * 100);
                if (self::minor($invoice['tax2']) > 0) {
                    $warnings[] = 'whmcs-importer::messages.warnings.second_tax_level';
                }

                [$payments, $unmatched] = $this->payments($transactions[$id] ?? []);
                if ($unmatched) {
                    $warnings[] = 'whmcs-importer::messages.warnings.refund_unmatched';
                }
                // Applied credit either lowered the total or paid part of it; which of the two the
                // stored amounts show decides how it is imported.
                $base = $includesTax ? $sum : $sum + $tax;
                $creditAmount = null;
                if ($credit > 0 && $base - $credit === $total) {
                    $creditAmount = $credit;
                } elseif ($credit > 0) {
                    $payments[] = [
                        'amount' => $credit,
                        'refunded_amount' => 0,
                        'status' => 'succeeded',
                        'reference' => null,
                        'gateway' => 'credit',
                        'paid_at' => self::date($invoice['datepaid']),
                    ];
                }

                $data = [
                    'number' => $number,
                    'customer' => $invoice['userid'],
                    'currency' => $this->clientCurrency((string) $invoice['userid']),
                    'status' => $status,
                    'issued_at' => self::date($invoice['date']),
                    'due_at' => self::date($invoice['duedate']),
                    'paid_at' => $status === 'paid' ? self::date($invoice['datepaid']) : null,
                    'items' => $lines,
                    'prices_include_tax' => $includesTax,
                    'tax_amount' => $tax,
                    'tax_rate_bps' => $tax > 0 ? $rate : 0,
                    'tax_rate_name' => $tax > 0 ? __('whmcs-importer::messages.tax') : null,
                    'credit_amount' => $creditAmount,
                    'expected_total' => $total,
                    'transactions' => $payments,
                ];
                if (isset($orderOf[$id])) {
                    $data['order'] = $orderOf[$id];
                } else {
                    $data['order_number'] = 'WH-INV-'.$number;
                }

                yield new SourceRecord('invoice', $id, $number, $data, $warnings);
            }
        }
    }

    /**
     * Account balances. WHMCS keeps the available balance on the client and its history in the
     * credit log; the balance is imported, a history that does not add up is reported.
     *
     * @return Generator<SourceRecord>
     */
    private function credits(): Generator
    {
        foreach ($this->batches('SELECT id, credit FROM tblclients WHERE credit > 0') as $clients) {
            $ids = array_column($clients, 'id');
            $this->loadClientCurrencies($ids);
            $ledger = [];
            foreach ($this->in('SELECT clientid, amount FROM tblcredit WHERE clientid IN', $ids) as $row) {
                $ledger[(string) $row['clientid']] = ($ledger[(string) $row['clientid']] ?? 0) + self::minor($row['amount']);
            }
            foreach ($clients as $client) {
                $id = (string) $client['id'];
                $amount = self::minor($client['credit']);
                $currency = $this->clientCurrency($id);
                yield new SourceRecord('credit_balance', $id, $client['credit'].' '.$currency, [
                    'customer' => $id,
                    'amount' => $amount,
                    'currency' => $currency,
                ], ($ledger[$id] ?? 0) !== $amount ? ['whmcs-importer::messages.warnings.credit_ledger_differs'] : []);
            }
        }
    }

    /**
     * A service on a recurring billing cycle is also a subscription: the period it is paid for
     * (up to the next due date) and its status.
     *
     * @return Generator<SourceRecord>
     */
    private function subscriptions(): Generator
    {
        $sql = 'SELECT id, userid, orderid, packageid, billingcycle, amount, regdate, nextduedate, domainstatus, termination_date, updated_at FROM tblhosting WHERE billingcycle IN ('.self::recurringCycleList().')';
        foreach ($this->batches($sql) as $services) {
            $this->loadClientCurrencies(array_column($services, 'userid'));
            $orders = $this->ordersWithItems(array_column($services, 'orderid'));
            foreach ($services as $service) {
                $id = (string) $service['id'];
                $cycle = self::cycleKey((string) $service['billingcycle']);
                [, $interval, $count] = self::CYCLES[$cycle];
                $status = match ($service['domainstatus']) {
                    'Active' => 'active',
                    'Suspended' => 'past_due',
                    'Pending' => 'pending',
                    'Terminated', 'Cancelled', 'Fraud', 'Completed' => 'cancelled',
                    default => 'pending',
                };
                $end = self::date($service['nextduedate']);
                $start = $end !== null ? self::subtract($end, $interval, $count) : null;
                $cancelledAt = $status === 'cancelled' ? (self::date($service['termination_date']) ?? self::date($service['updated_at'])) : null;

                yield new SourceRecord('subscription', $id, 'WH-SUB-'.$id, [
                    'number' => 'WH-SUB-'.$id,
                    'customer' => $service['userid'],
                    'product' => $this->serviceProductKey($service),
                    'order' => isset($orders[(string) $service['orderid']]) ? (string) $service['orderid'] : null,
                    'status' => $status,
                    'interval' => $interval,
                    'interval_count' => $count,
                    'price' => self::minor($service['amount']),
                    'currency' => $this->clientCurrency((string) $service['userid']),
                    'quantity' => 1,
                    'current_period_start' => $start,
                    'current_period_end' => $end,
                    'next_billing_at' => in_array($status, ['active', 'past_due'], true) ? $end : null,
                    'cancelled_at' => $cancelledAt,
                    'ended_at' => $status === 'cancelled' && $end !== null && strtotime($end) < time() ? $end : null,
                    'created_at' => self::date($service['regdate']),
                ]);
            }
        }
    }

    /**
     * Services keep the account name and server they had: the server modules WHMCS uses find an
     * account by its username (or domain), so that is the external reference. The import never
     * contacts the server.
     *
     * @return Generator<SourceRecord>
     */
    private function services(): Generator
    {
        $servers = $this->servers();
        $sql = 'SELECT id, userid, orderid, packageid, server, regdate, domain, billingcycle, nextduedate, domainstatus, username, dedicatedip, termination_date, updated_at FROM tblhosting';
        foreach ($this->batches($sql) as $services) {
            $ids = array_column($services, 'id');
            $configuration = $this->serviceConfiguration($ids);
            $orders = $this->ordersWithItems(array_column($services, 'orderid'));
            $addons = $this->addonsByService($ids);
            foreach ($services as $service) {
                $id = (string) $service['id'];
                $product = $this->catalog()['products'][(string) $service['packageid']] ?? null;
                $module = $product !== null && trim((string) $product['servertype']) !== '' ? trim((string) $product['servertype']) : null;
                $server = $servers[(string) $service['server']] ?? null;
                $status = match ($service['domainstatus']) {
                    'Active' => 'active',
                    'Suspended' => 'suspended',
                    'Terminated', 'Cancelled', 'Fraud', 'Completed' => 'terminated',
                    default => 'pending',
                };
                $account = trim((string) $service['username']);
                $domain = trim((string) $service['domain']);
                $warnings = $module !== null ? ['service_unmanaged'] : [];
                if (isset($addons[$id])) {
                    $warnings[] = 'whmcs-importer::messages.warnings.addons_not_imported';
                }

                yield new SourceRecord('service', $id, 'WH-SVC-'.$id, [
                    'number' => 'WH-SVC-'.$id,
                    'customer' => $service['userid'],
                    'status' => $status,
                    'product' => $this->serviceProductKey($service),
                    'order' => isset($orders[(string) $service['orderid']]) ? (string) $service['orderid'] : null,
                    'subscription' => self::isRecurring((string) $service['billingcycle']) ? $id : null,
                    'external_ref' => $module !== null ? ($account !== '' ? $account : ($domain !== '' ? $domain : null)) : null,
                    'meta' => array_filter([
                        'source' => 'whmcs',
                        'source_service_id' => $id,
                        'source_module' => $module,
                        'source_server_id' => (int) $service['server'] > 0 ? (string) $service['server'] : null,
                        'source_server_name' => $server['name'] ?? null,
                        'source_server_hostname' => $server['hostname'] ?? null,
                        'account' => $account,
                        'domain' => $domain,
                        'dedicated_ip' => $service['dedicatedip'],
                        'billing_cycle' => $service['billingcycle'],
                        'next_due_date' => self::date($service['nextduedate']),
                        'configuration' => $configuration[$id] ?? [],
                    ], static fn (mixed $value): bool => $value !== null && $value !== [] && $value !== ''),
                    'created_at' => self::date($service['regdate']),
                    'activated_at' => in_array($status, ['active', 'suspended'], true) ? self::date($service['regdate']) : null,
                    'terminated_at' => $status === 'terminated' ? (self::date($service['termination_date']) ?? self::date($service['updated_at'])) : null,
                ], $warnings);
            }
        }
    }

    /**
     * Domains keep their status, dates and the registrar WHMCS used (in the metadata). Agovena
     * links no registrar to them, so nothing renews or changes them by itself.
     *
     * @return Generator<SourceRecord>
     */
    private function domains(): Generator
    {
        $sql = 'SELECT id, userid, orderid, type, registrationdate, domain, firstpaymentamount, recurringamount, registrar, registrationperiod, expirydate, nextduedate, status, donotrenew FROM tbldomains';
        foreach ($this->batches($sql) as $domains) {
            $this->loadClientCurrencies(array_column($domains, 'userid'));
            $orders = $this->ordersWithItems(array_column($domains, 'orderid'));
            foreach ($domains as $domain) {
                $id = (string) $domain['id'];
                $status = match ($domain['status']) {
                    'Active' => 'active',
                    'Pending Transfer' => 'transfer_pending',
                    'Grace', 'Redemption', 'Expired' => 'expired',
                    'Cancelled', 'Fraud', 'Transferred Away' => 'cancelled',
                    default => 'pending',
                };
                $name = trim((string) $domain['domain']);
                if ($name !== '' && preg_match('/[^\x20-\x7e]/', $name) === 1 && function_exists('idn_to_ascii')) {
                    $name = (string) (idn_to_ascii($name, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $name);
                }

                yield new SourceRecord('domain', $id, $name !== '' ? $name : 'WH-DOM-'.$id, [
                    'number' => 'WH-DOM-'.$id,
                    'customer' => $domain['userid'],
                    'domain' => $name,
                    'status' => $status,
                    'order' => isset($orders[(string) $domain['orderid']]) ? (string) $domain['orderid'] : null,
                    'registered_at' => self::date($domain['registrationdate']),
                    'expires_at' => self::date($domain['expirydate']),
                    'auto_renew' => ! self::flag($domain['donotrenew']),
                    'meta' => array_filter([
                        'source' => 'whmcs',
                        'source_domain_id' => $id,
                        'source_status' => $domain['status'],
                        'source_registrar' => trim((string) $domain['registrar']),
                        'registration_type' => $domain['type'],
                        'registration_period' => (int) $domain['registrationperiod'] > 0 ? (int) $domain['registrationperiod'] : null,
                        'recurring_amount' => $domain['recurringamount'],
                        'currency' => $this->clientCurrency((string) $domain['userid']),
                        'next_due_date' => self::date($domain['nextduedate']),
                    ], static fn (mixed $value): bool => $value !== null && $value !== ''),
                ], ['domain_unmanaged']);
            }
        }
    }

    /** @return Generator<SourceRecord> */
    private function tickets(): Generator
    {
        $departments = [];
        if ($this->hasOptional('tblticketdepartments', ['id', 'name'])) {
            foreach ($this->db->select('SELECT id, name FROM tblticketdepartments') as $department) {
                $departments[(string) $department['id']] = (string) $department['name'];
            }
        }

        foreach ($this->batches('SELECT id, tid, did, userid, date, title, message, status, urgency, admin, attachment, service FROM tbltickets') as $tickets) {
            $replies = $this->grouped('tid', $this->in('SELECT id, tid, date, message, admin, attachment FROM tblticketreplies WHERE tid IN', array_column($tickets, 'id'), 'ORDER BY id'));
            foreach ($tickets as $ticket) {
                $id = (string) $ticket['id'];
                $number = 'WH-T-'.(trim((string) $ticket['tid']) !== '' ? trim((string) $ticket['tid']) : $id);
                $label = $number.' '.$ticket['title'];
                if ((int) $ticket['userid'] <= 0) {
                    yield new SourceRecord('ticket', $id, $label, [], skipReason: 'whmcs-importer::messages.warnings.ticket_without_client');

                    continue;
                }

                $messages = [[
                    'author' => trim((string) $ticket['admin']) !== '' ? 'staff' : 'customer',
                    'body' => (string) $ticket['message'],
                    'created_at' => self::date($ticket['date']),
                ]];
                $attachments = trim((string) $ticket['attachment']) !== '';
                foreach ($replies[$id] ?? [] as $reply) {
                    $messages[] = [
                        'author' => trim((string) $reply['admin']) !== '' ? 'staff' : 'customer',
                        'body' => (string) $reply['message'],
                        'created_at' => self::date($reply['date']),
                    ];
                    $attachments = $attachments || trim((string) $reply['attachment']) !== '';
                }
                // The related service or domain is stored as "S<id>" or "D<id>".
                $related = trim((string) $ticket['service']);

                yield new SourceRecord('ticket', $id, $label, [
                    'number' => $number,
                    'customer' => $ticket['userid'],
                    'subject' => (string) $ticket['title'],
                    'status' => match ($ticket['status']) {
                        'Answered' => 'answered',
                        'Closed' => 'closed',
                        'On Hold', 'In Progress' => 'pending',
                        default => 'open',
                    },
                    'priority' => match ($ticket['urgency']) {
                        'Low' => 'low',
                        'High' => 'high',
                        default => 'normal',
                    },
                    'department' => $departments[(string) $ticket['did']] ?? null,
                    'created_at' => self::date($ticket['date']),
                    'service' => preg_match('/\AS(\d+)\z/', $related, $match) === 1 ? $match[1] : null,
                    'domain' => preg_match('/\AD(\d+)\z/', $related, $match) === 1 ? $match[1] : null,
                    'messages' => $messages,
                ], $attachments ? ['attachments_not_imported'] : []);
            }
        }
    }

    /**
     * Payments of an invoice from its transactions: money in is a payment, money out with a
     * reference to a payment is a refund of that payment.
     *
     * @param  list<array<string, string|null>>  $rows
     * @return array{0: list<array<string, mixed>>, 1: bool} the payments, and whether a refund pointed elsewhere
     */
    private function payments(array $rows): array
    {
        $payments = [];
        foreach ($rows as $row) {
            if (self::minor($row['amountin']) > 0) {
                $payments[(string) $row['id']] = [
                    'amount' => self::minor($row['amountin']),
                    'refunded_amount' => 0,
                    'status' => 'succeeded',
                    'reference' => trim((string) $row['transid']) !== '' ? trim((string) $row['transid']) : null,
                    'gateway' => trim((string) $row['gateway']) !== '' ? trim((string) $row['gateway']) : 'whmcs',
                    'paid_at' => self::date($row['date']),
                ];
            }
        }
        $unmatched = false;
        foreach ($rows as $row) {
            $out = self::minor($row['amountout']);
            if ($out <= 0) {
                continue;
            }
            $original = (string) $row['refundid'];
            if (! isset($payments[$original])) {
                $unmatched = true;

                continue;
            }
            $payments[$original]['refunded_amount'] += $out;
        }

        return [array_values($payments), $unmatched];
    }

    /**
     * Rows of a table in batches by id, so a large source never sits in memory at once.
     *
     * @return Generator<list<array<string, string|null>>>
     */
    private function batches(string $select): Generator
    {
        $last = 0;
        $where = str_contains($select, ' WHERE ') ? ' AND ' : ' WHERE ';
        while (true) {
            $rows = $this->db->select($select.$where.'id > ? ORDER BY id LIMIT '.self::BATCH, [$last]);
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
        $ids = array_values(array_unique(array_filter($ids, static fn (?string $id): bool => $id !== null && (int) $id > 0)));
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
     * Orders that have a service or domain, and so are imported.
     *
     * @param  list<string|null>  $orderIds
     * @return array<string, true>
     */
    private function ordersWithItems(array $orderIds): array
    {
        $found = [];
        $existing = array_column($this->in('SELECT id FROM tblorders WHERE id IN', $orderIds), 'id');
        foreach (['tblhosting', 'tbldomains'] as $table) {
            foreach ($this->in('SELECT DISTINCT orderid FROM '.$table.' WHERE orderid IN', $existing) as $row) {
                $found[(string) $row['orderid']] = true;
            }
        }

        return $found;
    }

    /**
     * @param  list<string|null>  $orderIds
     * @return array<string, true>
     */
    private function addonsByOrder(array $orderIds): array
    {
        if (! $this->hasOptional('tblhostingaddons', ['orderid', 'hostingid'])) {
            return [];
        }
        $found = [];
        foreach ($this->in('SELECT DISTINCT orderid FROM tblhostingaddons WHERE orderid IN', $orderIds) as $row) {
            $found[(string) $row['orderid']] = true;
        }

        return $found;
    }

    /**
     * @param  list<string|null>  $serviceIds
     * @return array<string, true>
     */
    private function addonsByService(array $serviceIds): array
    {
        if (! $this->hasOptional('tblhostingaddons', ['orderid', 'hostingid'])) {
            return [];
        }
        $found = [];
        foreach ($this->in('SELECT DISTINCT hostingid FROM tblhostingaddons WHERE hostingid IN', $serviceIds) as $row) {
            $found[(string) $row['hostingid']] = true;
        }

        return $found;
    }

    /**
     * Server names and hostnames by id. Only these columns: the server table also holds the
     * credentials WHMCS uses for the server, which the importer never reads.
     *
     * @return array<string, array{name: string, hostname: string}>
     */
    private function servers(): array
    {
        if (! $this->hasOptional('tblservers', ['id', 'name', 'hostname'])) {
            return [];
        }
        $servers = [];
        foreach ($this->db->select('SELECT id, name, hostname FROM tblservers') as $server) {
            $servers[(string) $server['id']] = ['name' => (string) $server['name'], 'hostname' => (string) $server['hostname']];
        }

        return $servers;
    }

    /**
     * The chosen configurable options of services, as label and value.
     *
     * @param  list<string|null>  $serviceIds
     * @return array<string, list<array{label: string, value: string}>>
     */
    private function serviceConfiguration(array $serviceIds): array
    {
        $config = $this->configOptions();
        $subs = [];
        foreach ($config['subs'] as $rows) {
            foreach ($rows as $sub) {
                $subs[(string) $sub['id']] = $sub;
            }
        }
        $configuration = [];
        foreach ($this->in('SELECT relid, configid, optionid, qty FROM tblhostingconfigoptions WHERE relid IN', $serviceIds, 'ORDER BY id') as $row) {
            $option = $config['options'][(string) $row['configid']] ?? null;
            if ($option === null) {
                continue;
            }
            $type = (int) $option['optiontype'];
            $sub = $subs[(string) $row['optionid']] ?? null;
            $value = match ($type) {
                3 => (int) $row['qty'] > 0 ? 'Yes' : 'No',
                4 => (string) (int) $row['qty'],
                default => $sub !== null ? self::displayName((string) $sub['optionname']) : (string) $row['optionid'],
            };
            $configuration[(string) $row['relid']][] = ['label' => self::displayName((string) $option['optionname']), 'value' => $value];
        }

        return $configuration;
    }

    /**
     * Products with each cycle they get a record for, the record count of the product and a
     * skip reason for a product without any price.
     *
     * @return list<array{0: array<string, string|null>, 1: string, 2: int, 3: string|null}>
     */
    private function productRows(): array
    {
        if ($this->productRows !== null) {
            return $this->productRows;
        }
        $catalog = $this->catalog();
        $currency = $this->currencies()['default'];
        $rows = [];
        foreach ($catalog['products'] as $id => $product) {
            $prices = $catalog['prices'][$id][$currency] ?? null;
            $cycles = match ($product['paytype']) {
                'free' => ['free'],
                'onetime' => ['onetime'],
                default => array_values(array_filter(array_keys(self::CYCLES), fn (string $cycle): bool => $this->cyclePrice($prices, $cycle) !== null)),
            };
            foreach (array_keys($catalog['used'][$id] ?? []) as $used) {
                if (! in_array($used, $cycles, true)) {
                    $cycles[] = $used;
                }
            }
            if ($cycles === []) {
                $rows[] = [$product, '', 0, 'whmcs-importer::messages.warnings.product_without_price'];

                continue;
            }
            foreach ($cycles as $cycle) {
                $rows[] = [$product, $cycle, count($cycles), null];
                $this->productKeys[self::productKey((string) $id, $cycle)] = true;
            }
        }

        return $this->productRows = $rows;
    }

    /**
     * @return array{products: array<string, array<string, string|null>>, prices: array<string, array<string, array<string, string|null>>>, used: array<string, array<string, true>>}
     */
    private function catalog(): array
    {
        if ($this->catalog !== null) {
            return $this->catalog;
        }

        $products = [];
        foreach ($this->db->select('SELECT id, gid, name, description, paytype, servertype FROM tblproducts ORDER BY id') as $product) {
            $products[(string) $product['id']] = $product;
        }
        $prices = [];
        $codes = $this->currencies()['byId'];
        foreach ($this->db->select("SELECT relid, currency, msetupfee, qsetupfee, ssetupfee, asetupfee, bsetupfee, tsetupfee, monthly, quarterly, semiannually, annually, biennially, triennially FROM tblpricing WHERE type = 'product'") as $price) {
            if (isset($codes[(string) $price['currency']])) {
                $prices[(string) $price['relid']][$codes[(string) $price['currency']]] = $price;
            }
        }
        $used = [];
        foreach ($this->db->select('SELECT DISTINCT packageid, billingcycle FROM tblhosting') as $row) {
            $used[(string) $row['packageid']][self::cycleKey((string) $row['billingcycle'])] = true;
        }

        return $this->catalog = ['products' => $products, 'prices' => $prices, 'used' => $used];
    }

    /**
     * @return array{options: array<string, array<string, string|null>>, subs: array<string, list<array<string, string|null>>>, byProduct: array<string, list<string>>, prices: array<string, array<string, array<string, string|null>>>}
     */
    private function configOptions(): array
    {
        if ($this->configOptions !== null) {
            return $this->configOptions;
        }

        $options = [];
        $byGroup = [];
        foreach ($this->db->select('SELECT id, gid, optionname, optiontype, hidden FROM tblproductconfigoptions ORDER BY id') as $option) {
            $options[(string) $option['id']] = $option;
            $byGroup[(string) $option['gid']][] = (string) $option['id'];
        }
        $subs = $this->grouped('configid', $this->db->select('SELECT id, configid, optionname, sortorder, hidden FROM tblproductconfigoptionssub ORDER BY sortorder, id'));
        $byProduct = [];
        foreach ($this->db->select('SELECT gid, pid FROM tblproductconfiglinks ORDER BY gid') as $link) {
            foreach ($byGroup[(string) $link['gid']] ?? [] as $optionId) {
                $byProduct[(string) $link['pid']][] = $optionId;
            }
        }
        $prices = [];
        $codes = $this->currencies()['byId'];
        foreach ($this->db->select("SELECT relid, currency, monthly, quarterly, semiannually, annually, biennially, triennially FROM tblpricing WHERE type = 'configoptions'") as $price) {
            if (isset($codes[(string) $price['currency']])) {
                $prices[(string) $price['relid']][$codes[(string) $price['currency']]] = $price;
            }
        }

        return $this->configOptions = ['options' => $options, 'subs' => $subs, 'byProduct' => $byProduct, 'prices' => $prices];
    }

    /**
     * Configurable options of a product, priced for one billing cycle in the default currency.
     * $unpriced tells whether a quantity option has a unit price this store cannot represent.
     *
     * @return list<array<string, mixed>>
     */
    private function productOptions(string $productId, string $cycle, string $currency, bool &$unpriced): array
    {
        $config = $this->configOptions();
        $column = isset(self::CYCLES[$cycle]) ? $cycle : 'monthly';
        $options = [];
        foreach (array_unique($config['byProduct'][$productId] ?? []) as $optionId) {
            $option = $config['options'][$optionId] ?? null;
            $type = self::OPTION_TYPES[(int) ($option['optiontype'] ?? 0)] ?? null;
            if ($option === null || $type === null || self::flag($option['hidden'])) {
                continue;
            }
            $subs = array_values(array_filter($config['subs'][$optionId] ?? [], static fn (array $sub): bool => ! self::flag($sub['hidden'])));
            $price = fn (array $sub): int => $cycle === 'free'
                ? 0
                : max(0, self::minor($config['prices'][(string) $sub['id']][$currency][$column] ?? null));
            $entry = [
                'key' => self::internalName((string) $option['optionname']),
                'label' => self::displayName((string) $option['optionname']),
                'type' => $type,
                'required' => in_array($type, ['select', 'radio'], true),
            ];
            if ($type === 'number') {
                foreach ($subs as $sub) {
                    if ($price($sub) > 0) {
                        $unpriced = true;
                    }
                }
            } elseif ($type === 'checkbox') {
                if ($subs === []) {
                    continue;
                }
                $entry['choices'] = [['value' => '1', 'label' => self::displayName((string) $subs[0]['optionname']), 'price' => $price($subs[0])]];
            } else {
                if ($subs === []) {
                    continue;
                }
                $entry['choices'] = array_map(static fn (array $sub): array => [
                    'value' => self::internalName((string) $sub['optionname']),
                    'label' => self::displayName((string) $sub['optionname']),
                    'price' => $price($sub),
                ], $subs);
            }
            $options[] = $entry;
        }

        return $options;
    }

    /** @param  array<string, string|null>|null  $row */
    private function cyclePrice(?array $row, string $cycle): ?int
    {
        if ($cycle === 'free') {
            return 0;
        }
        if ($row === null) {
            return null;
        }
        // A one-time price is stored in the monthly column; -1 marks a cycle that is not offered.
        $value = $row[$cycle === 'onetime' ? 'monthly' : $cycle] ?? null;
        if ($value === null || ! is_numeric($value) || (float) $value < 0) {
            return null;
        }

        return self::minor($value);
    }

    /** @param  array<string, string|null>  $service */
    private function serviceProductKey(array $service): ?string
    {
        $this->productRows();
        $key = self::productKey((string) $service['packageid'], self::cycleKey((string) $service['billingcycle']));

        return isset($this->productKeys[$key]) ? $key : null;
    }

    /**
     * Whether an optional table exists with the columns the importer reads from it.
     *
     * @param  list<string>  $columns
     */
    private function hasOptional(string $table, array $columns): bool
    {
        return $this->optionalTables[$table] ??= $this->db->hasTable($table) && array_diff($columns, $this->db->columns($table)) === [];
    }

    /** @return array<string, string> */
    private function settings(): array
    {
        if ($this->settings !== null) {
            return $this->settings;
        }
        $settings = [];
        foreach ($this->db->select("SELECT setting, value FROM tblconfiguration WHERE setting IN ('TaxType', 'Version')") as $row) {
            $settings[(string) $row['setting']] = (string) $row['value'];
        }

        return $this->settings = $settings;
    }

    /** @return array{byId: array<string, string>, default: string} */
    private function currencies(): array
    {
        if ($this->currencies !== null) {
            return $this->currencies;
        }
        $byId = [];
        $default = null;
        foreach ($this->db->select('SELECT id, code, `default` FROM tblcurrencies ORDER BY id') as $currency) {
            $code = strtoupper(trim((string) $currency['code']));
            if (preg_match('/\A[A-Z]{3}\z/', $code) !== 1) {
                continue;
            }
            $byId[(string) $currency['id']] = $code;
            if (self::flag($currency['default'])) {
                $default ??= $code;
            }
        }

        return $this->currencies = ['byId' => $byId, 'default' => $default ?? (reset($byId) ?: 'USD')];
    }

    /** @param  list<string|null>  $clientIds */
    private function loadClientCurrencies(array $clientIds): void
    {
        $missing = array_values(array_filter($clientIds, fn (?string $id): bool => $id !== null && ! isset($this->clientCurrency[$id])));
        if ($missing === []) {
            return;
        }
        if (count($this->clientCurrency) > 5000) {
            $this->clientCurrency = [];
        }
        $codes = $this->currencies();
        foreach ($this->in('SELECT id, currency FROM tblclients WHERE id IN', $missing) as $client) {
            $this->clientCurrency[(string) $client['id']] = $codes['byId'][(string) $client['currency']] ?? $codes['default'];
        }
    }

    /** A client's currency; a client WHMCS stores without one pays in the default currency. */
    private function clientCurrency(string $clientId): string
    {
        if (! isset($this->clientCurrency[$clientId])) {
            $this->loadClientCurrencies([$clientId]);
        }

        return $this->clientCurrency[$clientId] ?? $this->currencies()['default'];
    }

    private function countRows(string $sql): int
    {
        return (int) ($this->db->value($sql) ?? 0);
    }

    private static function recurringCycleList(): string
    {
        return implode(', ', array_map(static fn (array $cycle): string => "'".$cycle[0]."'", self::CYCLES));
    }

    private static function isRecurring(string $billingCycle): bool
    {
        return isset(self::CYCLES[self::cycleKey($billingCycle)]);
    }

    /** "Semi-Annually" is "semiannually", "One Time" is "onetime", "Free Account" is "free". */
    private static function cycleKey(string $billingCycle): string
    {
        foreach (self::CYCLES as $key => [$name]) {
            if (strcasecmp($name, trim($billingCycle)) === 0) {
                return $key;
            }
        }

        return stripos($billingCycle, 'free') !== false ? 'free' : 'onetime';
    }

    private static function productKey(string $productId, string $cycle): string
    {
        return $productId.'-'.$cycle;
    }

    /**
     * The order number the customer saw, recognisable as imported: "WH-" and the WHMCS order number.
     *
     * @param  array<string, string|null>  $order
     */
    private static function orderNumber(array $order): string
    {
        $number = trim((string) $order['ordernum']);

        return 'WH-'.(preg_match('/\A[A-Za-z0-9-]{1,40}\z/', $number) === 1 ? $number : (string) $order['id']);
    }

    /**
     * @param  array<string, string|null>  $client
     * @return array<string, string>
     */
    private static function address(array $client): array
    {
        return array_filter([
            'company' => self::text($client['companyname'] ?? null),
            'line1' => self::text($client['address1'] ?? null),
            'line2' => self::text($client['address2'] ?? null),
            'city' => self::text($client['city'] ?? null),
            'region' => self::text($client['state'] ?? null),
            'postal_code' => self::text($client['postcode'] ?? null),
            'country' => self::text($client['country'] ?? null),
            'phone' => self::text($client['phonenumber'] ?? null),
        ], static fn (?string $value): bool => $value !== null);
    }

    private static function text(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    /** Option names may be stored as "internal|Shown name". */
    private static function displayName(string $name): string
    {
        $parts = explode('|', $name, 2);

        return trim($parts[1] ?? $parts[0]) !== '' ? trim($parts[1] ?? $parts[0]) : trim($parts[0]);
    }

    private static function internalName(string $name): string
    {
        return trim(explode('|', $name, 2)[0]);
    }

    private static function flag(?string $value): bool
    {
        return in_array(strtolower(trim((string) $value)), ['1', 'on', 'yes', 'true'], true);
    }

    /** A date or date and time, or null for empty and zero dates ("0000-00-00"). */
    private static function date(?string $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '' || str_starts_with($value, '0000-00-00') || strtotime($value) === false) {
            return null;
        }

        return $value;
    }

    private static function subtract(string $end, string $unit, int $count): ?string
    {
        $time = strtotime($end.' -'.$count.' '.$unit);

        return $time === false ? null : date('Y-m-d H:i:s', $time);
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
