<?php

namespace ESolution\Inventory\Facades;

use ESolution\Inventory\DTO\DocumentData;
use ESolution\Inventory\DTO\ReversalRequest;
use ESolution\Inventory\DTO\StockAvailability;
use ESolution\Inventory\DTO\TransferData;
use ESolution\Inventory\Models\Document;
use ESolution\Inventory\Models\Reservation;
use ESolution\Inventory\Models\StockLock;
use Illuminate\Support\Facades\Facade;

/**
 * @method static Document post(DocumentData $document)
 * @method static string|null syncAccounting(int $documentId)
 * @method static Document transfer(TransferData $data)
 * @method static Document reverse(ReversalRequest $request)
 * @method static Document resumeApproved(int $documentId)
 * @method static Reservation reserve(int $itemId, int|float|string $qty, int $warehouseId, string $sourceType, string $sourceId)
 * @method static Reservation release(int $reservationId, int|float|string|null $qty = null)
 * @method static Reservation consume(int $reservationId, int|float|string $qty, string $idempotencyKey, ?int $documentLineId = null)
 * @method static array stockCard(int $itemId, int $warehouseId, ?int $storageLocationId = null)
 * @method static StockAvailability availability(int $itemId, int $warehouseId)
 * @method static array movements(int $itemId, string $scopeType, int $scopeId, ?string $fromDate = null, ?string $toDate = null)
 * @method static array valuation(string $scopeType, int $scopeId, ?int $itemId = null)
 * @method static StockLock lock(int $itemId, string $scopeType, int $scopeId, int|float|string $qty, ?string $reason = null, ?\DateTimeInterface $expiresAt = null)
 * @method static StockLock freeze(?int $itemId, string $scopeType, int $scopeId, ?string $reason = null, ?\DateTimeInterface $expiresAt = null)
 * @method static StockLock unlock(int $lockId)
 * @method static array reserveKit(int $kitItemId, int|float|string $kitQty, int $warehouseId, string $sourceType, string $sourceId)
 * @method static void defineKit(int $kitItemId, array $components)
 * @method static int kitAvailability(int $kitItemId, int $warehouseId)
 */
final class Inventory extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return 'inventory.manager';
    }
}
