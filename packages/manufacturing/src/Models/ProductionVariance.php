<?php

namespace ESolution\InventoryManufacturing\Models;

use ESolution\Inventory\Support\DecimalCast;
use Illuminate\Database\Eloquent\Model;

class ProductionVariance extends Model
{
    protected $table = 'invm_production_variances';

    protected $casts = [
        'expected_qty' => DecimalCast::class,
        'actual_qty' => DecimalCast::class,
        'difference_qty' => DecimalCast::class,
        'amount' => DecimalCast::class,
    ];

    protected $guarded = [];

    public function save(array $options = []): bool
    {
        if ($this->exists) {
            throw new \LogicException('Posted production variances are immutable.');
        }

        return parent::save($options);
    }

    public function delete(): ?bool
    {
        throw new \LogicException('Posted production variances cannot be deleted.');
    }
}
