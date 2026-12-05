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
    }

    public function uninstall(array $stepParams = [])
    {
        $this->schemaManager()->dropTable('xf_targetcs_donation');
    }
}
