<?php

namespace ESolution\Inventory\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReorderNotification extends Model
{
    protected $table = 'inv_reorder_notifications';
    protected $guarded = [];
    protected $casts = ['resolved_at' => 'datetime'];

    public function rule(): BelongsTo
    {
        return $this->belongsTo(ReorderRule::class, 'reorder_rule_id');
    }
}
