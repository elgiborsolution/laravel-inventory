<?php

namespace ESolution\Inventory\DTO;

final class ReservationConsumptionData implements \JsonSerializable
{
    public function __construct(
        public int $reservationId,
        public int $lineNo,
        public int|float|string $qty,
        public string $idempotencyKey,
    ) {}

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        $values = get_object_vars($this);
        // Idempotency hash only: an int hashes as a float, as when qty was float-typed (pre-3.2 documents).
        if (is_int($values['qty'])) {
            $values['qty'] = (float) $values['qty'];
        }

        return $values;
    }
}
