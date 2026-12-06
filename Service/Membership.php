<?php
namespace TargetCS\CommunityDonate\Service;

use TargetCS\CommunityDonate\Gateway\GatewayInterface;
use TargetCS\CommunityDonate\Gateway\PayPalGateway;
use TargetCS\CommunityDonate\Gateway\StripeGateway;

/**
 * Membership order lifecycle.
 *
 * Payment status:     pending -> paid -> refunded, or pending/paid -> failed (failed can later become paid).
 * Fulfilment status:  awaiting_approval -> approved | rejected (admin only, paid orders only).
 *
 * A browser return never sets paid. Only a server-side capture or a verified webhook can.
 */
class Membership
{
    const PAY_PENDING = 'pending';
    const PAY_PAID = 'paid';
    const PAY_FAILED = 'failed';
    const PAY_REFUNDED = 'refunded';

    const MAX_ORDERS_PER_HOUR = 10;

    const FUL_AWAITING = 'awaiting_approval';
    const FUL_APPROVED = 'approved';
    const FUL_REJECTED = 'rejected';

    protected $app;

    public function __construct(\XF\App $app)
    {
        $this->app = $app;
    }

    protected function db()
    {
        return $this->app->db();
    }

    protected function payment()
    {
        return $this->app->service('TargetCS\CommunityDonate:Payment');
    }

    /* ---------- gateways ---------- */

    /** @return GatewayInterface[] keyed by gateway id, configured ones only */
    public function configuredGateways()
    {
        $all = [new PayPalGateway($this->app), new StripeGateway($this->app)];
        $out = [];
        foreach ($all as $gateway)
        {
            if ($gateway->isConfigured())
            {
                $out[$gateway->id()] = $gateway;
            }
        }
        return $out;
    }

    public function gateway($id)
    {
        $gateways = $this->configuredGateways();
        if (!isset($gateways[$id]))
        {
            throw new \RuntimeException('That payment method is not available right now.');
        }
        return $gateways[$id];
    }

    /* ---------- input ---------- */

    /**
     * Validates customer input. Price and plan details come from the catalogue, never from input.
     * @return array cleaned input
     * @throws \InvalidArgumentException with a list of messages in getMessage() as JSON-free text
     */
    public function cleanInput(array $input)
    {
        $errors = [];

        $plan = trim((string)($input['plan'] ?? ''));
        $gatewayId = trim((string)($input['gateway'] ?? ''));
        $ign = trim((string)($input['ign'] ?? ''));
        $steamId = trim((string)($input['steam_id'] ?? ''));
        $discord = trim((string)($input['discord_username'] ?? ''));

        if ($plan === '' || !$this->app->service('TargetCS\CommunityDonate:Catalogue')->findPlan($plan))
        {
            $errors[] = 'Please choose a valid membership plan.';
        }

        if (!in_array($gatewayId, ['paypal', 'stripe'], true))
        {
            $errors[] = 'Please choose a payment method.';
        }

        if (!preg_match('/^[A-Za-z0-9_\-\. \[\]]{3,32}$/', $ign))
        {
            $errors[] = 'In-game name must be 3 to 32 characters (letters, numbers, spaces, _ - . [ ]).';
        }

        if (!preg_match('/^7656119\d{10}$/', $steamId))
        {
            $errors[] = 'SteamID must be a 17-digit SteamID64 starting with 7656119.';
        }

        if (!preg_match('/^(?:[a-z0-9_.]{2,32}|.{2,32}#\d{4})$/i', $discord))
        {
            $errors[] = 'Discord username is not valid.';
        }

        if ($errors)
        {
            throw new \InvalidArgumentException(implode(' ', $errors));
        }

        return [
            'plan' => $plan,
            'gateway' => $gatewayId,
            'ign' => $ign,
            'steam_id' => $steamId,
            'discord_username' => $discord
        ];
    }

    /* ---------- orders ---------- */

