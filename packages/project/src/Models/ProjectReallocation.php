<?php

namespace ESolution\InventoryProject\Models;

use ESolution\Inventory\Support\DecimalCast;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProjectReallocation extends Model
{
    protected $table = 'invp_project_reallocations';

    protected $casts = ['qty' => DecimalCast::class];

    protected $guarded = [];

    public function sourceAllocation(): BelongsTo
    {
        return $this->belongsTo(ProjectAllocation::class, 'source_allocation_id');
    }

    public function destinationAllocation(): BelongsTo
    {
        return $this->belongsTo(ProjectAllocation::class, 'destination_allocation_id');
    }
}
