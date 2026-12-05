<?php
namespace TargetCS\CommunityDonate\Pub\Controller;

use XF\Pub\Controller\AbstractController;

/**
 * Receives payment provider webhooks directly. These are server-to-server POSTs,
 * so the request is authenticated by the provider's signature, not by a user session.
 */
class Webhook extends AbstractController
{
    public function actionPaypal()
    {
        return $this->handle('paypal');
    }

    public function actionStripe()
    {
        return $this->handle('stripe');
    }

    /**
     * Provider servers cannot send XenForo CSRF tokens. Only the two webhook actions are exempt,
     * and each one is protected by its provider's signature check.
     */
    public function checkCsrfIfNeeded($action, \XF\Mvc\ParameterBag $params)
    {
        if (in_array(strtolower((string)$action), ['paypal', 'stripe'], true))
        {
            return;
        }
        parent::checkCsrfIfNeeded($action, $params);
    }

    protected function handle($gatewayId)
    {
        $this->assertPostOnly();

        // Raw body is required for signature verification. Do not use parsed input.
        $raw = file_get_contents('php://input');

        $headers = [];
        foreach ($_SERVER as $key => $value)
        {
            if (strpos($key, 'HTTP_') === 0)
            {
                $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = (string)$value;
            }
        }

        $membership = $this->service('TargetCS\CommunityDonate:Membership');
        $code = $membership->handleWebhook($gatewayId, (string)$raw, $headers);

        $reply = $this->view('TargetCS\CommunityDonate:Stats', '', ['json' => ['webhook' => $gatewayId, 'code' => $code]]);
        $reply->setResponseCode($code);
        return $reply;
    }
}
