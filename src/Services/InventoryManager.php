<?php

namespace ESolution\Inventory\Services;

use ESolution\Inventory\Contracts\LedgerRepository;
use ESolution\Inventory\DTO\DocumentData;
use ESolution\Inventory\DTO\ReversalRequest;
use ESolution\Inventory\DTO\StockAvailability;
use ESolution\Inventory\DTO\TransferData;
use ESolution\Inventory\Models\Document;
use ESolution\Inventory\Models\Reservation;
use ESolution\Inventory\Models\StockLock;

final class InventoryManager
{
    public function __construct(
        private readonly PostingEngine $posting,
        private readonly ReservationService $reservations,
        private readonly ResumeApprovedDocument $approvalResume,
        private readonly StockAvailabilityService $availability,
        private readonly TransferReversalService $movements,
    ) {}

    public function post(DocumentData $data): Document
    {
        return $this->posting->post($data);
    }

    /** Re-send a posted document's journal (idempotent), e.g. after the post-commit accounting call failed. */
    public function syncAccounting(int $documentId): ?string
    {
        return $this->posting->syncAccounting($documentId);
    }

    public function transfer(TransferData $data): Document
    {
        return $this->movements->transfer($data);
    }

    public function reverse(ReversalRequest $request): Document
    {
        return $this->movements->reverse($request);
    }

    public function resumeApproved(int $documentId): Document
    {
        return $this->approvalResume->handle($documentId);
    }

    public function reserve(int $itemId, int|float|string $qty, int $warehouseId, string $sourceType, string $sourceId): Reservation
    {
        return $this->reservations->reserve($itemId, $qty, $warehouseId, $sourceType, $sourceId);
    }

    /** @return list<Reservation> one reservation per kit component */
    public function reserveKit(int $kitItemId, int|float|string $kitQty, int $warehouseId, string $sourceType, string $sourceId): array
    {
        return app(KitService::class)->reserve($kitItemId, $kitQty, $warehouseId, $sourceType, $sourceId);
    }

    /** @param list<array{item_id: int, qty: float|int|string, uom_id: int, cost_share?: float|int|string|null}> $components */
    public function defineKit(int $kitItemId, array $components): void
    {
        app(KitService::class)->define($kitItemId, $components);
    }

    public function kitAvailability(int $kitItemId, int $warehouseId): int
    {
        return app(KitService::class)->availability($kitItemId, $warehouseId);
    }

    public function release(int $id, int|float|string|null $qty = null): Reservation
    {
        return $this->reservations->release($id, $qty);
    }

    public function consume(int $id, int|float|string $qty, string $key, ?int $lineId = null): Reservation
    {
        return $this->reservations->consume($id, $qty, $key, $lineId);
    }

    /** @return list<array<string, mixed>> */
    public function stockCard(int $itemId, int $warehouseId, ?int $storageLocationId = null): array
    {
        return app(StockCardReport::class)->forItem($itemId, $warehouseId, $storageLocationId);
    }

    /** @return list<array<string, mixed>> Ledger movements for an item in a warehouse/rack scope. */
    public function movements(int $itemId, string $scopeType, int $scopeId, ?string $fromDate = null, ?string $toDate = null): array
    {
        return app(LedgerRepository::class)->movements($itemId, $scopeType, $scopeId, $fromDate, $toDate);
    }

    /** @return list<array{item_id: int, qty: string, value: string}> 6-decimal strings */
    public function valuation(string $scopeType, int $scopeId, ?int $itemId = null): array
    {
        return app(LedgerRepository::class)->valuation($scopeType, $scopeId, $itemId);
    }

    public function lock(int $itemId, string $scopeType, int $scopeId, int|float|string $qty, ?string $reason = null, ?\DateTimeInterface $expiresAt = null): StockLock
    {
        return app(StockLockService::class)->lock($itemId, $scopeType, $scopeId, $qty, $reason, $expiresAt);
    }

    public function freeze(?int $itemId, string $scopeType, int $scopeId, ?string $reason = null, ?\DateTimeInterface $expiresAt = null): StockLock
    {
        return app(StockLockService::class)->freeze($itemId, $scopeType, $scopeId, $reason, $expiresAt);
    }

    public function unlock(int $lockId): StockLock
    {
        return app(StockLockService::class)->unlock($lockId);
    }

    public function availability(int $itemId, int $warehouseId): StockAvailability
    {
        return $this->availability->forItem($itemId, $warehouseId);
    }
}
