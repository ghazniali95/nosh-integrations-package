# Changelog

All notable changes to `nosh/omniconnect`. Versions follow [Semantic Versioning](https://semver.org).

## v1.1.4 — 2026-12-18

### Fixed
- **A status update addressed to the id the app gave on accept is no longer dropped.** Delivery Hero's order_accepted takes a `remoteOrderId`; when the app sends its own order number there, later updates (cancel, pickup) come to that number, not to our PANDA-n, and were answered 200 and ignored (foodpanda UAT, f10g-2651-j9s2, cancel for ORD-20261217-HAGFPL). An `IncomingOrderHandler` may implement the new `ResolvesOrderAlias` to map such an id to the order token; the order must still be under the vendor (and tenant) the update came for.

### Added
- A status update for an order we cannot place is logged (warning, with its body) on the configured log channel.

## v1.1.3 — 2026-12-02

### Fixed
- **A product's unit price is Delivery Hero's `unitPrice`** (was `paidPrice`). `paidPrice` is the whole line (unit price × quantity, toppings priced on their own), so every line of 2 or more was booked at double: foodpanda UAT order f10g-2649-a83x, 2 × Rs 600 fries came in as 2 × Rs 1,200. `OrderItem::total` is `paidPrice` when `unitPrice` is present. A payload with no `unitPrice` still reads `paidPrice` as the unit, as before.

## v1.1.2 — 2026-11-23

Delivery Hero UAT (Direct Integration checklist).

### Changed
- **Order dispatch is answered `202 Accepted`** (was `200`), as the UAT checklist expects (case 2.1.3). The body is unchanged: `{"remoteResponse": {"remoteOrderId": …}}`.
- **A remote ID no restaurant owns is answered `500`** with `{"reason": "UNKNOWN_REMOTE_ID"}` (was `401`), in multi-tenant installs (even when a global fallback secret is set). Delivery Hero retries a 500 and raises an alert; a 401 read as an auth problem on their side. A bad or missing JWT for a KNOWN remote ID is still `401`. Nothing is stored either way.

## v1.1.1 — 2026-10-08

### Fixed
- **Catalog-import results were refused in multi-tenant installs.** The `catalog-import-callback` route has no `{remoteId}` in its path, so the webhook middleware could not find a tenant's secret and answered every import result with `401`. It now also reads `?remoteId=` from the query string: put the POS vendor id on the `callbackUrl` you send with the catalog (e.g. `…/catalog-import-callback?remoteId=POS_VENDOR_1`) and the result is verified with that restaurant's secret.

## v1.1.0 — 2026-10-08

Hardening before the first production install, plus the order fields a POS needs to book foodpanda money correctly.

### Fixed
- **An order could be acknowledged without the app ever receiving it.** The `omniconnect_orders` row was written before the `IncomingOrderHandler` ran; if the handler threw, foodpanda re-sent, the re-delivery found the row, skipped the handler and acked. The handoff is now stamped `handled_at` only after the handler returns, and a re-delivery with `handled_at` still null runs the handler again. **Handlers must be idempotent on `orderToken`.** `OrderReceived` still fires once.
- **Webhook verification failed open on a blank secret.** A live install with no `OMNICONNECT_WEBHOOK_SECRET` accepted anyone's orders. A missing secret is now a `401`, except a single-install on the `mock` transport (local dev). `DeliveryHeroDriver::verifyInboundAuth()` returns false on an empty secret instead of true.
- **Status callbacks were not scoped to the vendor.** `posOrderStatus` found the order by `remoteOrderId` alone and used the default driver; it is now matched under the `{remoteId}` it was dispatched to (and the tenant, when resolved), through that tenant's driver. A cancel for an order we do not hold no longer reaches `IncomingOrderHandler::cancelled()` with an empty token.
- `subtotal` is read from `price.subTotal` (the products' sum), falling back to `totalNet`.
- A product's `variation` sent as an object (`{name}`) is read as its name.

### Changed
- **Auto-accept is queued.** A handler returning `'accepted'` now dispatches `Orders\AcceptOrderJob` on `OMNICONNECT_QUEUE` (retries/backoff from `retry_attempts` / `retry_backoff`) instead of calling foodpanda inside the webhook, so a slow platform can no longer turn our acknowledgement into a 5xx. The job carries the tenant id, never credentials.

### Added
- `Order`: `remoteId` (the POS vendor id from the webhook URL — map branches on this), `discountTotal`, `discounts[]` (`name`, `amount`, `type`, `sponsor`), `containerCharge`, `riderTip`, `collectFromCustomer`, `payRestaurant`, `paymentType`, `preOrder`, `expectedDeliveryTime`, `riderPickupTime`, `pickupTime`.
- `OrderItem`: `platformId` (foodpanda's product id), `remoteCode` (as sent, null when blank), `discount`.
- `Customer`: `lat`, `lng`; the delivery address is composed from `delivery.address` when the customer block has none.
- `omniconnect_orders` columns (new migration, nullable): `remote_id`, `handled_at`.

## v1.0.0 — 2026-08-19

Initial release: foodpanda (Delivery Hero POS Integration Middleware) — outbound order / catalog / store / report clients, inbound Plugin API with JWT verification, multi-tenant credentials, mock transport.
