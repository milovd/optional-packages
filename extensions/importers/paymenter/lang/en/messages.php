<?php

return [
    'label' => 'Paymenter',
    'description' => 'Customers, catalog, orders, invoices with payments, balances, services, tickets and discount codes from a Paymenter database, read-only.',

    'fields' => [
        'host' => 'Database host',
        'host_help' => 'The MySQL or MariaDB server of your Paymenter installation. Use 127.0.0.1 with an SSH tunnel when the database is not reachable from this server.',
        'port' => 'Port',
        'database' => 'Database name',
        'username' => 'Database user',
        'username_help' => 'Create a user that may only read (GRANT SELECT). The importer never writes, and warns when the user can.',
        'password' => 'Database password',
    ],

    'check' => [
        'ok' => 'Connected read-only to a Paymenter database.',
        'schema' => 'database schema of :date',
        'not_paymenter' => 'This database does not look like a supported Paymenter database. Missing: :tables.',
        'write_privileges' => 'This database user may also change data (:privileges). The importer only reads, but a user with only SELECT is safer.',
        'newer' => 'This Paymenter is newer than :version, the version this importer was tested with. Check the dry-run carefully.',
    ],

    'errors' => [
        'connect' => 'Could not connect to the database. Check the host, port, database name, user and password, and that this server may reach the database.',
        'details' => 'Fill in a valid host, port and database name.',
        'driver' => 'This server cannot connect to MySQL or MariaDB: the PHP extension pdo_mysql is missing.',
        'read_only' => 'The database did not accept a read-only session, so nothing was read.',
        'query' => 'Reading from the Paymenter database failed. The database may have changed or the user may not read every table.',
        'closed' => 'The connection to the Paymenter database is already closed.',
    ],

    'warnings' => [
        'product_without_plan' => 'The product has no plan (price) at the source and was not imported.',
        'order_without_services' => 'The order has no services at the source and was not imported.',
        'coupon_type' => 'The discount code has a type this store does not know and was not imported.',
        'coupon_fraction' => 'The discount code is a percentage with decimals, which this store does not support; it was not imported.',
        'option_price_missing' => 'An option value has no price for this plan\'s billing period at the source; it costs nothing here until you set a price.',
    ],

    'plans' => [
        'once' => 'One-time',
        'day' => 'Daily|Every :count days',
        'week' => 'Weekly|Every :count weeks',
        'month' => 'Monthly|Every :count months',
        'year' => 'Yearly|Every :count years',
        'hour' => 'Hourly|Every :count hours',
    ],

    'limitations' => [
        'Paymenter staff accounts become customers only, without their password; staff and roles are not imported.',
        'Passwords are kept when Paymenter stored a bcrypt hash, as it does by default; other customers choose a new password with "Forgot password".',
        'Every plan of a product becomes its own Agovena product, in draft. Setup fees and hourly plans do not exist in Agovena and are reported.',
        'Configurable options keep their price for the matching billing period; options without a price for that period cost nothing.',
        'Credit and debit notes Paymenter made for an invoice are reported, not imported. Ticket attachments and e-mail history are not imported.',
        'Services keep the reference their server integration uses (the service id), so the servers keep running. Agovena does not manage imported servers yet.',
    ],
];