    /**
     * Creates a pending order with a snapshot of the plan and price.
     * @return array ['order' => row, 'access_token' => plain token shown to the customer once]
     */
    public function createOrder(array $clean, $userId = 0, $ip = '')
    {
        if ($ip !== '')
        {
            $recent = (int)$this->db()->fetchOne(
                'SELECT COUNT(*) FROM xf_targetcs_membership_order WHERE ip_address = ? AND created_date > ?',
                [$ip, time() - 3600]
            );
            if ($recent >= self::MAX_ORDERS_PER_HOUR)
            {
                throw new \RuntimeException('Too many orders from your network recently. Please try again later.');
            }
        }

        $found = $this->app->service('TargetCS\CommunityDonate:Catalogue')->findPlan($clean['plan']);
        if (!$found)
        {
            throw new \InvalidArgumentException('That plan is no longer available.');
        }

        $package = $found['package'];
        $plan = $found['plan'];
        $token = bin2hex(random_bytes(32));
        $now = time();

        $row = [
            'public_ref' => 'M' . strtoupper(bin2hex(random_bytes(6))),
            'access_token_hash' => hash('sha256', $token),
            'user_id' => (int)$userId,
            'ign' => $clean['ign'],
            'steam_id' => $clean['steam_id'],
            'discord_username' => $clean['discord_username'],
            'package_id' => $package['id'],
            'package_name' => $package['name'],
            'plan_id' => $plan['id'],
            'plan_name' => $plan['name'],
            'duration_days' => (int)($plan['duration_days'] ?? 0),
            'price_minor' => (int)$plan['price_minor'],
            'currency' => 'USD',
            'provider' => $clean['gateway'],
            'provider_order_id' => '',
            'provider_txn_id' => '',
            'ip_address' => substr((string)$ip, 0, 45),
            'payment_status' => self::PAY_PENDING,
            'fulfillment_status' => self::FUL_AWAITING,
            'admin_note' => '',
            'created_date' => $now,
            'updated_date' => $now,
            'paid_date' => 0,
            'reviewed_date' => 0,
            'reviewed_by' => 0
        ];

        $this->db()->insert('xf_targetcs_membership_order', $row);
        $row['order_id'] = (int)$this->db()->lastInsertId();

        return ['order' => $row, 'access_token' => $token];
    }

    /**
     * Stores the provider checkout ID and returns the URL the customer is sent to.
     */
    public function startCheckout(array $order, GatewayInterface $gateway, $returnUrl, $cancelUrl)
    {
        $checkout = $gateway->createCheckout($order, $returnUrl, $cancelUrl);

        $this->db()->update('xf_targetcs_membership_order', [
            'provider_order_id' => $checkout['provider_order_id'],
            'updated_date' => time()
        ], 'order_id = ?', $order['order_id']);

        return $checkout['redirect_url'];
    }

    /**
     * Marks a pending order failed when the checkout session could not be created.
     */
    public function markCheckoutFailed($orderId)
    {
        $this->db()->update('xf_targetcs_membership_order', [
            'payment_status' => self::PAY_FAILED,
            'updated_date' => time()
        ], 'order_id = ? AND payment_status = ?', [(int)$orderId, self::PAY_PENDING]);
    }

    /**
     * Finds an order only if the public reference and the private access token both match.
     */
    public function findForCustomer($publicRef, $token)
    {
        if (!preg_match('/^M[A-F0-9]{12}$/', (string)$publicRef) || !preg_match('/^[a-f0-9]{64}$/', (string)$token))
        {
            return null;
        }

        $row = $this->db()->fetchRow(
            'SELECT * FROM xf_targetcs_membership_order WHERE public_ref = ?',
            $publicRef
        );
        if (!$row || !hash_equals($row['access_token_hash'], hash('sha256', $token)))
        {
            return null;
        }
        return $row;
    }

    /**
     * Customer returned from checkout. Confirms server-side with the provider, then applies the result.
     */
    public function confirmReturn(array $order, GatewayInterface $gateway, array $query)
    {
        if ($order['payment_status'] === self::PAY_PAID)
        {
            return;
        }

        $event = $gateway->confirmReturn($order, $query);
        if ($event)
        {
            $event['order_ref'] = $order['public_ref'];
            $this->payment()->apply($event, $gateway->id(), 'return');
        }
    }

    /* ---------- webhooks ---------- */

