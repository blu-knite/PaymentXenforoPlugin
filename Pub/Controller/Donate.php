<?php
namespace TargetCS\CommunityDonate\Pub\Controller;

use XF\Pub\Controller\AbstractController;

class Donate extends AbstractController
{
    protected function stats()
    {
        $goal = max(1, (float)$this->options()->targetCsDonateGoal);
        $launch = max(0, (float)$this->options()->targetCsDonateLaunchAmount);

        $approved = (float)$this->app->db()->fetchOne(
            "SELECT COALESCE(SUM(amount), 0) FROM xf_targetcs_donation WHERE status = 'approved' AND payment_status <> 'refunded'"
        );

        $raised = $launch + $approved;

        return [
            'raised' => number_format($raised, 2, '.', ''),
            'goal' => number_format($goal, 2, '.', ''),
            'percent' => min(100, round(($raised / $goal) * 100, 1))
        ];
    }

    protected function sendDonationWebhook(array $donation)
    {
        $webhook = trim((string)$this->options()->targetCsDonateWebhook);
        if (!$webhook || !preg_match('#^https://#i', $webhook))
        {
            return;
        }

        $adminUrl = $this->app->router('admin')->buildLink('canonical:targetcs-donations');
        $name = $donation['public_name'] ? $donation['username'] : 'Anonymous';

        $payload = [
            'username' => 'TargetCS Donations',
            'embeds' => [[
                'title' => 'New donation awaiting approval',
                'description' => 'A new donation request is waiting for staff verification.',
                'color' => 3447003,
                'fields' => [
                    ['name' => 'Member', 'value' => $name, 'inline' => true],
                    ['name' => 'Amount', 'value' => '$' . number_format((float)$donation['amount'], 2) . ' USD', 'inline' => true],
                    ['name' => 'Status', 'value' => 'Pending', 'inline' => true],
                    ['name' => 'Message', 'value' => $donation['message'] !== '' ? $donation['message'] : 'No message', 'inline' => false],
                    ['name' => 'Staff review', 'value' => '[Open donation management](' . $adminUrl . ')', 'inline' => false]
                ],
                'footer' => ['text' => 'Verify the PayPal payment before approving.'],
                'timestamp' => gmdate('c')
            ]]
        ];

        try
        {
            $this->app->http()->client()->post($webhook, [
                'json' => $payload,
                'timeout' => 5
            ]);
        }
        catch (\Throwable $e)
        {
            \XF::logException($e, false, 'TargetCS donation webhook: ');
        }
    }

    public function actionIndex()
    {
        if (!\XF::visitor()->user_id)
        {
            return $this->redirect($this->buildLink('login'), 'Please log in before submitting a donation.');
        }

        $gateways = $this->service('TargetCS\CommunityDonate:Membership')->configuredGateways();

        return $this->view('TargetCS\CommunityDonate:Donate', 'targetcs_donate_form', [
            'stats' => $this->stats(),
            'hasPaypal' => isset($gateways['paypal']),
            'hasStripe' => isset($gateways['stripe']),
            'submitLabel' => $gateways ? 'Continue to payment' : 'Continue to PayPal'
        ]);
    }

    public function actionSubmit()
    {
        $this->assertPostOnly();

        $visitor = \XF::visitor();
        if (!$visitor->user_id)
        {
            return $this->noPermission();
        }

        $amount = round((float)$this->filter('amount', 'num'), 2);
        $message = trim((string)$this->filter('message', 'str'));
        $publicName = $this->filter('public_name', 'bool');

        $gateways = $this->service('TargetCS\CommunityDonate:Membership')->configuredGateways();
        if ($gateways)
        {
            return $this->submitWithGateway($gateways, $amount, $message, $publicName);
        }

        // No gateway configured: original PayPal-link flow, unchanged.
        if ($amount < 1 || $amount > 500)
        {
            return $this->error('Donation amount must be between $1 and $500.');
        }

        if (mb_strlen($message) > 250)
        {
            $message = mb_substr($message, 0, 250);
        }

        $donation = [
            'user_id' => $visitor->user_id,
            'username' => $visitor->username,
            'amount' => $amount,
            'message' => $message,
            'public_name' => $publicName ? 1 : 0,
            'status' => 'pending',
            'created_date' => time()
        ];

        $this->app->db()->insert('xf_targetcs_donation', $donation);
        $this->sendDonationWebhook($donation);

        $paypal = trim((string)$this->options()->targetCsDonatePayPalLink);

        if (!$paypal || !preg_match('#^https://(www\.)?paypal\.com/#i', $paypal))
        {
            return $this->error('The request was saved, but the PayPal donation link is not configured correctly.');
        }

        if (stripos($paypal, 'paypal.com/paypalme/') !== false)
        {
            $paypal = rtrim($paypal, '/') . '/' . rawurlencode(number_format($amount, 2, '.', '') . 'USD');
        }

        return $this->redirect($paypal);
    }

