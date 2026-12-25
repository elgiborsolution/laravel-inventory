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
        $values['qty'] = LineData::canonical($values['qty']);

        return $values;
    }
}
