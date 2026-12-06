<?php
namespace TargetCS\CommunityDonate\Admin\Controller;

use XF\Admin\Controller\AbstractController;

class MembershipOrders extends AbstractController
{
    const PAGE_SIZE = 50;

    public function actionIndex()
    {
        $db = $this->app->db();
        $search = trim((string)$this->filter('q', 'str'));
        $payment = (string)$this->filter('payment', 'str');
        $fulfilment = (string)$this->filter('fulfilment', 'str');

        $where = ['1 = 1'];
        $params = [];

        if ($search !== '')
        {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $search) . '%';
            $where[] = '(ign LIKE ? OR steam_id LIKE ? OR discord_username LIKE ? OR public_ref = ?)';
            array_push($params, $like, $like, $like, $search);
        }
        if (in_array($payment, ['pending', 'paid', 'failed', 'refunded'], true))
        {
            $where[] = 'payment_status = ?';
            $params[] = $payment;
        }
        if (in_array($fulfilment, ['awaiting_approval', 'approved', 'rejected'], true))
        {
            $where[] = 'fulfillment_status = ?';
            $params[] = $fulfilment;
        }

        $orders = $db->fetchAll(
            'SELECT * FROM xf_targetcs_membership_order WHERE ' . implode(' AND ', $where)
            . ' ORDER BY created_date DESC, order_id DESC LIMIT ' . self::PAGE_SIZE,
            $params
        );

        foreach ($orders as &$row)
        {
            $row['price_display'] = \TargetCS\CommunityDonate\Service\Membership::formatMinor($row['price_minor']);
        }
        unset($row);

        return $this->view('TargetCS\CommunityDonate:MembershipOrders', 'targetcs_membership_admin_list', [
            'orders' => $orders,
            'filters' => ['q' => $search, 'payment' => $payment, 'fulfilment' => $fulfilment]
        ]);
    }

    public function actionApprove()
    {
        return $this->reviewAction('approve', 'Membership approved.');
    }

    public function actionReject()
    {
        return $this->reviewAction('reject', 'Membership rejected.');
    }

    protected function reviewAction($method, $message)
    {
        $this->assertPostOnly();

        $orderId = (int)$this->filter('order_id', 'uint');
        $note = trim((string)$this->filter('admin_note', 'str'));

        // Explicit confirmation: the form must send confirm=1, which the template sets via a checkbox.
        if (!$this->filter('confirm', 'bool'))
        {
            return $this->error('Please tick the confirmation box to continue.');
        }

        $membership = $this->service('TargetCS\CommunityDonate:Membership');

        try
        {
            $membership->{$method}($orderId, \XF::visitor()->user_id, $note);
        }
        catch (\RuntimeException $e)
        {
            return $this->error($e->getMessage());
        }

        return $this->redirect($this->buildLink('targetcs-membership'), $message);
    }
}
