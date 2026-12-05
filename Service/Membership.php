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
    public function createOrder(array $clean, $userId = 0)
    {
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
            $this->applyEvent($event, $gateway->id(), 'return');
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
            $outcome = $this->applyEvent($event, $gatewayId, 'webhook');
            $status = $outcome === 'amount_mismatch' ? 'rejected' : 'processed';
            $error = $outcome === 'amount_mismatch' ? 'Amount or currency did not match the order.' : '';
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

    /**
     * Applies a verified, normalised event to an order. Returns a short outcome string.
     */
    public function applyEvent(array $event, $gatewayId, $source)
    {
        $db = $this->db();
        $orderId = $this->resolveOrderId($event, $gatewayId);
        if (!$orderId)
        {
            \XF::logError("TargetCS membership $source ($gatewayId): no matching order for event.");
            return 'unmatched';
        }

        $db->beginTransaction();
        try
        {
            $row = $db->fetchRow(
                'SELECT * FROM xf_targetcs_membership_order WHERE order_id = ? FOR UPDATE',
                $orderId
            );
            if (!$row || $row['provider'] !== $gatewayId)
            {
                $db->rollback();
                return 'unmatched';
            }

            $now = time();
            $outcome = 'ignored';

            switch ($event['result'])
            {
                case 'paid':
                    if ($row['payment_status'] === self::PAY_PAID)
                    {
                        $outcome = 'duplicate';
                        break;
                    }
                    if ((int)$event['amount_minor'] !== (int)$row['price_minor'] || $event['currency'] !== $row['currency'])
                    {
                        $db->rollback();
                        \XF::logError("TargetCS membership $source ($gatewayId): amount/currency mismatch on {$row['public_ref']}.");
                        return 'amount_mismatch';
                    }
                    $db->update('xf_targetcs_membership_order', [
                        'payment_status' => self::PAY_PAID,
                        'provider_txn_id' => $event['provider_txn_id'] ?: $row['provider_txn_id'],
                        'paid_date' => $now,
                        'updated_date' => $now
                    ], 'order_id = ?', $orderId);
                    $outcome = 'paid';
                    break;

                case 'failed':
                    if ($row['payment_status'] === self::PAY_PENDING)
                    {
                        $db->update('xf_targetcs_membership_order', [
                            'payment_status' => self::PAY_FAILED,
                            'updated_date' => $now
                        ], 'order_id = ?', $orderId);
                        $outcome = 'failed';
                    }
                    break;

                case 'refunded':
                    if ($row['payment_status'] === self::PAY_PAID)
                    {
                        $db->update('xf_targetcs_membership_order', [
                            'payment_status' => self::PAY_REFUNDED,
                            'updated_date' => $now
                        ], 'order_id = ?', $orderId);
                        $outcome = 'refunded';
                    }
                    break;
            }

            $db->commit();
            return $outcome;
        }
        catch (\Throwable $e)
        {
            throw $e;
        }
    }

    protected function resolveOrderId(array $event, $gatewayId)
    {
        $db = $this->db();

        if (!empty($event['order_ref']))
        {
            $id = $db->fetchOne(
                'SELECT order_id FROM xf_targetcs_membership_order WHERE public_ref = ? AND provider = ?',
                [$event['order_ref'], $gatewayId]
            );
            if ($id) return (int)$id;
        }
        if (!empty($event['provider_order_id']))
        {
            $id = $db->fetchOne(
                'SELECT order_id FROM xf_targetcs_membership_order WHERE provider_order_id = ? AND provider = ?',
                [$event['provider_order_id'], $gatewayId]
            );
            if ($id) return (int)$id;
        }
        if (!empty($event['provider_txn_id']))
        {
            $id = $db->fetchOne(
                'SELECT order_id FROM xf_targetcs_membership_order WHERE provider_txn_id = ? AND provider = ?',
                [$event['provider_txn_id'], $gatewayId]
            );
            if ($id) return (int)$id;
        }
        return 0;
    }

    /** Formats integer cents as a USD string, e.g. 250 -> "$2.50". */
    public static function formatMinor($minor)
    {
        return sprintf('$%d.%02d', intdiv((int)$minor, 100), (int)$minor % 100);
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
            return true;
        }
        catch (\Throwable $e)
        {
            throw $e;
        }
    }
}
