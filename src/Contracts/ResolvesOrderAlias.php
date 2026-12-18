<?php

namespace Nosh\OmniConnect\Contracts;

/**
 * Optional, for an IncomingOrderHandler: other ids the app gave the platform.
 *
 * We answer a new order with our remoteOrderId (PANDA-n), but the app may name
 * the order differently when it accepts it (Delivery Hero's order_accepted takes
 * a `remoteOrderId` too). The platform then addresses later status updates —
 * a cancel, a pickup — to THAT id. Implement this on your handler to map such an
 * id back to the order token; the package still checks the order belongs to the
 * vendor and restaurant the update came for.
 */
interface ResolvesOrderAlias
{
    /**
     * The order token for an id your app gave the platform, or null.
     *
     * @param  string       $remoteOrderId  the id in the status update's path
     * @param  string       $remoteId       the vendor the update is for
     * @param  string|null  $tenantId       that vendor's tenant, when known
     */
    public function orderTokenForAlias(string $remoteOrderId, string $remoteId, ?string $tenantId): ?string;
}
