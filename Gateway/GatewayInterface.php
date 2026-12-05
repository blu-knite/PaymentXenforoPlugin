<?php
namespace TargetCS\CommunityDonate\Gateway;

/**
 * Every payment gateway implements this. The order service only talks to this interface,
 * so a new provider can be added without changing order or fulfilment logic.
 *
 * Normalised event array returned by parseWebhook() and confirmReturn():
 *   event_id          string  provider event identifier (may be empty for returns)
 *   result            string  paid | failed | refunded | ignored
 *   order_ref         string  our public order reference, if the provider echoed it back
 *   provider_order_id string  provider checkout/order identifier
 *   provider_txn_id   string  provider payment/capture identifier
 *   amount_minor      int     amount in cents, 0 when not applicable
 *   currency          string  ISO currency code, uppercase
 */
interface GatewayInterface
{
    /** Gateway identifier, e.g. 'paypal' or 'stripe'. */
    public function id();

    /** Whether credentials are present so this gateway can be offered at checkout. */
    public function isConfigured();

    /**
     * Creates a hosted checkout for an order.
     * @return array ['redirect_url' => string, 'provider_order_id' => string]
     */
    public function createCheckout(array $order, $returnUrl, $cancelUrl);

    /**
     * Server-to-server confirmation after the customer returns from checkout.
     * Returns a normalised event, or null if nothing can be confirmed yet.
     */
    public function confirmReturn(array $order, array $query);

    /** Verifies the webhook signature using the raw request body and headers. */
    public function verifyWebhook($rawBody, array $headers);

    /** Parses a verified webhook body into a normalised event, or null to ignore it. */
    public function parseWebhook($rawBody);
}
