<?php
namespace TargetCS\CommunityDonate\Gateway;

/**
 * Stripe Checkout (hosted, mode=payment). Webhook signatures are verified with HMAC-SHA256
 * over "timestamp.body", as documented by Stripe, with a 5 minute tolerance.
 */
class StripeGateway implements GatewayInterface
{
    const API = 'https://api.stripe.com/v1';
    const TOLERANCE = 300;

    protected $app;

    public function __construct(\XF\App $app)
    {
        $this->app = $app;
    }

    protected function option($id)
    {
        return trim((string)$this->app->options()->$id);
    }

    public function id()
    {
        return 'stripe';
    }

    public function isConfigured()
    {
        return $this->option('targetCsDonateStripeSecretKey') !== ''
            && $this->option('targetCsDonateStripeWebhookSecret') !== '';
    }

    protected function api($method, $path, array $form = null)
    {
        $opts = [
            'headers' => [
                'Authorization' => 'Bearer ' . $this->option('targetCsDonateStripeSecretKey'),
                'Accept' => 'application/json'
            ],
            'timeout' => 25,
            'http_errors' => false
        ];
        if ($form !== null)
        {
            $opts['form_params'] = $form;
        }

        $res = $this->app->http()->client()->request($method, self::API . $path, $opts);
        if ($res->getStatusCode() >= 300)
        {
            throw new \RuntimeException('Stripe API error ' . $res->getStatusCode() . ' on ' . $path);
        }
        return json_decode((string)$res->getBody(), true) ?: [];
    }

    public function createCheckout(array $order, $returnUrl, $cancelUrl)
    {
        $form = [
            'mode' => 'payment',
            'client_reference_id' => $order['public_ref'],
            'metadata[order_ref]' => $order['public_ref'],
            'success_url' => $returnUrl . (strpos($returnUrl, '?') === false ? '?' : '&') . 'session_id={CHECKOUT_SESSION_ID}',
            'cancel_url' => $cancelUrl,
            'line_items[0][quantity]' => 1,
            'line_items[0][price_data][currency]' => 'usd',
            'line_items[0][price_data][unit_amount]' => (int)$order['price_minor'],
            'line_items[0][price_data][product_data][name]' => substr($order['package_name'] . ' - ' . $order['plan_name'], 0, 250)
        ];

        $session = $this->api('POST', '/checkout/sessions', $form);
        if (empty($session['id']) || empty($session['url']))
        {
            throw new \RuntimeException('Stripe did not return a checkout session.');
        }

        return ['redirect_url' => $session['url'], 'provider_order_id' => $session['id']];
    }

    public function confirmReturn(array $order, array $query)
    {
        $sessionId = (string)($query['session_id'] ?? '');
        if ($sessionId === '' || $sessionId !== $order['provider_order_id'])
        {
            return null;
        }

        $session = $this->api('GET', '/checkout/sessions/' . rawurlencode($sessionId));
        if (($session['payment_status'] ?? '') !== 'paid')
        {
            return null;
        }

        return [
            'event_id' => '',
            'result' => 'paid',
            'order_ref' => (string)($session['client_reference_id'] ?? ''),
            'provider_order_id' => (string)$session['id'],
            'provider_txn_id' => (string)($session['payment_intent'] ?? ''),
            'amount_minor' => (int)($session['amount_total'] ?? 0),
            'currency' => strtoupper((string)($session['currency'] ?? ''))
        ];
    }

    public function verifyWebhook($rawBody, array $headers)
    {
        $secret = $this->option('targetCsDonateStripeWebhookSecret');
        $header = (string)($headers['stripe-signature'] ?? '');
        if ($secret === '' || $header === '')
        {
            return false;
        }

        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $header) as $part)
        {
            $kv = explode('=', trim($part), 2);
            if (count($kv) !== 2)
            {
                continue;
            }
            if ($kv[0] === 't')
            {
                $timestamp = $kv[1];
            }
            elseif ($kv[0] === 'v1')
            {
                $signatures[] = $kv[1];
            }
        }

        if ($timestamp === null || !ctype_digit($timestamp) || !$signatures)
        {
            return false;
        }
        if (abs(time() - (int)$timestamp) > self::TOLERANCE)
        {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret);
        foreach ($signatures as $sig)
        {
            if (hash_equals($expected, $sig))
            {
                return true;
            }
        }
        return false;
    }

    public function parseWebhook($rawBody)
    {
        $event = json_decode($rawBody, true);
        if (!is_array($event) || empty($event['id']) || empty($event['type']))
        {
            return null;
        }

        $obj = $event['data']['object'] ?? [];
        $base = [
            'event_id' => (string)$event['id'],
            'order_ref' => '',
            'provider_order_id' => '',
            'provider_txn_id' => '',
            'amount_minor' => 0,
            'currency' => ''
        ];

        switch ($event['type'])
        {
            case 'checkout.session.completed':
                if (($obj['payment_status'] ?? '') !== 'paid')
                {
                    return null;
                }
                $base['result'] = 'paid';
                $base['order_ref'] = (string)($obj['metadata']['order_ref'] ?? $obj['client_reference_id'] ?? '');
                $base['provider_order_id'] = (string)($obj['id'] ?? '');
                $base['provider_txn_id'] = (string)($obj['payment_intent'] ?? '');
                $base['amount_minor'] = (int)($obj['amount_total'] ?? 0);
                $base['currency'] = strtoupper((string)($obj['currency'] ?? ''));
                return $base;

            case 'checkout.session.async_payment_failed':
            case 'checkout.session.expired':
                $base['result'] = 'failed';
                $base['provider_order_id'] = (string)($obj['id'] ?? '');
                $base['order_ref'] = (string)($obj['metadata']['order_ref'] ?? $obj['client_reference_id'] ?? '');
                return $base;

            case 'charge.refunded':
                $base['result'] = 'refunded';
                $base['provider_txn_id'] = (string)($obj['payment_intent'] ?? '');
                return $base;
        }

        return null;
    }
}
