<?php

declare(strict_types=1);

namespace Agovena\Extensions\WhmcsImporter;

use App\Agovena\Imports\Contracts\ImportSource;
use App\Agovena\Imports\Contracts\ImportSourceReader;
use App\Agovena\Imports\Sources\ImportConnectionCheck;
use App\Agovena\Imports\Sources\ImportConnectionField;
use Closure;
use RuntimeException;
use Throwable;

/**
 * WHMCS as an import source, read through a read-only database connection.
 *
 * WHMCS is closed source: the importer only knows the tables and columns WHMCS documents
 * publicly (its API reference and class reference, WHMCS 8.0 to 9.0). It has not been run
 * against a real WHMCS installation yet, which the connection test says every time.
 *
 * The WHMCS API was considered and not chosen as the route: it has no password hashes, no
 * configurable option definitions per product and no read-only API role by default, and some
 * of its answers contain decrypted service passwords the importer must never hold.
 */
final class WhmcsSource implements ImportSource
{
    /** WHMCS versions whose documented schema this importer follows. */
    public const SUPPORTED_FROM = '8.0';

    public const SUPPORTED_UP_TO = '9.0';

    /** Tables and columns the importer always reads; a source without them is not supported. */
    public const REQUIRED = [
        'tblconfiguration' => ['setting', 'value'],
        'tblcurrencies' => ['id', 'code', 'default'],
        'tblclients' => ['id', 'firstname', 'lastname', 'companyname', 'email', 'address1', 'address2', 'city', 'state', 'postcode', 'country', 'phonenumber', 'currency', 'credit', 'status', 'datecreated'],
        'tblusers' => ['id', 'email', 'password', 'email_verified_at'],
        'tblusers_clients' => ['auth_user_id', 'client_id', 'owner'],
        'tblcontacts' => ['id', 'userid', 'firstname', 'lastname', 'companyname', 'address1', 'address2', 'city', 'state', 'postcode', 'country', 'phonenumber'],
        'tblproductgroups' => ['id', 'name'],
        'tblproducts' => ['id', 'gid', 'name', 'description', 'paytype', 'servertype'],
        'tblpricing' => ['type', 'currency', 'relid', 'msetupfee', 'qsetupfee', 'ssetupfee', 'asetupfee', 'bsetupfee', 'tsetupfee', 'monthly', 'quarterly', 'semiannually', 'annually', 'biennially', 'triennially'],
        'tblproductconfiglinks' => ['gid', 'pid'],
        'tblproductconfigoptions' => ['id', 'gid', 'optionname', 'optiontype', 'hidden'],
        'tblproductconfigoptionssub' => ['id', 'configid', 'optionname', 'sortorder', 'hidden'],
        'tblhostingconfigoptions' => ['relid', 'configid', 'optionid', 'qty'],
        'tblorders' => ['id', 'ordernum', 'userid', 'date', 'amount', 'invoiceid', 'status'],
        'tblhosting' => ['id', 'userid', 'orderid', 'packageid', 'server', 'regdate', 'domain', 'firstpaymentamount', 'amount', 'billingcycle', 'nextduedate', 'domainstatus', 'username', 'dedicatedip', 'termination_date', 'updated_at'],
        'tbldomains' => ['id', 'userid', 'orderid', 'type', 'registrationdate', 'domain', 'firstpaymentamount', 'recurringamount', 'registrar', 'registrationperiod', 'expirydate', 'nextduedate', 'status', 'donotrenew'],
        'tblinvoices' => ['id', 'userid', 'invoicenum', 'date', 'duedate', 'datepaid', 'subtotal', 'credit', 'tax', 'tax2', 'total', 'taxrate', 'taxrate2', 'status'],
        'tblinvoiceitems' => ['id', 'invoiceid', 'type', 'relid', 'description', 'amount'],
        'tblaccounts' => ['id', 'invoiceid', 'gateway', 'date', 'amountin', 'amountout', 'transid', 'refundid'],
        'tblcredit' => ['clientid', 'amount'],
        'tblpromotions' => ['id', 'code', 'type', 'recurring', 'value', 'cycles', 'appliesto', 'requires', 'requiresexisting', 'startdate', 'expirationdate', 'maxuses', 'newsignups', 'existingclient', 'onceperclient'],
        'tbltickets' => ['id', 'tid', 'did', 'userid', 'date', 'title', 'message', 'status', 'urgency', 'admin', 'attachment', 'service'],
        'tblticketreplies' => ['id', 'tid', 'date', 'message', 'admin', 'attachment'],
    ];

