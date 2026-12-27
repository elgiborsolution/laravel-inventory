<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    // PostgreSQL builds the index CONCURRENTLY, which cannot run inside a transaction.
    public $withinTransaction = false;

    // 4.5.0 document numbers (caller-provided or from inventory.numbering), unique per organization. Re-runnable.
    public function up(): void
    {
        $db = Schema::getConnection();
        if (! Schema::hasColumn('inv_documents', 'document_no')) {
            // Binary collation on MySQL/MariaDB so 'GR-1' and 'gr-1' are different numbers, as on PostgreSQL/SQLite
            // (same choice as laravel-support's elgibor_sequences).
            $collation = match (true) {
                $db->getDriverName() === 'mariadb', $db->getDriverName() === 'mysql' && $db->isMaria() => 'utf8mb4_nopad_bin',
                $db->getDriverName() === 'mysql' => version_compare($db->getServerVersion(), '8.0.17', '>=') ? 'utf8mb4_0900_bin' : 'utf8mb4_bin',
                default => null,
            };
            Schema::table('inv_documents', function (Blueprint $table) use ($collation): void {
                $table->string('document_no', 128)->nullable()->collation($collation)->after('external_id');
            });
        }

        if ($db->getDriverName() === 'pgsql') {
            // Build the index without blocking writes, then attach it as the constraint (a brief lock only).
            $table = $db->getTablePrefix() . 'inv_documents';
            $valid = $db->selectOne("SELECT i.indisvalid FROM pg_index i WHERE i.indexrelid = to_regclass('inv_document_number_unique')");
            if ($valid !== null && ! $valid->indisvalid) {
                $db->statement('DROP INDEX CONCURRENTLY inv_document_number_unique'); // left by an interrupted run
            }
            $db->statement("CREATE UNIQUE INDEX CONCURRENTLY IF NOT EXISTS inv_document_number_unique ON {$table} (organization_id, document_no)");
            if ($db->selectOne("SELECT 1 FROM pg_constraint WHERE conname = 'inv_document_number_unique' AND conrelid = to_regclass(?)", [$table]) === null) {
                $db->statement("ALTER TABLE {$table} ADD CONSTRAINT inv_document_number_unique UNIQUE USING INDEX inv_document_number_unique");
            }

            return;
        }
        if (! Schema::hasIndex('inv_documents', 'inv_document_number_unique')) {
            Schema::table('inv_documents', function (Blueprint $table): void {
                $table->unique(['organization_id', 'document_no'], 'inv_document_number_unique');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('inv_documents', 'document_no')) {
            return;
        }
        Schema::table('inv_documents', function (Blueprint $table): void {
            if (Schema::hasIndex('inv_documents', 'inv_document_number_unique')) {
                $table->dropUnique('inv_document_number_unique');
            }
            $table->dropColumn('document_no');
        });
    }
};
