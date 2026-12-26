<?php

use ESolution\Inventory\Support\AccountingCatalog;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Mirrors laravel-accounting's services / service_accounts migrations (uuid keys, service_id FK, no service_code on accounts).
function createAccountingCatalogFixture(string $prefix): void
{
    Schema::create($prefix . 'services', function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->string('service_code', 100)->unique();
        $table->string('service_name', 200);
        $table->string('module_name', 100);
        $table->boolean('is_active')->default(true);
        $table->timestamps();
    });
    Schema::create($prefix . 'service_accounts', function (Blueprint $table) use ($prefix): void {
        $table->uuid('id')->primary();
        $table->uuid('service_id');
        $table->string('mapping_key', 150)->unique();
        $table->string('mapping_name', 200);
        $table->enum('position', ['D', 'K']);
        $table->uuid('account_id')->nullable();
        $table->boolean('is_dynamic')->default(false);
        $table->boolean('is_required')->default(true);
        $table->timestamps();
        $table->foreign('service_id')->references('id')->on($prefix . 'services')->cascadeOnDelete();
    });
    DB::table($prefix . 'services')->insert([
        ['id' => '00000000-0000-0000-0000-000000000001', 'service_code' => 'STOCK_TRANSFER', 'service_name' => 'Transfer', 'module_name' => 'inventory'],
        ['id' => '00000000-0000-0000-0000-000000000002', 'service_code' => 'PURCHASE_CREDIT', 'service_name' => 'Purchase', 'module_name' => 'inventory'],
    ]);
    DB::table($prefix . 'service_accounts')->insert([
        'id' => '00000000-0000-0000-0000-0000000000a1', 'service_id' => '00000000-0000-0000-0000-000000000001',
        'mapping_key' => 'stock_transfer_inventory_d', 'mapping_name' => 'Inventory', 'position' => 'D',
    ]);
}

test('accounting catalog reads the real services / service_accounts shape with the configured prefix', function (string $prefix): void {
    config(['accounting.table_prefix' => $prefix]);
    createAccountingCatalogFixture($prefix);
    $catalog = new AccountingCatalog();

    expect($catalog->missingServiceCodes(['STOCK_TRANSFER', 'PURCHASE_CREDIT', 'UNKNOWN']))->toBe(['UNKNOWN'])
        ->and($catalog->hasAccountMappings('STOCK_TRANSFER'))->toBeTrue()
        ->and($catalog->hasAccountMappings('PURCHASE_CREDIT'))->toBeFalse()
        ->and($catalog->mappingKey('stock_transfer_inventory_d'))->toBe(['is_dynamic' => false, 'account_id' => null])
        ->and($catalog->mappingKey('missing_key'))->toBeNull();
})->with(['acc_', 'custom_']);
