<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    // 4.5.0 document numbers (caller-provided or from inventory.numbering), unique per organization.
    public function up(): void
    {
        if (Schema::hasColumn('inv_documents', 'document_no')) {
            return;
        }
        Schema::table('inv_documents', function (Blueprint $table): void {
            $table->string('document_no', 128)->nullable()->after('external_id');
            $table->unique(['organization_id', 'document_no'], 'inv_document_number_unique');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('inv_documents', 'document_no')) {
            return;
        }
        Schema::table('inv_documents', function (Blueprint $table): void {
            $table->dropUnique('inv_document_number_unique');
            $table->dropColumn('document_no');
        });
    }
};
