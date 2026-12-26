<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    // 4.3.0 marks a serial issued as stock count loss `lost` (only those may be found again by a later count).
    // Backfill: an `issued` serial whose last ledger movement is an outbound stock count line becomes `lost`.
    public function up(): void
    {
        DB::table('inv_serials')->where('status', 'issued')->orderBy('id')->chunkById(500, function ($serials): void {
            foreach ($serials as $serial) {
                $last = DB::table('inv_stock_ledgers')
                    ->join('inv_document_lines', 'inv_document_lines.id', '=', 'inv_stock_ledgers.document_line_id')
                    ->join('inv_documents', 'inv_documents.id', '=', 'inv_document_lines.document_id')
                    ->where('inv_document_lines.serial_id', $serial->id)
                    ->orderByDesc('inv_stock_ledgers.id')
                    ->first(['inv_stock_ledgers.direction', 'inv_documents.document_type']);
                if ($last !== null && $last->direction === 'out' && in_array($last->document_type, ['stock_count', 'stock_opname'], true)) {
                    DB::table('inv_serials')->where('id', $serial->id)->update(['status' => 'lost']);
                }
            }
        });
    }

    public function down(): void
    {
        DB::table('inv_serials')->where('status', 'lost')->update(['status' => 'issued']);
    }
};
