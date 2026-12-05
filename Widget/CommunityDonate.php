<?php
namespace TargetCS\CommunityDonate\Widget;

use XF\Widget\AbstractWidget;

class CommunityDonate extends AbstractWidget
{
    protected $defaultOptions = [];

    public function render()
    {
        $db = $this->app->db();
        $goal = max(1, (float)$this->app->options()->targetCsDonateGoal);
        $launch = max(0, (float)$this->app->options()->targetCsDonateLaunchAmount);

        $approved = (float)$db->fetchOne(
            "SELECT COALESCE(SUM(amount), 0) FROM xf_targetcs_donation WHERE status = 'approved' AND payment_status <> 'refunded'"
        );
        $raised = $launch + $approved;

        return $this->renderer('targetcs_donate_widget', [
            'title' => $this->getTitle(),
            'raised' => number_format($raised, 2, '.', ''),
            'goal' => number_format($goal, 2, '.', ''),
            'percent' => min(100, round(($raised / $goal) * 100, 1)),
            'launchAmount' => number_format($launch, 2, '.', '')
        ]);
    }

    public function verifyOptions(\XF\Http\Request $request, array &$options, &$error = null)
    {
        return true;
    }
}
