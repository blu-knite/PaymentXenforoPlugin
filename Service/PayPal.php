<?php
namespace TargetCS\CommunityDonate\Service;

class PayPal
{
    protected $app;
    public function __construct(\XF\App $app) { $this->app = $app; }

    protected function option($id, $default = '')
    {
        $v = $this->app->options()->$id;
        return ($v === null || $v === '') ? $default : $v;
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
        if (!$clientId || !$secret) throw new \RuntimeException('PayPal credentials are not configured.');

        $client = $this->app->http()->client();
        $res = $client->request('POST', $this->baseUrl() . '/v1/oauth2/token', [
            'auth' => [$clientId, $secret],
            'form_params' => ['grant_type' => 'client_credentials'],
            'headers' => ['Accept' => 'application/json'],
            'timeout' => 20
        ]);
        $data = json_decode((string)$res->getBody(), true);
        if (empty($data['access_token'])) throw new \RuntimeException('PayPal authentication failed.');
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
            'timeout' => 25
        ];
        if ($body !== null) $opts['json'] = $body;
        $res = $this->app->http()->client()->request($method, $this->baseUrl() . $path, $opts);
        return json_decode((string)$res->getBody(), true) ?: [];
    }

    public function verifyWebhook(array $event, array $server)
    {
        $webhookId = trim((string)$this->option('targetCsDonateWebhookId'));
        if (!$webhookId) return false;

        $payload = [
            'auth_algo' => $server['HTTP_PAYPAL_AUTH_ALGO'] ?? '',
            'cert_url' => $server['HTTP_PAYPAL_CERT_URL'] ?? '',
            'transmission_id' => $server['HTTP_PAYPAL_TRANSMISSION_ID'] ?? '',
            'transmission_sig' => $server['HTTP_PAYPAL_TRANSMISSION_SIG'] ?? '',
            'transmission_time' => $server['HTTP_PAYPAL_TRANSMISSION_TIME'] ?? '',
            'webhook_id' => $webhookId,
            'webhook_event' => $event
        ];
        $r = $this->request('POST', '/v1/notifications/verify-webhook-signature', $payload);
        return ($r['verification_status'] ?? '') === 'SUCCESS';
    }
}
