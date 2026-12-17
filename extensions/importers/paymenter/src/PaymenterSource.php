<?php

declare(strict_types=1);

namespace Agovena\Extensions\PaymenterImporter;

use App\Agovena\Imports\Contracts\ImportSource;
use App\Agovena\Imports\Contracts\ImportSourceReader;
use App\Agovena\Imports\Sources\ImportConnectionCheck;
use App\Agovena\Imports\Sources\ImportConnectionField;
use Closure;
use RuntimeException;
use Throwable;

/**
 * Paymenter as an import source, read through a read-only database connection. The API of the
 * source was considered and not chosen: it has no password hashes, coupons, transactions or
 * configurable options, and an admin API key can write.
 */
final class PaymenterSource implements ImportSource
{
    /** The release whose schema this importer was built and tested against. */
    public const TESTED_VERSION = '1.6.1';

    /** The newest schema migration of the tested release. */
    public const TESTED_MIGRATION = '2026_10_08_000000_create_passkeys_table';

    /** Tables and columns the importer reads; a source without them is not supported. */
    public const REQUIRED = [
        'users' => ['id', 'first_name', 'last_name', 'email', 'role_id', 'email_verified_at', 'password', 'created_at'],
        'properties' => ['model_id', 'model_type', 'key', 'value'],
        'categories' => ['id', 'name', 'description', 'parent_id'],
        'products' => ['id', 'category_id', 'name', 'description', 'server_id'],
        'plans' => ['id', 'name', 'priceable_type', 'priceable_id', 'type', 'billing_period', 'billing_unit', 'sort'],
        'prices' => ['plan_id', 'price', 'setup_fee', 'currency_code'],
        'config_options' => ['id', 'name', 'env_variable', 'type', 'parent_id', 'hidden', 'sort'],
        'config_option_products' => ['config_option_id', 'product_id'],
        'orders' => ['id', 'user_id', 'currency_code', 'created_at'],
        'services' => ['id', 'status', 'order_id', 'product_id', 'user_id', 'currency_code', 'quantity', 'price', 'plan_id', 'expires_at', 'label'],
        'service_configs' => ['configurable_type', 'configurable_id', 'config_option_id', 'config_value_id'],
        'service_cancellations' => ['service_id', 'created_at'],
        'invoices' => ['id', 'number', 'status', 'due_at', 'currency_code', 'user_id', 'created_at'],
        'invoice_items' => ['invoice_id', 'price', 'quantity', 'description', 'reference_type', 'reference_id'],
        'invoice_transactions' => ['invoice_id', 'gateway_id', 'amount', 'refunded_amount', 'transaction_id', 'status', 'is_credit_transaction'],
        'invoice_snapshots' => ['invoice_id', 'name', 'properties', 'tax_name', 'tax_rate'],
        'adjustment_notes' => ['invoice_id'],
        'credits' => ['id', 'user_id', 'currency_code', 'amount'],
        'coupons' => ['id', 'type', 'applies_to', 'recurring', 'code', 'value', 'max_uses', 'max_uses_per_user', 'starts_at', 'expires_at'],
        'coupon_products' => ['coupon_id'],
        'tickets' => ['id', 'subject', 'status', 'priority', 'department', 'user_id', 'service_id', 'created_at'],
        'ticket_messages' => ['ticket_id', 'user_id', 'message', 'created_at'],
        'extensions' => ['id', 'name', 'extension', 'type'],
        'settings' => ['key', 'value', 'settingable_type'],
        'currencies' => ['code'],
    ];

    /** @param  (Closure(array<string, string>): PaymenterDatabase)|null  $connector */
    public function __construct(private readonly ?Closure $connector = null) {}

    public function id(): string
    {
        return 'paymenter';
    }

    public function label(): string
    {
        return __('paymenter-importer::messages.label');
    }

    public function description(): string
    {
        return __('paymenter-importer::messages.description');
    }

    public function connectionFields(): array
    {
        return [
            new ImportConnectionField('host', 'paymenter-importer::messages.fields.host', help: 'paymenter-importer::messages.fields.host_help'),
            new ImportConnectionField('port', 'paymenter-importer::messages.fields.port', type: 'number', default: '3306', maxLength: 5),
            new ImportConnectionField('database', 'paymenter-importer::messages.fields.database', maxLength: 64),
            new ImportConnectionField('username', 'paymenter-importer::messages.fields.username', help: 'paymenter-importer::messages.fields.username_help', maxLength: 80),
            new ImportConnectionField('password', 'paymenter-importer::messages.fields.password', type: 'password', required: false, maxLength: 255),
        ];
    }

    public function testConnection(#[\SensitiveParameter] array $connection): ImportConnectionCheck
    {
        try {
            $db = $this->database($connection);
        } catch (RuntimeException $exception) {
            return ImportConnectionCheck::failed($exception->getMessage());
        }

        try {
            $missing = $this->missingSchema($db);
            if ($missing !== []) {
                return ImportConnectionCheck::failed(__('paymenter-importer::messages.check.not_paymenter', ['tables' => implode(', ', array_slice($missing, 0, 5))]));
            }

            $warnings = [];
            $privileges = $db->writePrivileges();
            if ($privileges !== []) {
                $warnings[] = __('paymenter-importer::messages.check.write_privileges', ['privileges' => implode(', ', $privileges)]);
            }
            $migration = $db->value('SELECT migration FROM migrations ORDER BY migration DESC LIMIT 1');
            if ($migration !== null && strcmp($migration, self::TESTED_MIGRATION) > 0) {
                $warnings[] = __('paymenter-importer::messages.check.newer', ['version' => self::TESTED_VERSION]);
            }

            $reader = new PaymenterReader($db);
            $counts = [];
            foreach ($reader->entities() as $entity) {
                $counts[$entity] = $reader->count($entity);
            }

            return new ImportConnectionCheck(
                true,
                __('paymenter-importer::messages.check.ok'),
                $migration !== null ? __('paymenter-importer::messages.check.schema', ['date' => str_replace('_', '-', substr($migration, 0, 10))]) : null,
                $counts,
                $warnings,
            );
        } catch (Throwable) {
            return ImportConnectionCheck::failed(__('paymenter-importer::messages.errors.query'));
        } finally {
            $db->close();
        }
    }

    public function open(#[\SensitiveParameter] array $connection): ImportSourceReader
    {
        $db = $this->database($connection);
        $missing = $this->missingSchema($db);
        if ($missing !== []) {
            $db->close();

            throw new RuntimeException(__('paymenter-importer::messages.check.not_paymenter', ['tables' => implode(', ', array_slice($missing, 0, 5))]));
        }

        return new PaymenterReader($db);
    }

    public function limitations(): array
    {
        return array_values((array) __('paymenter-importer::messages.limitations'));
    }

    /** @param  array<string, string>  $connection */
    private function database(#[\SensitiveParameter] array $connection): PaymenterDatabase
    {
        return $this->connector !== null ? ($this->connector)($connection) : PaymenterDatabase::connect($connection);
    }

    /** @return list<string> missing tables, or table.column for missing columns */
    private function missingSchema(PaymenterDatabase $db): array
    {
        $missing = [];
        foreach (self::REQUIRED as $table => $columns) {
            if (! $db->hasTable($table)) {
                $missing[] = $table;

                continue;
            }
            foreach (array_diff($columns, $db->columns($table)) as $column) {
                $missing[] = $table.'.'.$column;
            }
        }

        return $missing;
    }
}
