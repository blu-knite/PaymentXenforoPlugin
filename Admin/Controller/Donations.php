<?php
namespace TargetCS\CommunityDonate\Admin\Controller;

use XF\Admin\Controller\AbstractController;

class Donations extends AbstractController
{
    public function actionIndex()
    {
        $db = $this->app->db();

        return $this->view('TargetCS\CommunityDonate:Donations', 'targetcs_donate_admin_list', [
            'pending' => $db->fetchAll(
                "SELECT * FROM xf_targetcs_donation WHERE status = 'pending' ORDER BY created_date DESC"
            ),
            'history' => $db->fetchAll(
                "SELECT * FROM xf_targetcs_donation WHERE status <> 'pending'
                 ORDER BY reviewed_date DESC, donation_id DESC LIMIT 100"
            )
        ]);
    }

    public function actionApprove()
    {
        $this->assertPostOnly();

        $id = (int)$this->filter('donation_id', 'uint');
        $db = $this->app->db();
        $row = $db->fetchRow("SELECT * FROM xf_targetcs_donation WHERE donation_id = ?", $id);

        if (!$row) return $this->notFound();
        if ($row['status'] !== 'pending')
        {
            return $this->redirect($this->buildLink('targetcs-donations'));
        }

        // Gateway donations must be paid (verified by the provider) before approval.
        // Legacy PayPal-link donations have no provider and keep the original manual check.
        if ($row['provider'] !== '' && $row['payment_status'] !== 'paid')
        {
            return $this->error('This donation has not been confirmed as paid by the payment provider yet.');
        }

        $db->update('xf_targetcs_donation', [
            'status' => 'approved',
            'reviewed_date' => time(),
            'reviewed_by' => \XF::visitor()->user_id
        ], 'donation_id = ?', $id);

        $groupId = (int)$this->options()->targetCsDonateGroupId;
        if ($groupId > 0 && $row['user_id'])
        {
            $user = $this->em()->find('XF:User', $row['user_id']);
            if ($user)
            {
                $groups = $user->secondary_group_ids ?: [];
                if (!in_array($groupId, $groups))
                {
                    $groups[] = $groupId;
                    $user->secondary_group_ids = $groups;
                    $user->save();
                }
            }
        }

        return $this->redirect($this->buildLink('targetcs-donations'), 'Donation approved.');
    }

    public function actionDelete()
    {
        $this->assertPostOnly();

        $id = (int)$this->filter('donation_id', 'uint');
        if (!$id)
        {
            return $this->notFound();
        }

        $db = $this->app->db();
        $row = $db->fetchRow("SELECT * FROM xf_targetcs_donation WHERE donation_id = ?", $id);
        if (!$row)
        {
            return $this->notFound();
        }

        $db->delete('xf_targetcs_donation', 'donation_id = ?', $id);

        return $this->redirect($this->buildLink('targetcs-donations'), 'Donation deleted.');
    }

    public function actionReject()
    {
        $this->assertPostOnly();

        $id = (int)$this->filter('donation_id', 'uint');
        $db = $this->app->db();
        $row = $db->fetchRow("SELECT * FROM xf_targetcs_donation WHERE donation_id = ?", $id);

        if (!$row) return $this->notFound();
        if ($row['status'] !== 'pending')
        {
            return $this->redirect($this->buildLink('targetcs-donations'));
        }

        $db->update('xf_targetcs_donation', [
            'status' => 'rejected',
            'reviewed_date' => time(),
            'reviewed_by' => \XF::visitor()->user_id
        ], 'donation_id = ?', $id);

        return $this->redirect($this->buildLink('targetcs-donations'), 'Donation rejected.');
    }
}
