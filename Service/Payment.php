<?php
namespace TargetCS\CommunityDonate\Service;

/**
 * Single place where verified provider events change payment state.
 * Used by membership orders and donations. Callers must only pass verified events:
 * either a server-side return confirmation or a signature-checked webhook.
 */
class Payment
{
    protected static $targets = [
        'membership' => [
            'table' => 'xf_targetcs_membership_order',
            'pk' => 'order_id',
            'amount' => 'price_minor',
            'updated' => true
        ],
        'donation' => [
            'table' => 'xf_targetcs_donation',
            'pk' => 'donation_id',
            'amount' => 'amount_minor',
            'updated' => false
        ]
    ];

    protected $app;

    public function __construct(\XF\App $app)
    {
        $this->app = $app;
    }

    /**
     * Finds the record an event belongs to. Our own references (M... membership, D... donation)
     * are preferred, then provider IDs. Returns ['target' => ..., 'id' => ...] or null.
     */
    public function resolve(array $event, $gatewayId)
    {
        $ref = (string)($event['order_ref'] ?? '');
        if ($ref !== '')
        {
            if ($ref[0] === 'M')
            {
                return $this->lookup('membership', 'public_ref', $ref, $gatewayId);
            }
            if ($ref[0] === 'D')
            {
                return $this->lookup('donation', 'public_ref', $ref, $gatewayId);
            }
        }

        foreach (['provider_order_id', 'provider_txn_id'] as $column)
        {
            $value = (string)($event[$column] ?? '');
            if ($value === '')
            {
                continue;
            }
            foreach (['membership', 'donation'] as $target)
            {
                $found = $this->lookup($target, $column, $value, $gatewayId);
                if ($found)
                {
                    return $found;
                }
            }
        }

        return null;
    }

    protected function lookup($target, $column, $value, $gatewayId)
    {
        $t = self::$targets[$target];
        $id = $this->app->db()->fetchOne(
            "SELECT {$t['pk']} FROM {$t['table']} WHERE {$column} = ? AND provider = ?",
            [$value, $gatewayId]
        );
        return $id ? ['target' => $target, 'id' => (int)$id] : null;
    }

    /**
     * Applies a verified event inside a row lock. Returns ['outcome' => ..., 'target' => ..., 'id' => ...].
     * Outcomes: paid, failed, refunded, duplicate, ignored, amount_mismatch, unmatched.
     */
    public function apply(array $event, $gatewayId, $source)
    {
        $match = $this->resolve($event, $gatewayId);
        if (!$match)
        {
            \XF::logError("TargetCS payment $source ($gatewayId): no matching record for event.");
            return ['outcome' => 'unmatched', 'target' => null, 'id' => 0];
        }

        $t = self::$targets[$match['target']];
        $db = $this->app->db();

        $db->beginTransaction();
        try
        {
            $row = $db->fetchRow(
                "SELECT * FROM {$t['table']} WHERE {$t['pk']} = ? FOR UPDATE",
                $match['id']
            );
            if (!$row || $row['provider'] !== $gatewayId)
            {
                $db->rollback();
                return ['outcome' => 'unmatched', 'target' => null, 'id' => 0];
            }

            $now = time();
            $outcome = 'ignored';
            $update = [];

            switch ($event['result'])
            {
                case 'paid':
                    if ($row['payment_status'] === 'paid')
                    {
                        $outcome = 'duplicate';
                        break;
                    }
                    if ((int)$event['amount_minor'] !== (int)$row[$t['amount']] || $event['currency'] !== $row['currency'])
                    {
                        $db->rollback();
                        \XF::logError("TargetCS payment $source ($gatewayId): amount or currency mismatch on {$match['target']} {$match['id']}.");
                        return ['outcome' => 'amount_mismatch', 'target' => $match['target'], 'id' => $match['id']];
                    }
                    $update = [
                        'payment_status' => 'paid',
                        'paid_date' => $now,
                        'provider_txn_id' => $event['provider_txn_id'] ?: $row['provider_txn_id']
                    ];
                    $outcome = 'paid';
                    break;

                case 'failed':
                    if ($row['payment_status'] === 'pending')
                    {
                        $update = ['payment_status' => 'failed'];
                        $outcome = 'failed';
                    }
                    break;

                case 'refunded':
                    if ($row['payment_status'] === 'paid')
                    {
                        $update = ['payment_status' => 'refunded'];
                        $outcome = 'refunded';
                    }
                    break;
            }

            if ($update)
            {
                if ($t['updated'])
                {
                    $update['updated_date'] = $now;
                }
                $db->update($t['table'], $update, "{$t['pk']} = ?", $match['id']);
            }

            $db->commit();
        }
        catch (\Throwable $e)
        {
            $db->rollback();
            throw $e;
        }

        if (in_array($outcome, ['paid', 'failed', 'refunded'], true))
        {
            // Queued after commit, so a Discord outage cannot affect the payment record.
            try
            {
                $this->app->service('TargetCS\CommunityDonate:Notifier')->queue(
                    $match['target'] . '_' . $outcome,
                    $match['target'],
                    $match['id']
                );
            }
            catch (\Throwable $e)
            {
                \XF::logException($e, false, 'TargetCS payment notification: ');
            }
        }

        return ['outcome' => $outcome, 'target' => $match['target'], 'id' => $match['id']];
    }
}