    protected function submitWithGateway(array $gateways, $amount, $message, $publicName)
    {
        $visitor = \XF::visitor();
        $choice = (string)$this->filter('gateway', 'str');
        if (!isset($gateways[$choice]))
        {
            $choice = array_keys($gateways)[0];
        }

        $service = $this->service('TargetCS\CommunityDonate:Donation');

        try
        {
            $created = $service->create($amount, $message, $publicName, $visitor->user_id, $visitor->username, $choice);
        }
        catch (\InvalidArgumentException $e)
        {
            return $this->error($e->getMessage());
        }

        $donation = $created['donation'];

        try
        {
            $base = ['ref' => $donation['public_ref'], 'access' => $created['access_token']];
            $returnUrl = $this->buildLink('canonical:community-donate/return', null, $base + ['gateway' => $choice]);
            $cancelUrl = $this->buildLink('canonical:community-donate/cancel', null, $base);

            $redirect = $service->startCheckout($donation, $gateways[$choice], $returnUrl, $cancelUrl);
        }
        catch (\Throwable $e)
        {
            $service->markCheckoutFailed($donation['donation_id']);
            \XF::logException($e, false, 'TargetCS donation checkout: ');
            return $this->error('We could not start the donation checkout. Please try again, or choose the other payment method.');
        }

        return $this->redirect($redirect);
    }

    public function actionReturn()
    {
        $ref = $this->filter('ref', 'str');
        $access = $this->filter('access', 'str');
        $gatewayId = $this->filter('gateway', 'str');

        $service = $this->service('TargetCS\CommunityDonate:Donation');
        $donation = $service->findForCustomer($ref, $access);
        if (!$donation)
        {
            return $this->notFound();
        }

        try
        {
            if ($gatewayId === $donation['provider'])
            {
                $gateway = $this->service('TargetCS\CommunityDonate:Membership')->gateway($gatewayId);
                $service->confirmReturn($donation, $gateway, [
                    'token' => $this->filter('token', 'str'),
                    'session_id' => $this->filter('session_id', 'str')
                ]);
            }
        }
        catch (\Throwable $e)
        {
            \XF::logException($e, false, 'TargetCS donation return: ');
        }

        return $this->redirect($this->buildLink('community-donate/status', null, [
            'ref' => $donation['public_ref'],
            'access' => $access
        ]));
    }

    public function actionCancel()
    {
        return $this->redirect($this->buildLink('community-donate/status', null, [
            'ref' => $this->filter('ref', 'str'),
            'access' => $this->filter('access', 'str')
        ]), 'Donation checkout was cancelled. No payment was taken.');
    }

    public function actionStatus()
    {
        $donation = $this->service('TargetCS\CommunityDonate:Donation')->findForCustomer(
            $this->filter('ref', 'str'),
            $this->filter('access', 'str')
        );
        if (!$donation)
        {
            return $this->notFound();
        }

        return $this->view('TargetCS\CommunityDonate:Donate', 'targetcs_donate_status', [
            'donation' => [
                'public_ref' => $donation['public_ref'],
                'amount' => number_format((float)$donation['amount'], 2),
                'payment_status' => $donation['payment_status'],
                'status' => $donation['status']
            ]
        ]);
    }

    public function actionSupporters()
    {
        $rows = $this->app->db()->fetchAll(
            "SELECT donation_id, user_id, username, amount, message, public_name, reviewed_date
             FROM xf_targetcs_donation
             WHERE status = 'approved' AND payment_status <> 'refunded'
             ORDER BY reviewed_date DESC, donation_id DESC"
        );

        return $this->view('TargetCS\CommunityDonate:Supporters', 'targetcs_donate_supporters', [
            'donations' => $rows,
            'stats' => $this->stats(),
            'launchAmount' => number_format(max(0, (float)$this->options()->targetCsDonateLaunchAmount), 2, '.', '')
        ]);
    }
}
