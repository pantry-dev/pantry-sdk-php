# Changelog

All notable changes to the Pantry PHP SDK (`pantry/sdk`) are documented
here. This repository is not tagged yet; everything below the Unreleased
heading is the initial implementation. Format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [Unreleased]

### Fixed

- `insert([...])` with a list now POSTs every element in order. Previously
  only the first element was sent and the rest were silently dropped. A
  failure midway throws and leaves earlier rows in place (the API has no
  transaction); an empty list sends no request.

### Added

- `executeCount()` returning the server-side filtered total (the list
  envelope's `total`), and `executeList()` returning the full list
  envelope (`items`/`total`/`limit`/`offset`).
- Typed database schema & permissions on the client: `listCollections`,
  `getCollection`, `createCollection`, `deleteCollection`, `addField`,
  `listPermissions`, `setPermissions`, `deletePermissions` (service key
  required by the API).
- Query builder `or()`: combines the flat filter group with OR instead
  of AND.

Initial implementation (predates this changelog):


- `PantryClient::create` / `PantryClient::service`: project URL parsing
  (full project URL or bare origin + project ID), automatic
  `X-Pantry-Key` header, end-user bearer token plumbing (`accessToken` /
  `onToken`), and `{request_id,status,data|error}` envelope unwrapping
  into `PantryError` with `status`, `code`, and `requestId`. No Composer
  dependencies beyond PHP itself.
- Database query builder (`$client->from(table)`): `select`, filters
  (`eq`, `neq`, `gt`, `gte`, `lt`, `lte`, `like`, `ilike`, `inList`,
  `isVal`, `isNot`), `order`, `limit`, `range`, `byId`, `insert`,
  `update`, `delete`. Filtered update/delete resolve matching rows and
  PATCH/DELETE per row (the API has no bulk mutation).
- Read-only `sql()` on the service client (refused locally on anon
  clients).
- Auth end-user client: `signUp`, `signIn`, `signOut`, `getUser`,
  `refresh`, password reset request/reset, change password, email
  verification request/resend, magic link request/consume, OAuth
  providers list and start URL.
- Storage client: bucket list/create/update, object list/upload/download/
  remove/move (rename), and signed URLs.
- Realtime channel over SSE: `on`, `subscribe`, `send` (broadcast),
  `presence`, `unsubscribe`.
- Raw `http_client` escape hatch for service-side administration routes
  the typed surface does not cover (schema, permissions, auth admin).
