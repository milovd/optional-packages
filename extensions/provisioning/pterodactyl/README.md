# Pterodactyl Provisioning Extension

First-party Agovena Provisioning Extension. Implements `Provisioner`,
`ProvisionerLifecycle`, `ProvisionerActions`, `ProvisionerPanel`, and
`ConfiguresProvisionedProducts`.

It is **not** a Module. The Provisioning Module stays generic.

## Merchant setup

1. Admin → Extensions → install and enable **Pterodactyl**
2. Save the panel URL and an Application API key (encrypted at rest; never redisplayed)
3. Set the Pterodactyl user id that will own created servers
4. Optional Client API key enables customer start/stop/restart
5. Optional: `AGOVENA_EXT_PTERODACTYL_APPLICATION_API_KEY` / `AGOVENA_EXT_PTERODACTYL_CLIENT_API_KEY`
6. Optional: set **Panel version** to `v1` or `v2` (default `auto`)
7. Run **Test connection**
8. On each provisionable Product, select this provider and fill location / nest / egg / limits

## Panel versions

Supports Pterodactyl Panel 1.x and 2.0. The `panel_version` setting accepts
`auto` (default), `v1` or `v2`; any other value fails with a clear error.

`auto` sends one read-only probe per panel and caches the result for five
minutes: `GET /api/application/nests` answers on 1.x, and returns 404 on 2.0
where `GET /api/application/tags` answers instead. A 403 still counts as the
route existing. If neither route answers, the extension fails closed with an
"unsupported version" error; set the version explicitly in that case.

Differences handled for 2.0, based on the official 2.0 API reference and the
"Changes From 1.x" upgrade page (docs.pterodactyl.io/v2):

- Nest endpoints are removed. The product `nest_id` holds an egg tag id on 2.0.
  Nest choices list `GET /api/application/tags`, egg choices use
  `GET /api/application/eggs?filter[tag]={slug}`, and egg details use
  `GET /api/application/eggs/{egg}?include=variables,tags`.
- A product saved with a 1.x nest id keeps working when no tag has that id and
  exactly one tag carries it as `legacy_nest_id`.
- Egg membership in the configured tag is checked explicitly, because 2.0 has
  no nested egg route that would enforce it.
- Servers have no nest attribute or include; ownership checks rely on the egg
  id plus that tag membership check.
- The external id lookup is sent without includes, and the create payload
  drops the `nest` field.
- Application requests send `Accept: application/json` on 2.0 and keep
  `application/vnd.pterodactyl.v1+json` on 1.x. Bearer authentication and
  existing API keys are unchanged.

Server create, suspend, unsuspend, delete, build and startup updates use the
same routes on both versions. 2.0 support is verified against the documented
contract with faked HTTP responses, not yet against a live 2.0 panel.

## URL and TLS

Panel URL must be `http` or `https` without userinfo. Private-network hosts are
allowed because self-hosted panels are commonly on LAN.

**SSRF tradeoff:** an Admin who can configure this Extension can point Agovena
at an internal URL. That is an accepted operator capability, not a customer
input. Redirects are disabled. TLS verification defaults to on; disable only
for a known self-signed panel.

The Application API key is never shown to customers.

## Product mapping

Location, nest, egg, memory, disk, CPU, and related limits live in the
provisionable capability `provider_settings`. They are not Core Product columns.

## Idempotency

Creates send `external_id = agovena-{serviceInstanceId}`. Retries look up that
id before creating another server. Mapping is stored in `pterodactyl_servers`.

Disable preserves Service Instance rows and this mapping table.