    /**
     * Processes a provider webhook. Returns an HTTP status code.
     * Duplicate events are acknowledged without reprocessing.
     */
    public function handleWebhook($gatewayId, $rawBody, array $headers)
    {
        $gateway = new PayPalGateway($this->app);
        if ($gatewayId === 'stripe')
        {
            $gateway = new StripeGateway($this->app);
        }
        elseif ($gatewayId !== 'paypal')
        {
            return 404;
        }

        if (!$gateway->verifyWebhook($rawBody, $headers))
        {
            \XF::logError("TargetCS membership webhook ($gatewayId): signature verification failed.");
            return 400;
        }

        $event = $gateway->parseWebhook($rawBody);
        if (!$event)
        {
            return 200; // verified, but an event type we do not act on
        }

        $db = $this->db();
        $existing = $db->fetchRow(
            'SELECT * FROM xf_targetcs_membership_event WHERE provider = ? AND event_id = ?',
            [$gatewayId, $event['event_id']]
        );

        if ($existing && $existing['status'] === 'processed')
        {
            return 200;
        }

        if (!$existing)
        {
            try
            {
                $db->insert('xf_targetcs_membership_event', [
                    'provider' => $gatewayId,
                    'event_id' => $event['event_id'],
                    'verified' => 1,
                    'status' => 'processing',
                    'attempts' => 1,
                    'error' => '',
                    'received_date' => time(),
                    'processed_date' => 0
                ]);
            }
            catch (\Throwable $e)
            {
                // Another delivery inserted it first. Let the next retry handle it.
                return 409;
            }
        }
        else
        {
            $db->query(
                'UPDATE xf_targetcs_membership_event SET attempts = attempts + 1, status = ? WHERE provider = ? AND event_id = ?',
                ['processing', $gatewayId, $event['event_id']]
            );
        }

        try
        {
            $outcome = $this->payment()->apply($event, $gatewayId, 'webhook')['outcome'];
            $status = 'processed';
            $error = '';
            if ($outcome === 'amount_mismatch')
            {
                $status = 'rejected';
                $error = 'Amount or currency did not match the order.';
            }
            elseif ($outcome === 'unmatched')
            {
                // Kept as unmatched so a later redelivery is still processed.
                $status = 'unmatched';
                $error = 'No matching order or donation.';
            }
            $db->update('xf_targetcs_membership_event', [
                'status' => $status,
                'error' => $error,
                'processed_date' => time()
            ], 'provider = ? AND event_id = ?', [$gatewayId, $event['event_id']]);

            return 200;
        }
        catch (\Throwable $e)
        {
            $db->update('xf_targetcs_membership_event', [
                'status' => 'failed',
                'error' => substr($e->getMessage(), 0, 500)
            ], 'provider = ? AND event_id = ?', [$gatewayId, $event['event_id']]);

            \XF::logException($e, false, "TargetCS membership webhook ($gatewayId): ");
            return 500; // provider will retry
        }
    }

    /* ---------- admin ---------- */

    /**
     * Approves a paid order. Never approves an unpaid order.
     */
    public function approve($orderId, $adminId, $note)
    {
        return $this->review($orderId, $adminId, self::FUL_APPROVED, $note);
    }

    public function reject($orderId, $adminId, $note)
    {
        return $this->review($orderId, $adminId, self::FUL_REJECTED, $note);
    }

    protected function review($orderId, $adminId, $newStatus, $note)
    {
        $db = $this->db();
        $db->beginTransaction();
        try
        {
            $row = $db->fetchRow(
                'SELECT * FROM xf_targetcs_membership_order WHERE order_id = ? FOR UPDATE',
                $orderId
            );
            if (!$row)
            {
                throw new \RuntimeException('Order not found.');
            }
            if ($row['payment_status'] !== self::PAY_PAID)
            {
                throw new \RuntimeException('Only paid orders can be approved or rejected.');
            }
            if ($row['fulfillment_status'] !== self::FUL_AWAITING)
            {
                throw new \RuntimeException('This order has already been reviewed.');
            }

            $now = time();
            $db->update('xf_targetcs_membership_order', [
                'fulfillment_status' => $newStatus,
                'admin_note' => substr((string)$note, 0, 500),
                'reviewed_by' => (int)$adminId,
                'reviewed_date' => $now,
                'updated_date' => $now
            ], 'order_id = ?', $orderId);

            $db->insert('xf_targetcs_membership_audit', [
                'order_id' => (int)$orderId,
                'admin_user_id' => (int)$adminId,
                'action' => $newStatus,
                'prev_status' => $row['fulfillment_status'],
                'new_status' => $newStatus,
                'note' => substr((string)$note, 0, 500),
                'action_date' => $now
            ]);

            $db->commit();
        }
        catch (\Throwable $e)
        {
            $db->rollback();
            throw $e;
        }

        // The review is already saved. A notification problem must not turn it into an error.
        try
        {
            $this->app->service('TargetCS\CommunityDonate:Notifier')->queue(
                'membership_' . ($newStatus === self::FUL_APPROVED ? 'approved' : 'rejected'),
                'membership',
                (int)$orderId
            );
        }
        catch (\Throwable $e)
        {
            \XF::logException($e, false, 'TargetCS membership notification: ');
        }

        return true;
    }
}
