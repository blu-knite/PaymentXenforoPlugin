<?php
namespace TargetCS\CommunityDonate\Service;

use TargetCS\CommunityDonate\Gateway\GatewayInterface;

/**
 * Gateway-backed donations. These use the same gateways as membership but a separate
 * checkout page. Legacy PayPal-link donations are handled by the Donate controller unchanged.
 *
 * Payment is verified automatically. An administrator still approves the donation before it
 * appears on the supporters wall, as before.
 */
class Donation
{
    const MIN_MINOR = 100;
    const MAX_MINOR = 50000;

    protected $app;

    public function __construct(\XF\App $app)
    {
        $this->app = $app;
    }

    /**
     * Validates amount and message, then creates a pending donation with a private access token.
     * @return array ['donation' => row, 'access_token' => string]
     */
    public function create($amount, $message, $publicName, $userId, $username, $gatewayId = '')
    {
        $amount = round((float)$amount, 2);
        $minor = (int)round($amount * 100);
        if ($minor < self::MIN_MINOR || $minor > self::MAX_MINOR)
        {
            throw new \InvalidArgumentException('Donation amount must be between $1 and $500.');
        }

        $message = trim((string)$message);
        if (mb_strlen($message) > 250)
        {
            $message = mb_substr($message, 0, 250);
        }

        $token = bin2hex(random_bytes(32));
        $row = [
            'public_ref' => 'D' . strtoupper(bin2hex(random_bytes(6))),
            'access_token_hash' => hash('sha256', $token),
            'user_id' => (int)$userId,
            'username' => (string)$username,
            'amount' => $amount,
            'amount_minor' => $minor,
            'currency' => 'USD',
            'message' => $message,
            'public_name' => $publicName ? 1 : 0,
            'status' => 'pending',
            'payment_status' => 'pending',
            'provider' => (string)$gatewayId,
            'provider_order_id' => '',
            'provider_txn_id' => '',
            'created_date' => time(),
            'reviewed_date' => 0,
            'reviewed_by' => 0,
            'paid_date' => 0
        ];

        $this->app->db()->insert('xf_targetcs_donation', $row);
        $row['donation_id'] = (int)$this->app->db()->lastInsertId();

        return ['donation' => $row, 'access_token' => $token];
    }

    /**
     * Starts hosted checkout. The gateway receives a shaped order array so it can reuse membership drivers.
     */
    public function startCheckout(array $donation, GatewayInterface $gateway, $returnUrl, $cancelUrl)
    {
        $checkout = $gateway->createCheckout($this->asOrder($donation), $returnUrl, $cancelUrl);

        $this->app->db()->update('xf_targetcs_donation', [
            'provider' => $gateway->id(),
            'provider_order_id' => $checkout['provider_order_id']
        ], 'donation_id = ?', $donation['donation_id']);

        return $checkout['redirect_url'];
    }

    public function markCheckoutFailed($donationId)
    {
        $this->app->db()->update('xf_targetcs_donation', [
            'payment_status' => 'failed'
        ], 'donation_id = ? AND payment_status = ?', [(int)$donationId, 'pending']);
    }

    public function findForCustomer($publicRef, $token)
    {
        if (!preg_match('/^D[A-F0-9]{12}$/', (string)$publicRef) || !preg_match('/^[a-f0-9]{64}$/', (string)$token))
        {
            return null;
        }

        $row = $this->app->db()->fetchRow(
            'SELECT * FROM xf_targetcs_donation WHERE public_ref = ?',
            $publicRef
        );
        if (!$row || !hash_equals($row['access_token_hash'], hash('sha256', $token)))
        {
            return null;
        }
        return $row;
    }

    public function confirmReturn(array $donation, GatewayInterface $gateway, array $query)
    {
        if ($donation['payment_status'] === 'paid')
        {
            return;
        }

        $event = $gateway->confirmReturn($this->asOrder($donation), $query);
        if ($event)
        {
            $event['order_ref'] = $donation['public_ref'];
            $this->app->service('TargetCS\CommunityDonate:Payment')->apply($event, $gateway->id(), 'return');
        }
    }

    protected function asOrder(array $donation)
    {
        return [
            'public_ref' => $donation['public_ref'],
            'provider_order_id' => $donation['provider_order_id'],
            'package_name' => 'Community donation',
            'plan_name' => 'Donation',
            'price_minor' => (int)$donation['amount_minor'],
            'currency' => $donation['currency']
        ];
    }
}
