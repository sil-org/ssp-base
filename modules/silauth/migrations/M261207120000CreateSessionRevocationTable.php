<?php

namespace Sil\SilAuth\migrations;

use yii\db\Migration;

class M261207120000CreateSessionRevocationTable extends Migration
{
    public function safeUp(): void
    {
        /* One row per user whose sessions have been revoked, plus an optional
         * row with employee_id '*' for "revoke all sessions". A session login
         * made at or before revoked_at_utc is rejected.
         * The binary collation makes employee_id matching exact, as it is when
         * compared with a session's employeeNumber attribute. */
        $this->createTable('{{session_revocation}}', [
            'employee_id' => 'varchar(255) NOT NULL PRIMARY KEY',
            'revoked_at_utc' => 'datetime NOT NULL',
        ], 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE utf8mb4_bin');
    }

    public function safeDown(): void
    {
        $this->dropTable('{{session_revocation}}');
    }
}
