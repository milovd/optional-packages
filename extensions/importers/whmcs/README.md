# WHMCS importer

First-party Agovena Extension (category `importer`). It moves a store from a WHMCS installation
to Agovena. Core owns the whole import: the encrypted connection, the dry-run, conflicts,
mapping, the queued import, the report, rollback and the audit trail. This package only knows
WHMCS: which connection details it needs, how to read its database read-only and how WHMCS's
tables map to Agovena's import records (`App\Agovena\Imports\Contracts\ImportSource`).

Needs Agovena Core with platform imports (the `importSource()` registration). On an older Core
the Extension does nothing. Domains need the Domains Module 1.4 or later; services need the
Provisioning Module. Without them those records are skipped and reported.

**Not yet tested against a real WHMCS installation.** WHMCS is closed source and needs a
license, so the importer was built from WHMCS's published documentation and tested on sample
data shaped like that documentation. The connection test, the Admin screen and the docs say so
until a merchant has run it against a real installation.

## How it connects

A read-only MySQL or MariaDB connection to the WHMCS database. The importer:

- opens a `READ ONLY` transaction and only runs `SELECT` statements that name their columns;
- warns in the connection test when the database user may write;
- never reads encrypted or secret data: service passwords (`tblhosting.password`), card and
  bank fields on `tblclients`, stored pay methods, security answers, two-factor data, reset and
  remember tokens, order transfer codes (`tblorders.transfersecret`), fraud data, server
  credentials (`tblservers` is read for `id`, `name` and `hostname` only) and department mail
  passwords. Nothing is decrypted; the importer has no access to WHMCS's encryption key.

Create a user with only `SELECT` on the WHMCS database:

```sql
CREATE USER 'agovena_import'@'<agovena-server-ip>' IDENTIFIED BY '<a long random password>';
GRANT SELECT ON whmcs.* TO 'agovena_import'@'<agovena-server-ip>';
```

When the database is not reachable from the Agovena server, open an SSH tunnel and use
`127.0.0.1` and the tunnel port as host and port.

### Database or API

| Route | What it can do | What it cannot do |
|---|---|---|
| **Read-only database connection (used)** | Every table below in one consistent snapshot: clients with their owner login (bcrypt hash), contacts, products with prices per currency and cycle, configurable options, orders, invoices with lines and transactions, balances, services, domains, tickets with replies, promotions. Fast, batched selects. | Needs network access to MySQL or MariaDB (or an SSH tunnel). |
| WHMCS API (`GetClients`, `GetClientsDetails`, `GetClientsProducts`, `GetClientsDomains`, `GetOrders`, `GetInvoices`/`GetInvoice`, `GetTransactions`, `GetCredits`, `GetProducts`, `GetPromotions`, `GetTickets`/`GetTicket`, `GetContacts`, `GetCurrencies`) | Most records, with API credentials the merchant creates and can limit with an API role. | No password hashes (every customer resets), no configurable option definitions per product, slow paging for large stores, and `GetClientsProducts` returns decrypted service passwords the importer would have to receive and discard. Not built. |

## What is imported