    /** @param  (Closure(array<string, string>): WhmcsDatabase)|null  $connector */
    public function __construct(private readonly ?Closure $connector = null) {}

    public function id(): string
    {
        return 'whmcs';
    }

    public function label(): string
    {
        return __('whmcs-importer::messages.label');
    }

    public function description(): string
    {
        return __('whmcs-importer::messages.description');
    }

    public function connectionFields(): array
    {
        return [
            new ImportConnectionField('host', 'whmcs-importer::messages.fields.host', help: 'whmcs-importer::messages.fields.host_help'),
            new ImportConnectionField('port', 'whmcs-importer::messages.fields.port', type: 'number', default: '3306', maxLength: 5),
            new ImportConnectionField('database', 'whmcs-importer::messages.fields.database', maxLength: 64),
            new ImportConnectionField('username', 'whmcs-importer::messages.fields.username', help: 'whmcs-importer::messages.fields.username_help', maxLength: 80),
            new ImportConnectionField('password', 'whmcs-importer::messages.fields.password', type: 'password', required: false, maxLength: 255),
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
                return ImportConnectionCheck::failed(__('whmcs-importer::messages.check.not_whmcs', ['tables' => implode(', ', array_slice($missing, 0, 5))]));
            }
            $version = self::version($db);
            if ($version !== null && version_compare(self::majorMinor($version), self::SUPPORTED_FROM, '<')) {
                return ImportConnectionCheck::failed(__('whmcs-importer::messages.check.too_old', ['version' => $version]));
            }

            $warnings = [__('whmcs-importer::messages.check.untested')];
            $privileges = $db->writePrivileges();
            if ($privileges !== []) {
                $warnings[] = __('whmcs-importer::messages.check.write_privileges', ['privileges' => implode(', ', $privileges)]);
            }
            if ($version !== null && version_compare(self::majorMinor($version), self::SUPPORTED_UP_TO, '>')) {
                $warnings[] = __('whmcs-importer::messages.check.newer', ['version' => $version]);
            }

            $reader = new WhmcsReader($db);
            $counts = [];
            foreach ($reader->entities() as $entity) {
                $counts[$entity] = $reader->count($entity);
            }

            return new ImportConnectionCheck(
                true,
                __('whmcs-importer::messages.check.ok'),
                $version !== null ? (string) __('whmcs-importer::messages.check.version', ['version' => $version]) : null,
                $counts,
                $warnings,
            );
        } catch (Throwable) {
            return ImportConnectionCheck::failed(__('whmcs-importer::messages.errors.query'));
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

            throw new RuntimeException(__('whmcs-importer::messages.check.not_whmcs', ['tables' => implode(', ', array_slice($missing, 0, 5))]));
        }

        return new WhmcsReader($db);
    }

    public function limitations(): array
    {
        return array_values((array) __('whmcs-importer::messages.limitations'));
    }

    /** The version WHMCS stores in its configuration ("8.13.1-release.1" becomes "8.13.1"). */
    public static function version(WhmcsDatabase $db): ?string
    {
        $value = $db->value("SELECT value FROM tblconfiguration WHERE setting = 'Version'");
        if ($value === null || preg_match('/\A(\d+\.\d+(?:\.\d+)?)/', trim($value), $match) !== 1) {
            return null;
        }

        return $match[1];
    }

    private static function majorMinor(string $version): string
    {
        return implode('.', array_slice(explode('.', $version), 0, 2));
    }

    /** @param  array<string, string>  $connection */
    private function database(#[\SensitiveParameter] array $connection): WhmcsDatabase
    {
        return $this->connector !== null ? ($this->connector)($connection) : WhmcsDatabase::connect($connection);
    }

    /** @return list<string> missing tables, or table.column for missing columns */
    private function missingSchema(WhmcsDatabase $db): array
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
