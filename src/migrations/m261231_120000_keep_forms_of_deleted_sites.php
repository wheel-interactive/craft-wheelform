<?php

namespace wheelform\migrations;

use craft\db\Migration;
use craft\db\Table;

/**
 * Deleting a site used to delete the forms that were last saved on it, with all their entries.
 */
class m261231_120000_keep_forms_of_deleted_sites extends Migration
{
    /**
     * @inheritdoc
     */
    public function safeUp()
    {
        $this->dropForeignKeyIfExists('{{%wheelform_forms}}', ['site_id']);
        $this->alterColumn('{{%wheelform_forms}}', 'site_id', $this->integer()->null());
        $this->addForeignKey(null, '{{%wheelform_forms}}', ['site_id'], Table::SITES, ['id'], 'SET NULL');

        return true;
    }

    /**
     * @inheritdoc
     */
    public function safeDown()
    {
        return true;
    }
}