| WHMCS | Agovena |
|---|---|
| `tblclients` + owner login (`tblusers` via `tblusers_clients`) | Customer with address and the `tax_id` property (when the store has a property with that key). The bcrypt hash is kept only when the owner login has the client's e-mail address and the account is not closed; others reset their password. Extra logins of an account are reported, never imported. |
| `tblcontacts` | Extra addresses of the customer (logins and permissions of 7.x sub-accounts are not read). |
| `tblproductgroups` | Categories |
| `tblproducts` x `tblpricing` | One draft product per billing cycle (Monthly, Quarterly, Semi-Annually, Annually, Biennially, Triennially; One Time and Free), priced in the default WHMCS currency with the other currencies as extra prices. A cycle a service uses that the product no longer offers becomes a product with price 0 and a warning. Setup fees are reported, not imported. |
| Configurable options (`tblproductconfiglinks`, `tblproductconfigoptions`, `tblproductconfigoptionssub`, `tblpricing` type `configoptions`) | Product options: dropdown, radio, yes/no and quantity, with the price for the product's cycle. Quantity options lose their unit price (reported). |
| `tblorders` + its services and domains | Orders `WH-<order number>`, paid, cancelled (cancelled or fraud) or pending. Pending orders get no payment and never start fulfilment. |
| `tblinvoices`, `tblinvoiceitems`, `tblaccounts` | Invoices keep the WHMCS invoice number (or the id when WHMCS had no sequential number) and exactly the subtotal, tax (both levels), applied credit and total WHMCS stored. An invoice whose amounts do not add up is not imported and listed. Payments and refunds are history: nothing is charged. Drafts are skipped. |
| `tblclients.credit` (checked against `tblcredit`) | Account balance in the store's base currency. |
| `tblhosting` (recurring cycles) | Subscriptions: status, price, period up to the next due date. Renewals only when the merchant takes them over. |
| `tblhosting` | Provisioning service instances that keep the account name (`username`) as external reference and the server name, hostname and module in their metadata. No provider is contacted. |
| `tbldomains` | Domain registrations (Domains Module) with status, registration and expiry date; the WHMCS registrar is kept in the metadata, no registrar is linked. |
| `tbltickets`, `tblticketreplies` | Tickets with the first message and every reply, department and the related service or domain. Attachments are reported. Tickets without a client are skipped. |
| `tblpromotions` | Discount codes for percentage and fixed amount promotions; restricted ones are switched off. |

Not imported: product addons, bundles, custom fields, quotes, affiliates, ticket notes and
attachments, e-mail history, the activity log, price override and free setup promotions,
balances in another currency than the store's base currency, and anything encrypted.

## Schema basis per table

WHMCS documents its schema in pieces. The importer was built against WHMCS 8.0 to 9.0; the
fixture follows WHMCS 8.13 and 9.0.

| Table | Basis | WHMCS versions |
|---|---|---|
| `tblclients`, `tblcontacts`, `tblcurrencies` | API reference (`GetClientsDetails`, `GetContacts`, `GetCurrencies`), class reference `WHMCS\User\Client` | 7.x to 9.0 |
| `tblusers`, `tblusers_clients` | Class reference `WHMCS\User\User`, users and accounts documentation | 8.0 and later (logins moved out of `tblclients` in 8.0) |
| `tblproductgroups`, `tblproducts` | API reference (`GetProducts`), class reference `WHMCS\Product\Product` and `Group` | 7.x to 9.0 |
| `tblorders` | API reference (`GetOrders`) | 7.x to 9.0 |
| `tblhosting` | API reference (`GetClientsProducts`), provisioning module parameters | 7.x to 9.0 (`qty` since 8.12, not read) |
| `tbldomains` | API reference (`GetClientsDomains`), class reference `WHMCS\Domain\Domain` | 7.x to 9.0 |
| `tblinvoices`, `tblinvoiceitems` | API reference (`GetInvoice`), class reference `WHMCS\Billing\Invoice` | 7.x to 9.0 |
| `tblaccounts`, `tblcredit` | API reference (`GetTransactions`, `GetCredits`) | 7.x to 9.0 |
| `tblpromotions` | API reference (`GetPromotions`) | 7.x to 9.0 |
| `tblconfiguration` (`Version`, `TaxType`) | Developer documentation | 7.x to 9.0 |
| `tblpricing`, configurable option tables, `tbltickets`, `tblticketreplies`, `tblticketdepartments`, `tblservers`, `tblhostingaddons` | Column names in common use; WHMCS does not document these tables in its references. **Unverified.** | assumed 8.x to 9.0 |

The connection test refuses WHMCS before 8.0 and warns for versions after 9.0.

## Tested with

Core's tests (`tests/Feature/Imports/WhmcsImportTest.php`, `WhmcsLargeImportTest.php`) run the
importer on a SQLite database built from `tests/fixtures/imports/whmcs-8.13-documented.json`:
the documented schema with invented rows, including encrypted-looking values that must never
reach Agovena. It was also loaded into MariaDB 10.11 and imported through the Admin screen with
a user that has only `SELECT`. It was **not** compared with a real WHMCS database.
