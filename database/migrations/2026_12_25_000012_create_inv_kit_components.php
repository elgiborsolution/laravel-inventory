<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Bundle/Kit bill: a non-stocked parent item (item_type `kit`) made of stock components.
        Schema::create('inv_kit_components', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('kit_item_id')->constrained('inv_items');
            $table->foreignId('component_item_id')->constrained('inv_items');
            $table->decimal('qty', 24, 6);
            $table->foreignId('uom_id')->constrained('inv_uoms');
            $table->timestamps();
            $table->unique(['kit_item_id', 'component_item_id'], 'inv_kit_component_unique');
            $table->index('component_item_id', 'inv_kit_component_item_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inv_kit_components');
    }
};
