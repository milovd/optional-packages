<?php

return [
    'label' => 'WHMCS',
    'description' => 'Clients, products, orders, invoices with payments, balances, services, domains, tickets and promotions from a WHMCS database, read-only. Not yet tested against a real WHMCS installation: check the dry-run carefully.',

    'fields' => [
        'host' => 'Database host',
        'host_help' => 'The MySQL or MariaDB server of your WHMCS installation. Use 127.0.0.1 with an SSH tunnel when the database is not reachable from this server.',
        'port' => 'Port',
        'database' => 'Database name',
        'username' => 'Database user',
        'username_help' => 'Create a user that may only read (GRANT SELECT). The importer never writes, and warns when the user can.',
        'password' => 'Database password',
    ],

    'check' => [
        'ok' => 'Connected read-only to a WHMCS database.',
        'version' => 'WHMCS :version',
        'not_whmcs' => 'This database does not look like a supported WHMCS database (8.0 or later). Missing: :tables.',
        'too_old' => 'This is WHMCS :version. The importer needs WHMCS 8.0 or later.',
        'write_privileges' => 'This database user may also change data (:privileges). The importer only reads, but a user with only SELECT is safer.',
        'newer' => 'This WHMCS (:version) is newer than the versions the importer was built for (8.0 to 9.0). Check the dry-run carefully.',
        'untested' => 'This importer was built from WHMCS\'s published database and API documentation and tested on sample data, not on a real WHMCS installation yet. Check the dry-run and the report before you import, and keep WHMCS running until you have checked the result.',
    ],

    'errors' => [
        'connect' => 'Could not connect to the database. Check the host, port, database name, user and password, and that this server may reach the database.',
        'details' => 'Fill in a valid host, port and database name.',
        'driver' => 'This server cannot connect to MySQL or MariaDB: the PHP extension pdo_mysql is missing.',
        'read_only' => 'The database did not accept a read-only session, so nothing was read.',
        'query' => 'Reading from the WHMCS database failed. The database may have changed or the user may not read every table.',
        'closed' => 'The connection to the WHMCS database is already closed.',
    ],

    'warnings' => [
        'product_without_price' => 'The product has no enabled price in the store\'s default WHMCS currency and was not imported.',
        'cycle_not_offered' => 'Services use a billing cycle the product no longer offers; that cycle was imported as a product with price 0. Set a price before you sell it.',
        'option_quantity_price' => 'A quantity option is priced per unit at the source; in this store it was imported without a price.',
        'owner_email_differs' => 'The login of this account has another e-mail address than the account, so its password was not taken over.',
        'additional_users' => 'More users could sign in to this account at the source; only the account itself is imported.',
        'closed_account' => 'The account is closed at the source; it is imported as a customer without its password.',
        'coupon_type' => 'The promotion is a price override or free setup, which this store does not have; it was not imported.',
        'coupon_fraction' => 'The promotion is a percentage with decimals, which this store does not support; it was not imported.',
        'order_without_items' => 'The order has no services or domains at the source and was not imported.',
        'order_total_differs' => 'The order total at the source differs from the sum of its items (for example through a promotion or a product addon); the order shows the items.',
        'addons_not_imported' => 'Product addons are not imported; they are listed in the report only.',
        'collections' => 'The invoice is in collections at the source; it was imported as open.',
        'second_tax_level' => 'The invoice has two tax levels; the tax amount is exact, the rate shown is the sum of both rates.',
        'credit_ledger_differs' => 'The balance differs from the sum of the credit history at the source; the balance WHMCS shows was imported.',
        'refund_unmatched' => 'A refund at the source does not point to a payment of this invoice and was not imported.',
        'ticket_without_client' => 'The ticket was opened by a visitor without an account and was not imported.',
    ],

    'cycles' => [
        'monthly' => 'Monthly',
        'quarterly' => 'Quarterly',
        'semiannually' => 'Semi-annually',
        'annually' => 'Annually',
        'biennially' => 'Biennially',
        'triennially' => 'Triennially',
        'onetime' => 'One-time',
        'free' => 'Free',
    ],

    'tax' => 'Tax',

    'limitations' => [
        'Not yet tested against a real WHMCS installation: the importer follows WHMCS\'s published database and API documentation (WHMCS 8.0 to 9.0) and was tested on sample data.',
        'Passwords are only kept when the account owner\'s login has the account\'s e-mail address and WHMCS stored a bcrypt hash; other customers choose a new password with "Forgot password". Extra users of an account and contacts\' logins are not imported; contacts become addresses.',
        'Encrypted data is never read: service passwords, card and bank details, security answers, transfer codes, two-factor secrets and gateway tokens.',
        'Every billing cycle of a product becomes its own Agovena product, in draft. Setup fees, quantity prices of configurable options, product addons, bundles, custom fields and price override or free setup promotions are not imported.',
        'Services keep the account name and server they had, and domains their status and expiry date. Agovena does not manage imported servers or renew imported domains at a registrar yet.',
        'Quotes, affiliates, ticket notes and attachments, e-mail history and the activity log are not imported.',
    ],
];
