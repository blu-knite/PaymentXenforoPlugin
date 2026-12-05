<?php
namespace TargetCS\CommunityDonate\Pub\View;

class Stats extends \XF\Mvc\View
{
    public function renderRaw()
    {
        $this->response->header('Content-Type', 'application/json; charset=utf-8');
        $this->response->header('Cache-Control', 'no-store');
        return json_encode(['ok' => true] + $this->params['json']);
    }
}
