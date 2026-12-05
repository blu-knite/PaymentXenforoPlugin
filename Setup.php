<?php
namespace TargetCS\CommunityDonate;

use XF\AddOn\AbstractSetup;
use XF\Db\Schema\Create;
use XF\Db\Schema\Alter;

class Setup extends AbstractSetup
{
    public function install(array $stepParams = [])
    {
        $sm = $this->schemaManager();

        if (!$sm->tableExists('xf_targetcs_donation'))
        {
            $sm->createTable('xf_targetcs_donation', function(Create $table)
            {
                $table->addColumn('donation_id', 'int')->autoIncrement();
                $table->addColumn('user_id', 'int')->setDefault(0);
                $table->addColumn('username', 'varchar', 50)->setDefault('');
                $table->addColumn('amount', 'decimal', '10,2')->setDefault(0);
                $table->addColumn('message', 'varchar', 250)->setDefault('');
                $table->addColumn('public_name', 'tinyint')->setDefault(1);
                $table->addColumn('status', 'varchar', 20)->setDefault('pending');
                $table->addColumn('created_date', 'int')->setDefault(0);
                $table->addColumn('reviewed_date', 'int')->setDefault(0);
                $table->addColumn('reviewed_by', 'int')->setDefault(0);
                $table->addPrimaryKey('donation_id');
                $table->addKey(['status', 'created_date'], 'status_created');
            });
        }

        $this->createMembershipTables();
    }

    public function upgrade(array $stepParams = [])
    {
        $sm = $this->schemaManager();
        if (!$sm->tableExists('xf_targetcs_donation'))
        {
            $this->install();
            return;
        }

        $columns = $sm->getTableColumnDefinitions('xf_targetcs_donation');

        if (!isset($columns['reviewed_date']))
        {
            $sm->alterTable('xf_targetcs_donation', function(Alter $table)
            {
                $table->addColumn('reviewed_date', 'int')->setDefault(0);
            });
        }

        if (!isset($columns['reviewed_by']))
        {
            $sm->alterTable('xf_targetcs_donation', function(Alter $table)
            {
                $table->addColumn('reviewed_by', 'int')->setDefault(0);
            });
        }

        $this->createMembershipTables();
    }

    /**
     * Additive only. Creates membership tables if missing and never touches donation data.
     */
    protected function createMembershipTables()
    {
        $sm = $this->schemaManager();

        if (!$sm->tableExists('xf_targetcs_membership_order'))
        {
            $sm->createTable('xf_targetcs_membership_order', function(Create $table)
            {
                $table->addColumn('order_id', 'int')->autoIncrement();
                $table->addColumn('public_ref', 'varchar', 16);
                $table->addColumn('access_token_hash', 'char', 64);
                $table->addColumn('user_id', 'int')->setDefault(0);
                $table->addColumn('ign', 'varchar', 32);
                $table->addColumn('steam_id', 'varchar', 20);
                $table->addColumn('discord_username', 'varchar', 40);
                $table->addColumn('package_id', 'varchar', 40);
                $table->addColumn('package_name', 'varchar', 100);
                $table->addColumn('plan_id', 'varchar', 40);
                $table->addColumn('plan_name', 'varchar', 100);
                $table->addColumn('duration_days', 'int')->setDefault(0);
                $table->addColumn('price_minor', 'int');
                $table->addColumn('currency', 'char', 3);
                $table->addColumn('provider', 'varchar', 20);
                $table->addColumn('provider_order_id', 'varchar', 191)->setDefault('');
                $table->addColumn('provider_txn_id', 'varchar', 191)->setDefault('');
                $table->addColumn('payment_status', 'varchar', 20)->setDefault('pending');
                $table->addColumn('fulfillment_status', 'varchar', 20)->setDefault('awaiting_approval');
                $table->addColumn('admin_note', 'varchar', 500)->setDefault('');
                $table->addColumn('created_date', 'int')->setDefault(0);
                $table->addColumn('updated_date', 'int')->setDefault(0);
                $table->addColumn('paid_date', 'int')->setDefault(0);
                $table->addColumn('reviewed_date', 'int')->setDefault(0);
                $table->addColumn('reviewed_by', 'int')->setDefault(0);
                $table->addPrimaryKey('order_id');
                $table->addUniqueKey('public_ref', 'public_ref');
                $table->addKey('provider_order_id', 'provider_order');
                $table->addKey('provider_txn_id', 'provider_txn');
                $table->addKey(['payment_status', 'fulfillment_status'], 'status_pair');
                $table->addKey('steam_id', 'steam_id');
                $table->addKey('ign', 'ign');
                $table->addKey('created_date', 'created');
            });
        }

        if (!$sm->tableExists('xf_targetcs_membership_event'))
        {
            $sm->createTable('xf_targetcs_membership_event', function(Create $table)
            {
                $table->addColumn('event_row', 'int')->autoIncrement();
                $table->addColumn('provider', 'varchar', 20);
                $table->addColumn('event_id', 'varchar', 191);
                $table->addColumn('verified', 'tinyint')->setDefault(0);
                $table->addColumn('status', 'varchar', 20)->setDefault('processing');
                $table->addColumn('attempts', 'int')->setDefault(0);
                $table->addColumn('error', 'varchar', 500)->setDefault('');
                $table->addColumn('received_date', 'int')->setDefault(0);
                $table->addColumn('processed_date', 'int')->setDefault(0);
                $table->addPrimaryKey('event_row');
                $table->addUniqueKey(['provider', 'event_id'], 'provider_event');
            });
        }

        if (!$sm->tableExists('xf_targetcs_membership_audit'))
        {
            $sm->createTable('xf_targetcs_membership_audit', function(Create $table)
            {
                $table->addColumn('audit_id', 'int')->autoIncrement();
                $table->addColumn('order_id', 'int');
                $table->addColumn('admin_user_id', 'int')->setDefault(0);
                $table->addColumn('action', 'varchar', 20);
                $table->addColumn('prev_status', 'varchar', 20)->setDefault('');
                $table->addColumn('new_status', 'varchar', 20)->setDefault('');
                $table->addColumn('note', 'varchar', 500)->setDefault('');
                $table->addColumn('action_date', 'int')->setDefault(0);
                $table->addPrimaryKey('audit_id');
                $table->addKey(['order_id', 'action_date'], 'order_date');
            });
        }
    }

    /**
     * Membership tables hold payment records, so uninstall keeps them.
     * Donation table removal is unchanged from the original add-on.
     */
    public function uninstall(array $stepParams = [])
    {
        $this->schemaManager()->dropTable('xf_targetcs_donation');
    }
}
