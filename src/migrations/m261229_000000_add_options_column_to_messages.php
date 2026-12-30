<?php

namespace wheelform\migrations;

use craft\db\Migration;

/**
 * New installs always had this column, but sites updated from old versions never got it.
 */
class m261229_000000_add_options_column_to_messages extends Migration
{
    public function safeUp()
    {
        if (!$this->db->columnExists('{{%wheelform_messages}}', 'options')) {
            $this->addColumn('{{%wheelform_messages}}', 'options', $this->text());
        }

        return true;
    }

    public function safeDown()
    {
        return true;
    }
}
