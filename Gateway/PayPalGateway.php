<?php
namespace TargetCS\CommunityDonate\Gateway;

use TargetCS\CommunityDonate\Service\PayPal as PayPalClient;

/**
 * PayPal Orders v2 with intent CAPTURE.
 * Paid status is only set after a server-side capture response or a verified webhook.
 */
class PayPalGateway implements GatewayInterface
{
    protected $app;
    protected $client;

    public function __construct(\XF\App $app)
    {
        $this->app = $app;
        $this->client = new PayPalClient($app);
    }

    public function id()
    {
        return 'paypal';
    }

    public function isConfigured()
    {
        return $this->client->isConfigured();
    }

    public function createCheckout(array $order, $returnUrl, $cancelUrl)
    {
        $body = [
            'intent' => 'CAPTURE',
            'purchase_units' => [[
                'reference_id' => $order['public_ref'],
                'custom_id' => $order['public_ref'],
                'description' => substr($order['package_name'] . ' - ' . $order['plan_name'], 0, 127),
                'amount' => [
                    'currency_code' => $order['currency'],
                    'value' => self::minorToDecimal((int)$order['price_minor'])
                ]
            ]],
            'payment_source' => [
                'paypal' => [
                    'experience_context' => [
                        'user_action' => 'PAY_NOW',
                        'shipping_preference' => 'NO_SHIPPING',
                        'return_url' => $returnUrl,
                        'cancel_url' => $cancelUrl
                    ]
                ]
            ]
        ];

        $res = $this->client->request('POST', '/v2/checkout/orders', $body, [
            'PayPal-Request-Id' => 'create-' . $order['public_ref']
        ]);

        $approve = null;
        foreach ((array)($res['links'] ?? []) as $link)
        {
            if (in_array($link['rel'] ?? '', ['payer-action', 'approve'], true))
            {
                $approve = $link['href'];
                break;
            }
        }

        if (empty($res['id']) || !$approve)
        {
            throw new \RuntimeException('PayPal did not return a checkout link.');
        }

        return ['redirect_url' => $approve, 'provider_order_id' => $res['id']];
    }

    public function confirmReturn(array $order, array $query)
    {
        $providerOrderId = (string)($query['token'] ?? '');
        if ($providerOrderId === '' || $providerOrderId !== $order['provider_order_id'])
        {
            return null;
        }

        // Capture server-side. The request ID makes a repeated return idempotent on PayPal's side.
        try
        {
            $res = $this->client->request(
                'POST',
                '/v2/checkout/orders/' . rawurlencode($providerOrderId) . '/capture',
                (object)[],
                ['PayPal-Request-Id' => 'capture-' . $order['public_ref']]
            );
        }
        catch (\RuntimeException $e)
        {
            // 422 means the order was already captured, for example by a faster webhook.
            // Read the order back instead of treating it as an error.
            if ($e->getCode() !== 422)
            {
                throw $e;
            }
            $res = $this->client->request('GET', '/v2/checkout/orders/' . rawurlencode($providerOrderId));
        }

        $capture = $res['purchase_units'][0]['payments']['captures'][0] ?? null;
        if (!$capture || ($res['status'] ?? '') !== 'COMPLETED')
        {
            return null;
        }

        return [
            'event_id' => '',
            'result' => ($capture['status'] ?? '') === 'COMPLETED' ? 'paid' : 'ignored',
            'order_ref' => (string)($res['purchase_units'][0]['custom_id'] ?? ''),
            'provider_order_id' => $providerOrderId,
            'provider_txn_id' => (string)$capture['id'],
            'amount_minor' => self::decimalToMinor($capture['amount']['value'] ?? '0'),
            'currency' => strtoupper((string)($capture['amount']['currency_code'] ?? ''))
        ];
    }

    public function verifyWebhook($rawBody, array $headers)
    {
        return $this->client->verifyWebhook($rawBody, $headers);
    }

    public function parseWebhook($rawBody)
    {
        $event = json_decode($rawBody, true);
        if (!is_array($event) || empty($event['id']) || empty($event['event_type']))
        {
            return null;
        }

        $r = $event['resource'] ?? [];
        $base = [
            'event_id' => (string)$event['id'],
            'order_ref' => (string)($r['custom_id'] ?? ''),
            'provider_order_id' => (string)($r['supplementary_data']['related_ids']['order_id'] ?? ''),
            'provider_txn_id' => (string)($r['id'] ?? ''),
            'amount_minor' => self::decimalToMinor($r['amount']['value'] ?? '0'),
            'currency' => strtoupper((string)($r['amount']['currency_code'] ?? ''))
        ];

        switch ($event['event_type'])
        {
            case 'PAYMENT.CAPTURE.COMPLETED':
                $base['result'] = 'paid';
                return $base;

            case 'PAYMENT.CAPTURE.DENIED':
            case 'PAYMENT.CAPTURE.DECLINED':
                $base['result'] = 'failed';
                return $base;

            case 'PAYMENT.CAPTURE.REFUNDED':
                $base['result'] = 'refunded';
                return $base;
        }

        return null;
    }

    public static function minorToDecimal($minor)
    {
        return sprintf('%d.%02d', intdiv($minor, 100), $minor % 100);
    }

    public static function decimalToMinor($value)
    {
        list($whole, $frac) = array_pad(explode('.', (string)$value, 2), 2, '0');
        return ((int)$whole * 100) + (int)str_pad(substr($frac, 0, 2), 2, '0');
    }
}
