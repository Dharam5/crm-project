<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private array $tables = [
        'whatsapp_conversations',
        'whatsapp_messages',
        'whatsapp_message_templates',
        'whatsapp_consents',
        'whatsapp_internal_notes',
    ];

    public function up(): void
    {
        foreach ($this->tables as $table) {
            $exists = DB::selectOne(
                'SELECT COUNT(*) AS total
                 FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE()
                 AND TABLE_NAME = ?',
                [$table]
            );

            if ((int) ($exists->total ?? 0) !== 1) {
                throw new RuntimeException(
                    "Required WhatsApp table is missing: {$table}"
                );
            }

            $status = DB::selectOne(
                'SELECT ENGINE
                 FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE()
                 AND TABLE_NAME = ?',
                [$table]
            );

            if (strtoupper((string) $status->ENGINE) !== 'INNODB') {
                DB::statement(
                    "ALTER TABLE `{$table}` ENGINE=InnoDB"
                );
            }
        }
    }

    public function down(): void
    {
        throw new RuntimeException(
            'This migration is intentionally irreversible. '
            . 'Do not downgrade WhatsApp tables to MyISAM.'
        );
    }
};
