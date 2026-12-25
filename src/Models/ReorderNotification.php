<?php

namespace ESolution\Inventory\Models;

use ESolution\Inventory\Support\DecimalCast;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReorderNotification extends Model
{
    protected $table = 'inv_reorder_notifications';
    protected $guarded = [];
    protected $casts = [
        'resolved_at' => 'datetime',
        'available_qty' => DecimalCast::class,
        'reorder_point' => DecimalCast::class,
    ];

    public function rule(): BelongsTo
    {
        return $this->belongsTo(ReorderRule::class, 'reorder_rule_id');
    }
}
