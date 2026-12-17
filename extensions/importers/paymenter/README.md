# Paymenter importer

First-party Agovena Extension (category `importer`). It moves a store from a Paymenter
installation to Agovena. Core owns the whole import: the encrypted connection, the dry-run,
conflicts, mapping, the queued import, the report, rollback and the audit trail. This package
only knows Paymenter: which connection details it needs, how to read its database read-only and
how Paymenter's tables map to Agovena's import records (`App\Agovena\Imports\Contracts\ImportSource`).

Needs Agovena Core with platform imports (the `importSource()` registration). On an older Core
the Extension does nothing.

## How it connects

A read-only MySQL or MariaDB connection to the Paymenter database. The importer:

- opens a `READ ONLY` transaction and only runs `SELECT` statements;
- warns in the connection test when the database user may write;
- never reads stored payment methods (`billing_agreements`), gateway or server settings, API
  keys, OAuth data, sessions, reset tokens, two-factor secrets or passkeys.

Create a user with only `SELECT` on the Paymenter database:

```sql
CREATE USER 'agovena_import'@'<agovena-server-ip>' IDENTIFIED BY '<a long random password>';
GRANT SELECT ON paymenter.* TO 'agovena_import'@'<agovena-server-ip>';
```

When the database is not reachable from the Agovena server, open an SSH tunnel and use
`127.0.0.1` and the tunnel port as host and port.

The Paymenter API was considered and not used: it has no password hashes, coupons,
transactions or configurable options, and an admin API key can write.

## What is imported

| Paymenter | Agovena |
|---|---|
| Users | Customers with address and matching customer properties. bcrypt password hashes are kept; other customers reset their password. Staff accounts become customers only, without password. |
| Categories | Categories (switched off until you check them) |
| Products x plans x prices | One draft product per plan, prices per currency, billing interval, configurable options with their price for the plan's period |
| Orders | Orders with their items and chosen options; paid, cancelled or pending (pending orders get no payment and never start fulfilment) |
| Invoices, lines, transactions | Invoices with their Paymenter number and exact total; payments and refunds as history (nothing is charged) |
| Credits | Account balance in the store's base currency |
| Services | Subscriptions (for day, week, month and year plans) and Provisioning service instances that keep their server reference |
| Tickets and messages | Tickets with customer and staff messages |
| Coupons | Discount codes (restricted coupons are switched off) |

Not imported: draft invoices, credit and debit notes, ticket attachments, e-mail history,
setup fees, hourly billing, stored payment methods and anything secret. The dry-run lists every
case.

## Tested with

Paymenter 1.6.1 (schema up to migration `2026_10_08_000000_create_passkeys_table`), on a real
installation on MariaDB 10.11 seeded through Paymenter's own models. Core's tests run the
importer on a SQLite copy of that database (`tests/fixtures/imports/paymenter-1.6.1.json` in
Core) and on a generated database with 1000 customers and 5000 invoices. A newer Paymenter
shows a warning in the connection test.
