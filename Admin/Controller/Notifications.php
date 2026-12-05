<?php
namespace TargetCS\CommunityDonate\Admin\Controller;

use XF\Admin\Controller\AbstractController;

class Notifications extends AbstractController
{
    public function actionIndex()
    {
        $logs = $this->app->db()->fetchAll(
            'SELECT * FROM xf_targetcs_notification_log ORDER BY created_date DESC, log_id DESC LIMIT 100'
        );

        return $this->view('TargetCS\CommunityDonate:Notifications', 'targetcs_notifications_admin_list', [
            'logs' => $logs
        ]);
    }

    public function actionRetry()
    {
        $this->assertPostOnly();

        $logId = (int)$this->filter('log_id', 'uint');
        $db = $this->app->db();
        $log = $db->fetchRow('SELECT * FROM xf_targetcs_notification_log WHERE log_id = ?', $logId);
        if (!$log)
        {
            return $this->notFound();
        }
        if ($log['status'] === 'sent')
        {
            return $this->redirect($this->buildLink('targetcs-notifications'), 'That notification was already sent.');
        }

        $db->update('xf_targetcs_notification_log', [
            'status' => 'pending',
            'attempts' => 0,
            'error' => ''
        ], 'log_id = ?', $logId);

        $this->app->service('TargetCS\CommunityDonate:Notifier')->enqueue(
            $logId,
            'targetcsNotifyManual' . $logId . '_' . time()
        );

        return $this->redirect($this->buildLink('targetcs-notifications'), 'Notification queued for retry.');
    }
}
