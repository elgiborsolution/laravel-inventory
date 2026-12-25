<?php

namespace ESolution\Inventory\Models;

use Illuminate\Database\Eloquent\Model;

/** A certificate belongs to exactly one existing Batch or Serial (its tracking identity). */
class Certificate extends Model
{
    protected $table = 'inv_certificates';
    protected $guarded = [];
    protected $casts = ['issued_at' => 'date','expires_at' => 'date'];

    protected static function booted(): void
    {
        static::saving(function (self $certificate): void {
            $owner = match ((string) $certificate->trackable_type) {
                (new Batch())->getMorphClass() => Batch::class,
                (new Serial())->getMorphClass() => Serial::class,
                default => throw new \DomainException('Certificates can only be attached to a Batch or Serial.'),
            };
            if ($certificate->trackable_id === null || ! $owner::query()->whereKey($certificate->trackable_id)->exists()) {
                throw new \DomainException('Certificate tracking identity does not exist.');
            }
            if (trim((string) $certificate->type) === '' || trim((string) $certificate->number) === '') {
                throw new \DomainException('Certificate type and number are required.');
            }
            if ($certificate->issued_at !== null && $certificate->expires_at !== null
                && $certificate->expires_at->isBefore($certificate->issued_at)) {
                throw new \DomainException('Certificate expiry cannot precede its issue date.');
            }
        });
    }
}
