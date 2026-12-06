<?php
namespace TargetCS\CommunityDonate\Service;

/**
 * Thin PayPal REST client. Credentials come from the TargetCS donate options
 * (shared by donations and membership, as both use the same PayPal account).
 */
class PayPal
{
    protected $app;

    public function __construct(\XF\App $app)
    {
        $this->app = $app;
    }

    protected function option($id, $default = '')
    {
        $v = $this->app->options()->$id;
        return ($v === null || $v === '') ? $default : $v;
    }

    public function isConfigured()
    {
        return trim((string)$this->option('targetCsDonateClientId')) !== ''
            && trim((string)$this->option('targetCsDonateSecret')) !== '';
    }

    public function baseUrl()
    {
        return $this->option('targetCsDonateMode', 'sandbox') === 'live'
            ? 'https://api-m.paypal.com'
            : 'https://api-m.sandbox.paypal.com';
    }

    public function token()
    {
        $clientId = trim((string)$this->option('targetCsDonateClientId'));
        $secret = trim((string)$this->option('targetCsDonateSecret'));
        if (!$clientId || !$secret)
        {
            throw new \RuntimeException('PayPal credentials are not configured.');
        }

        $res = $this->app->http()->client()->request('POST', $this->baseUrl() . '/v1/oauth2/token', [
            'auth' => [$clientId, $secret],
            'form_params' => ['grant_type' => 'client_credentials'],
            'headers' => ['Accept' => 'application/json'],
            'timeout' => 20
        ]);

        $data = json_decode((string)$res->getBody(), true);
        if (empty($data['access_token']))
        {
            throw new \RuntimeException('PayPal authentication failed.');
        }
        return $data['access_token'];
    }

    public function request($method, $path, $body = null, array $headers = [])
    {
        $opts = [
            'headers' => array_merge([
                'Authorization' => 'Bearer ' . $this->token(),
                'Accept' => 'application/json',
                'Content-Type' => 'application/json'
            ], $headers),
            'timeout' => 25,
            'http_errors' => false
        ];
        if ($body !== null)
        {
            $opts['json'] = $body;
        }

        $res = $this->app->http()->client()->request($method, $this->baseUrl() . $path, $opts);
        $data = json_decode((string)$res->getBody(), true);

        if ($res->getStatusCode() >= 300)
        {
            throw new \RuntimeException('PayPal API error ' . $res->getStatusCode() . ' on ' . $path, $res->getStatusCode());
        }
        return is_array($data) ? $data : [];
    }

    /**
     * $headers keys are lower-case header names, e.g. 'paypal-transmission-id'.
     */
    public function verifyWebhook($rawEvent, array $headers)
    {
        $webhookId = trim((string)$this->option('targetCsDonateWebhookId'));
        if (!$webhookId)
        {
            return false;
        }

        $event = json_decode($rawEvent, true);
        if (!is_array($event))
        {
            return false;
        }

        $payload = [
            'auth_algo' => $headers['paypal-auth-algo'] ?? '',
            'cert_url' => $headers['paypal-cert-url'] ?? '',
            'transmission_id' => $headers['paypal-transmission-id'] ?? '',
            'transmission_sig' => $headers['paypal-transmission-sig'] ?? '',
            'transmission_time' => $headers['paypal-transmission-time'] ?? '',
            'webhook_id' => $webhookId,
            'webhook_event' => $event
        ];

        $r = $this->request('POST', '/v1/notifications/verify-webhook-signature', $payload);
        return ($r['verification_status'] ?? '') === 'SUCCESS';
    }
}
