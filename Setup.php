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

        $this->createDonationGatewayColumns();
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

        $this->createDonationGatewayColumns();
        $this->createMembershipTables();
    }

    /**
     * Adds gateway columns to the donation table. Existing rows get safe defaults.
     * Legacy PayPal-link donations keep payment_status 'none' and the original manual flow.
     */
    protected function createDonationGatewayColumns()
    {
        $sm = $this->schemaManager();
        $columns = $sm->getTableColumnDefinitions('xf_targetcs_donation');
        $add = [
            'public_ref' => function(Alter $t) { $t->addColumn('public_ref', 'varchar', 16)->setDefault(''); },
            'access_token_hash' => function(Alter $t) { $t->addColumn('access_token_hash', 'char', 64)->setDefault(''); },
            'provider' => function(Alter $t) { $t->addColumn('provider', 'varchar', 20)->setDefault(''); },
            'provider_order_id' => function(Alter $t) { $t->addColumn('provider_order_id', 'varchar', 191)->setDefault(''); },
            'provider_txn_id' => function(Alter $t) { $t->addColumn('provider_txn_id', 'varchar', 191)->setDefault(''); },
            'payment_status' => function(Alter $t) { $t->addColumn('payment_status', 'varchar', 20)->setDefault('none'); },
            'amount_minor' => function(Alter $t) { $t->addColumn('amount_minor', 'int')->setDefault(0); },
            'currency' => function(Alter $t) { $t->addColumn('currency', 'char', 3)->setDefault('USD'); },
            'paid_date' => function(Alter $t) { $t->addColumn('paid_date', 'int')->setDefault(0); },
        ];
        foreach ($add as $name => $fn)
        {
            if (!isset($columns[$name]))
            {
                $sm->alterTable('xf_targetcs_donation', $fn);
            }
        }

        // Lookup index for donation references. Ignored if it already exists.
        try
        {
            $sm->alterTable('xf_targetcs_donation', function(Alter $t) { $t->addKey('public_ref', 'public_ref'); });
        }
        catch (\Throwable $e)
        {
        }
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
                $table->addColumn('ip_address', 'varchar', 45)->setDefault('');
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
                $table->addKey(['ip_address', 'created_date'], 'ip_created');
            });
        }
        else
        {
            // Installs from 1.8.0 lack the rate-limit column.
            $columns = $sm->getTableColumnDefinitions('xf_targetcs_membership_order');
            if (!isset($columns['ip_address']))
            {
                $sm->alterTable('xf_targetcs_membership_order', function(Alter $t)
                {
                    $t->addColumn('ip_address', 'varchar', 45)->setDefault('');
                    $t->addKey(['ip_address', 'created_date'], 'ip_created');
                });
            }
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

        if (!$sm->tableExists('xf_targetcs_notification_log'))
        {
            $sm->createTable('xf_targetcs_notification_log', function(Create $table)
            {
                $table->addColumn('log_id', 'int')->autoIncrement();
                $table->addColumn('event', 'varchar', 40);
                $table->addColumn('target', 'varchar', 20);
                $table->addColumn('target_id', 'int');
                $table->addColumn('status', 'varchar', 20)->setDefault('pending');
                $table->addColumn('attempts', 'int')->setDefault(0);
                $table->addColumn('error', 'varchar', 500)->setDefault('');
                $table->addColumn('created_date', 'int')->setDefault(0);
                $table->addColumn('sent_date', 'int')->setDefault(0);
                $table->addPrimaryKey('log_id');
                $table->addKey(['status', 'created_date'], 'status_created');
                $table->addKey(['target', 'target_id'], 'target_ref');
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
