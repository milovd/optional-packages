# Mollie Payment Extension

First-party Agovena Payment Extension. Implements `PaymentGateway` plus optional
`OffersCheckoutMethods`, `SynchronizesPayments`, `CancelsPayments`, and
`ChargesRecurringPayments`.

## Merchant setup

1. Admin → Extensions → install and enable **Mollie**
2. Save a `test_` or `live_` API key (encrypted at rest; never redisplayed). Credentials are
   not read from the environment.
3. Point Mollie webhooks at `/webhooks/payments/mollie`
4. Run **Test connection** to discover enabled methods. On the command line,
   `php artisan agovena:verify-providers mollie --sandbox` refuses a stored `live_` key.

Mollie methods (iDEAL, Bancontact, cards, PayPal, …) are checkout methods of this
Extension, not separate Extensions.

## Developer notes

- Return URLs are UX only. Webhook fetch + `SynchronizesPayments` are authoritative.
- Mollie webhooks POST `id`; Agovena fetches the payment with the merchant API key.
  There is no HMAC to invent.
- Provider payment ids live on `payment_attempts.external_id`.
- Customer/mandate ids live in Extension table `mollie_mandates`.
- Core and Modules must not import `Mollie\Api\*` or this namespace except via
  the generic payment contracts.
- Core ships `mollie/mollie-api-php`. `SdkMollieApi` runs on SDK 3 and 4: version 4
  returns enums for statuses and types and leaves omitted fields uninitialized, so the
  adapter reads them through one helper and `??`. Core's adapter tests run it against a
  mocked Guzzle transport on whichever SDK Core installs.

## Recurring

`ChargesRecurringPayments` can create an off-session recurring payment when a
mandate exists. Subscriptions request that charge through Core
`ChargeRecurringPayment` and never import Mollie types.
