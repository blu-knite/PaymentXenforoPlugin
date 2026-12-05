<?php
namespace TargetCS\CommunityDonate\Job;

use XF\Job\AbstractJob;

class SendNotification extends AbstractJob
{
    protected $defaultData = ['log_id' => 0];

    public function run($maxRunTime)
    {
        $this->app->service('TargetCS\CommunityDonate:Notifier')->deliver((int)$this->data['log_id']);
        return $this->complete();
    }

    public function getStatusMessage()
    {
        return 'Sending payment notification';
    }

    public function canCancel()
    {
        return false;
    }

    public function canTriggerByChoice()
    {
        return false;
    }
}
