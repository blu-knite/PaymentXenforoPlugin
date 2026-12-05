<?php
namespace TargetCS\CommunityDonate\Service;

/**
 * Discord notifications. Each notification is stored first, then delivered by a background job.
 * Failed deliveries retry with backoff and are kept in the log for manual retry in the admin panel.
 */
class Notifier
{
    const MAX_ATTEMPTS = 5;
    const JOB = 'TargetCS\CommunityDonate:SendNotification';

    protected $app;

    public function __construct(\XF\App $app)
    {
        $this->app = $app;
    }

    public function queue($event, $target, $targetId)
    {
        $db = $this->app->db();
        $db->insert('xf_targetcs_notification_log', [
            'event' => $event,
            'target' => $target,
            'target_id' => (int)$targetId,
            'status' => 'pending',
            'attempts' => 0,
            'error' => '',
            'created_date' => time(),
            'sent_date' => 0
        ]);
        $logId = (int)$db->lastInsertId();

        $this->enqueue($logId, 'targetcsNotify' . $logId);
        return $logId;
    }

    public function enqueue($logId, $uniqueId, $runTime = 0)
    {
        if ($runTime > time())
        {
            $this->app->jobManager()->enqueueLater($uniqueId, $runTime, self::JOB, ['log_id' => (int)$logId], false);
        }
        else
        {
            $this->app->jobManager()->enqueueUnique($uniqueId, self::JOB, ['log_id' => (int)$logId], false);
        }
    }

    /**
     * Attempts one delivery. Retries are scheduled with exponential backoff.
     */
    public function deliver($logId)
    {
        $db = $this->app->db();
        $log = $db->fetchRow('SELECT * FROM xf_targetcs_notification_log WHERE log_id = ?', $logId);
        if (!$log || $log['status'] === 'sent')
        {
            return;
        }

        $attempts = (int)$log['attempts'] + 1;
        $db->update('xf_targetcs_notification_log', ['attempts' => $attempts], 'log_id = ?', $logId);

        $url = $this->webhookFor($log['target']);
        if ($url === '')
        {
            $this->markFailed($logId, 'Discord webhook is not configured. Retry after setting it.');
            return;
        }

        $payload = $this->buildPayload($log);
        if (!$payload)
        {
            $this->markFailed($logId, 'The related record no longer exists.');
            return;
        }

        try
        {
            $this->app->http()->client()->post($url, ['json' => $payload, 'timeout' => 5]);
            $db->update('xf_targetcs_notification_log', [
                'status' => 'sent',
                'error' => '',
                'sent_date' => time()
            ], 'log_id = ?', $logId);
        }
        catch (\Throwable $e)
        {
            $message = substr($e->getMessage(), 0, 400);
            if ($attempts >= self::MAX_ATTEMPTS)
            {
                $this->markFailed($logId, $message);
                return;
            }

            $db->update('xf_targetcs_notification_log', ['error' => $message], 'log_id = ?', $logId);
            $delay = 60 * (2 ** $attempts);
            $this->enqueue($logId, 'targetcsNotifyRetry' . $logId . '_' . $attempts, time() + $delay);
        }
    }

    protected function markFailed($logId, $message)
    {
        $this->app->db()->update('xf_targetcs_notification_log', [
            'status' => 'failed',
            'error' => substr($message, 0, 500)
        ], 'log_id = ?', $logId);
    }

    protected function webhookFor($target)
    {
        $options = $this->app->options();
        $url = $target === 'membership'
            ? trim((string)$options->targetCsMembershipDiscordWebhook)
            : trim((string)$options->targetCsDonateWebhook);

        if ($url === '' || !preg_match('#^https://#i', $url))
        {
            return '';
        }
        return $url;
    }

    /**
     * Builds a Discord embed. Never includes access tokens, provider IDs or raw payloads.
     */
    protected function buildPayload(array $log)
    {
        $db = $this->app->db();
        $colours = [
            'paid' => 3066993, 'approved' => 3066993,
            'failed' => 15158332, 'rejected' => 15158332,
            'refunded' => 15105570
        ];
        $parts = explode('_', $log['event'], 2);
        $outcome = $parts[1] ?? $parts[0];

        if ($log['target'] === 'membership')
        {
            $o = $db->fetchRow('SELECT * FROM xf_targetcs_membership_order WHERE order_id = ?', $log['target_id']);
            if (!$o)
            {
                return null;
            }
            $duration = (int)$o['duration_days'] === 0 ? 'Lifetime' : $o['duration_days'] . ' days';
            $fields = [
                ['name' => 'Reference', 'value' => $o['public_ref'], 'inline' => true],
                ['name' => 'Package', 'value' => $o['package_name'] . ' - ' . $o['plan_name'], 'inline' => true],
                ['name' => 'Duration', 'value' => $duration, 'inline' => true],
                ['name' => 'In-game name', 'value' => $o['ign'], 'inline' => true],
                ['name' => 'SteamID64', 'value' => $o['steam_id'], 'inline' => true],
                ['name' => 'Discord', 'value' => $o['discord_username'], 'inline' => true],
                ['name' => 'Amount', 'value' => Membership::formatMinor($o['price_minor']) . ' ' . $o['currency'], 'inline' => true],
                ['name' => 'Payment', 'value' => $o['payment_status'], 'inline' => true],
                ['name' => 'Approval', 'value' => $o['fulfillment_status'], 'inline' => true]
            ];
            $title = 'Membership: ' . str_replace('_', ' ', $outcome);
        }
        else
        {
            $d = $db->fetchRow('SELECT * FROM xf_targetcs_donation WHERE donation_id = ?', $log['target_id']);
            if (!$d)
            {
                return null;
            }
            $fields = [
                ['name' => 'Reference', 'value' => $d['public_ref'] ?: ('#' . $d['donation_id']), 'inline' => true],
                ['name' => 'Member', 'value' => $d['public_name'] ? $d['username'] : 'Anonymous', 'inline' => true],
                ['name' => 'Amount', 'value' => '$' . number_format((float)$d['amount'], 2) . ' USD', 'inline' => true],
                ['name' => 'Payment', 'value' => $d['payment_status'], 'inline' => true],
                ['name' => 'Donation status', 'value' => $d['status'], 'inline' => true],
                ['name' => 'Message', 'value' => $d['message'] !== '' ? $d['message'] : 'No message', 'inline' => false]
            ];
            $title = 'Donation: ' . str_replace('_', ' ', $outcome);
        }

        return [
            'username' => 'TargetCS Payments',
            'allowed_mentions' => ['parse' => []],
            'embeds' => [[
                'title' => $title,
                'color' => $colours[$outcome] ?? 3447003,
                'fields' => $fields,
                'timestamp' => gmdate('c')
            ]]
        ];
    }
}
