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
            "SELECT COALESCE(SUM(amount), 0) FROM xf_targetcs_donation WHERE status = 'approved'"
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

        return $this->view('TargetCS\CommunityDonate:Donate', 'targetcs_donate_form', [
            'stats' => $this->stats()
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

    public function actionSupporters()
    {
        $rows = $this->app->db()->fetchAll(
            "SELECT donation_id, user_id, username, amount, message, public_name, reviewed_date
             FROM xf_targetcs_donation
             WHERE status = 'approved'
             ORDER BY reviewed_date DESC, donation_id DESC"
        );

        return $this->view('TargetCS\CommunityDonate:Supporters', 'targetcs_donate_supporters', [
            'donations' => $rows,
            'stats' => $this->stats(),
            'launchAmount' => number_format(max(0, (float)$this->options()->targetCsDonateLaunchAmount), 2, '.', '')
        ]);
    }
}
