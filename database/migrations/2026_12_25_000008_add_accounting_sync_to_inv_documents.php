<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('inv_documents', function (Blueprint $table): void {
            $table->string('accounting_journal_id', 64)->nullable();
            $table->timestamp('accounting_synced_at')->nullable();
            $table->text('accounting_error')->nullable();
            $table->index(['posting_completed_at', 'accounting_synced_at'], 'inv_document_accounting_sync_idx');
        });
        // Documents posted before this release committed their journal inside the posting transaction.
        DB::table('inv_documents')->whereNotNull('posting_completed_at')
            ->update(['accounting_synced_at' => DB::raw('posting_completed_at')]);
    }

    public function down(): void
    {
        Schema::table('inv_documents', function (Blueprint $table): void {
            $table->dropIndex('inv_document_accounting_sync_idx');
            $table->dropColumn(['accounting_journal_id', 'accounting_synced_at', 'accounting_error']);
        });
    }
};
