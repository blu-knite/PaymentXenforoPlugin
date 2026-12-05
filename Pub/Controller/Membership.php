<?php
namespace TargetCS\CommunityDonate\Pub\Controller;

use XF\Pub\Controller\AbstractController;

class Membership extends AbstractController
{
    public function actionIndex()
    {
        return $this->renderForm([], []);
    }

    /**
     * Shows the purchase form. On validation errors the entered details are kept.
     */
    protected function renderForm(array $input, array $errors)
    {
        $membership = $this->service('TargetCS\CommunityDonate:Membership');
        $catalogue = $this->service('TargetCS\CommunityDonate:Catalogue');
        $gateways = $membership->configuredGateways();

        try
        {
            $packages = $this->presentPackages($catalogue->visible());
            $catalogueError = false;
        }
        catch (\Throwable $e)
        {
            $packages = [];
            $catalogueError = true;
        }

        return $this->view('TargetCS\CommunityDonate:Membership', 'targetcs_membership_form', [
            'packages' => $packages,
            'catalogueError' => $catalogueError,
            'hasPaypal' => isset($gateways['paypal']),
            'hasStripe' => isset($gateways['stripe']),
            'input' => [
                'ign' => (string)($input['ign'] ?? ''),
                'steam_id' => (string)($input['steam_id'] ?? ''),
                'discord_username' => (string)($input['discord_username'] ?? '')
            ],
            'errors' => $errors
        ]);
    }

    public function actionOrder()
    {
        $this->assertPostOnly();

        $input = $this->filter([
            'plan' => 'str',
            'gateway' => 'str',
            'ign' => 'str',
            'steam_id' => 'str',
            'discord_username' => 'str'
        ]);

        if (!\XF::visitor()->user_id && !$this->captchaIsValid())
        {
            return $this->renderForm($input, ['Captcha verification failed. Please try again.']);
        }

        $membership = $this->service('TargetCS\CommunityDonate:Membership');

        try
        {
            $clean = $membership->cleanInput($input);
        }
        catch (\InvalidArgumentException $e)
        {
            return $this->renderForm($input, [$e->getMessage()]);
        }

        try
        {
            $gateway = $membership->gateway($clean['gateway']);
            $created = $membership->createOrder($clean, \XF::visitor()->user_id, (string)$this->request()->getIp());
        }
        catch (\RuntimeException $e)
        {
            return $this->error($e->getMessage());
        }

        $order = $created['order'];

        try
        {
            $base = ['ref' => $order['public_ref'], 'access' => $created['access_token']];
            $returnUrl = $this->buildLink('canonical:community-membership/return', null, $base + ['gateway' => $clean['gateway']]);
            $cancelUrl = $this->buildLink('canonical:community-membership/cancel', null, $base);

            $redirect = $membership->startCheckout($order, $gateway, $returnUrl, $cancelUrl);
        }
        catch (\Throwable $e)
        {
            // Do not leave an unpayable order looking pending.
            $membership->markCheckoutFailed($order['order_id']);
            \XF::logException($e, false, 'TargetCS membership checkout: ');
            return $this->error('We could not start checkout. Please try again, or choose the other payment method.');
        }

        return $this->redirect($redirect);
    }

    public function actionReturn()
    {
        $ref = $this->filter('ref', 'str');
        $access = $this->filter('access', 'str');
        $gatewayId = $this->filter('gateway', 'str');

        $membership = $this->service('TargetCS\CommunityDonate:Membership');
        $order = $membership->findForCustomer($ref, $access);
        if (!$order)
        {
            return $this->notFound();
        }

        try
        {
            if ($gatewayId === $order['provider'])
            {
                $gateway = $membership->gateway($gatewayId);
                $membership->confirmReturn($order, $gateway, [
                    'token' => $this->filter('token', 'str'),
                    'session_id' => $this->filter('session_id', 'str')
                ]);
            }
        }
        catch (\Throwable $e)
        {
            // The status page shows the pending state. A webhook can still confirm payment later.
            \XF::logException($e, false, 'TargetCS membership return: ');
        }

        return $this->redirect($this->buildLink('community-membership/status', null, [
            'ref' => $order['public_ref'],
            'access' => $access
        ]));
    }

    public function actionCancel()
    {
        $ref = $this->filter('ref', 'str');
        $access = $this->filter('access', 'str');

        return $this->redirect($this->buildLink('community-membership/status', null, [
            'ref' => $ref,
            'access' => $access
        ]), 'Checkout was cancelled. No payment was taken.');
    }

    public function actionStatus()
    {
        $membership = $this->service('TargetCS\CommunityDonate:Membership');
        $order = $membership->findForCustomer(
            $this->filter('ref', 'str'),
            $this->filter('access', 'str')
        );
        if (!$order)
        {
            return $this->notFound();
        }

        return $this->view('TargetCS\CommunityDonate:Membership', 'targetcs_membership_status', [
            'order' => [
                'public_ref' => $order['public_ref'],
                'package_name' => $order['package_name'],
                'plan_name' => $order['plan_name'],
                'price' => \TargetCS\CommunityDonate\Service\Membership::formatMinor($order['price_minor']),
                'payment_status' => $order['payment_status'],
                'fulfillment_status' => $order['fulfillment_status'],
                'created' => $order['created_date']
            ]
        ]);
    }

    /**
     * Shapes catalogue data for the template. Prices are already server-side values.
     */
    protected function presentPackages(array $packages)
    {
        $out = [];
        foreach ($packages as $package)
        {
            $plans = [];
            foreach ($package['plans'] as $plan)
            {
                $plans[] = [
                    'id' => $plan['id'],
                    'name' => $plan['name'],
                    'price' => \TargetCS\CommunityDonate\Service\Membership::formatMinor($plan['price_minor']),
                    'duration' => $plan['duration_days'] === null ? 'Lifetime' : $plan['duration_days'] . ' days'
                ];
            }
            $out[] = [
                'id' => $package['id'],
                'name' => $package['name'],
                'description' => $package['description'],
                'plans' => $plans
            ];
        }
        return $out;
    }
}
