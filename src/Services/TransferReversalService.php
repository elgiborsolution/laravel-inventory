<?php

namespace ESolution\Inventory\Services;

use ESolution\Inventory\Bridges\Support\TenantResolver;
use ESolution\Inventory\Contracts\ApprovalBridge;
use ESolution\Inventory\Contracts\MovementPolicyRegistry;
use ESolution\Inventory\DTO\ApprovalContext;
use ESolution\Inventory\DTO\DocumentData;
use ESolution\Inventory\DTO\LineData;
use ESolution\Inventory\DTO\ReversalRequest;
use ESolution\Inventory\DTO\TransferData;
use ESolution\Inventory\Enums\DocumentStatus;
use ESolution\Inventory\Events\DocumentPosted;
use ESolution\Inventory\Models\Batch;
use ESolution\Inventory\Models\CostAdjustment;
use ESolution\Inventory\Models\CostLayer;
use ESolution\Inventory\Models\Document;
use ESolution\Inventory\Models\DocumentLine;
use ESolution\Inventory\Models\Item;
use ESolution\Inventory\Models\Serial;
use ESolution\Inventory\Models\StockLedger;
use ESolution\Inventory\Support\AccountingCatalog;
use ESolution\Inventory\Support\Decimal;
use Illuminate\Support\Facades\DB;

/**
 * Atomic, exact-cost transfers and reversals for every stock item: any costing method and scope, batch and
 * serial tracking, rack locations. Plain lines and kit components move through PostingEngine::transferSlice().
 */
final class TransferReversalService
{
    public function __construct(
        private readonly WorkflowEngine $workflow,
        private readonly StockCardManager $cards,
        private readonly StockAvailabilityService $availability,
        private readonly MovementPolicyRegistry $policies,
        private readonly ApprovalBridge $approval,
        private readonly PolicyEngine $postingPolicy,
        private readonly PostingEngine $engine,
        private readonly KitService $kits,
        private readonly TenantResolver $tenants,
    ) {}

    public function transfer(TransferData $data): Document
    {
        $this->guard();
        $this->validateKey($data->externalId);
        if ($data->lines === [] || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $data->trxDate)
            || date('Y-m-d', strtotime($data->trxDate)) !== $data->trxDate) {
            throw new \DomainException('Transfer requires lines and a valid transaction date.');
        }
        $hash = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        $this->assertPosting(new DocumentData(
            'warehouse_transfer',
            $data->organizationId,
            $data->trxDate,
            $data->lines,
            $data->externalId,
            $data->sourceType,
            $data->sourceId,
        ));
        $lines = array_map(fn(LineData $input): array => $this->transferLine($input, $data->targetWarehouseId), $data->lines);

        $itemIds = array_map(fn(LineData $line): int => $line->itemId, $data->lines);
        $lockIds = $this->kits->lockIds($itemIds);

        return DB::transaction(function () use ($data, $hash, $itemIds, $lockIds, $lines): Document {
            // Kit components lock with the line items in one id order, as in PostingEngine::post().
            $this->kits->lockItems($itemIds, $lockIds);
            app(StockLockService::class)->lockWarehouses([...array_map(fn(LineData $line): int => $line->warehouseId, $data->lines), $data->targetWarehouseId]);
            $existing = Document::query()->where('organization_id', $data->organizationId)
                ->where('source_type', $data->sourceType)->where('external_id', $data->externalId)
                ->lockForUpdate()->first();
            if ($existing !== null) {
                return $this->retry($existing, $hash);
            }
            $document = app(DocumentNumbering::class)->create('warehouse_transfer', $data->organizationId, $data->trxDate, null, fn(?string $documentNo): Document => Document::create(($documentNo === null ? [] : ['document_no' => $documentNo]) + [
                'document_type' => 'warehouse_transfer', 'organization_id' => $data->organizationId,
                'source_type' => $data->sourceType, 'source_id' => $data->sourceId,
                'external_id' => $data->externalId, 'idempotency_hash' => $hash,
                'trx_date' => $data->trxDate, 'status' => DocumentStatus::DRAFT,
                // The request is kept so an approval-paused transfer can execute exactly as requested.
                'meta' => ['_transfer' => ['target_warehouse_id' => $data->targetWarehouseId, 'lines' => $lines]],
            ]));
            if ($this->pausedForApproval($document, $lines)) {
                return $document->refresh()->load('lines');
            }

            return $this->executeTransfer($document);
        }, 3);
    }

    /**
     * Validate and normalise one transfer request line (stored in the document's `_transfer` meta). A plain line
     * names its tracking in meta: `batches` [{batch_id, qty}] (or LineData batchId), `serial_ids` (or LineData
     * serialId for one unit) and `target_storage_location_id`; the source rack is LineData storageLocationId.
     * Within one warehouse the racks must differ. A kit line carries only meta `components`.
     *
     * @return array<string, mixed>
     */
    private function transferLine(LineData $input, int $targetWarehouseId): array
    {
        $qty = $this->sixDecimals($input->qty);
        $bonus = $this->sixDecimals($input->qtyBonus);
        $discount = $this->sixDecimals($input->discountPerUnit);
        $isKit = $this->kits->isKit($input->itemId);
        $meta = $input->meta;
        $allowed = $isKit ? ['components'] : ['batches', 'serial_ids', 'target_storage_location_id'];
        if ($qty === null || Decimal::cmp($qty, 0) <= 0
            || $bonus === null || Decimal::cmp($bonus, 0) !== 0 || array_diff(array_keys($meta), $allowed) !== []
            || $input->unitCost !== null || $input->totalCost !== null || $input->transactionPrice !== null
            || $discount === null || Decimal::cmp($discount, 0) !== 0) {
            throw new \DomainException('Transfer requires positive six-decimal quantities and no cost/bonus override; line meta accepts only ' . implode(', ', $allowed) . '.');
        }
        $int = fn($value) => $value === null ? null : filter_var($value, FILTER_VALIDATE_INT);
        $target = $int($meta['target_storage_location_id'] ?? null);
        $serials = $meta['serial_ids'] ?? ($input->serialId === null ? [] : [$input->serialId]);
        $batches = $meta['batches'] ?? [];
        if ($target === false || ! is_array($serials) || ! array_is_list($serials) || ! is_array($batches) || ! array_is_list($batches)
            || ($input->serialId !== null && isset($meta['serial_ids'])) || ($input->batchId !== null && $batches !== [])
            || ($serials !== [] && $batches !== [])) {
            throw new \DomainException('Transfer line tracking: give serial_ids (or one serialId), or batches (or one batchId), and an integer target_storage_location_id.');
        }
        $serials = array_map($int, $serials);
        if (in_array(false, $serials, true) || in_array(null, $serials, true) || count(array_unique($serials)) !== count($serials)) {
            throw new \DomainException('Transfer line serial_ids must be distinct serial ids.');
        }
        $normalised = [];
        foreach ($batches as $batch) {
            $batchId = is_array($batch) ? $int($batch['batch_id'] ?? null) : false;
            $batchQty = is_array($batch) && isset($batch['qty']) && (is_int($batch['qty']) || is_float($batch['qty']) || is_string($batch['qty']))
                ? $this->sixDecimals($batch['qty']) : null;
            if (! is_int($batchId) || array_diff(array_keys($batch), ['batch_id', 'qty']) !== [] || $batchQty === null || Decimal::cmp($batchQty, 0) <= 0
                || isset($normalised[$batchId])) {
                throw new \DomainException('Transfer line batches must be distinct {batch_id, qty} entries with positive quantities.');
            }
            $normalised[$batchId] = $batchQty;
        }
        if ($normalised !== [] && Decimal::cmp(Decimal::sum(array_values($normalised)), $qty) !== 0) {
            throw new \DomainException('Transfer line batches must add up to the line quantity.');
        }
        if ($input->warehouseId === $targetWarehouseId && ($isKit || $input->storageLocationId === $target)) {
            throw new \DomainException('Transfer requires a different target warehouse, or a different storage location within one warehouse.');
        }

        return ['item_id' => $input->itemId, 'uom_id' => $input->uomId, 'warehouse_id' => $input->warehouseId,
            'storage_location_id' => $input->storageLocationId, 'target_storage_location_id' => $target,
            'batch_id' => $input->batchId, 'batches' => array_map(fn(int $id, string $q): array => ['batch_id' => $id, 'qty' => $q], array_keys($normalised), $normalised),
            'serial_ids' => $serials, 'qty' => $qty, 'meta' => $isKit ? $meta : []];
    }

    /** Move the stock of a transfer whose request is stored in its `_transfer` meta (rows already locked). */
    private function executeTransfer(Document $document): Document
    {
        $request = (array) $document->meta['_transfer'];
        $targetWarehouseId = (int) $request['target_warehouse_id'];
        $lineNo = 1;
        foreach ($request['lines'] as $stored) {
            $qty = (string) $stored['qty'];
            if ($this->kits->isKit((int) $stored['item_id'])) {
                $lineNo = $this->transferKit($document, new LineData(
                    (int) $stored['item_id'],
                    (int) $stored['uom_id'],
                    (int) $stored['warehouse_id'],
                    $qty,
                    $stored['storage_location_id'] ?? null,
                    batchId: $stored['batch_id'] ?? null,
                    serialId: null,
                    meta: (array) $stored['meta'],
                ), $qty, $targetWarehouseId, $lineNo);

                continue;
            }
            [$lineNo] = $this->moveItem(
                $document,
                Item::query()->findOrFail($stored['item_id']),
                (int) $stored['uom_id'],
                $qty,
                (int) $stored['warehouse_id'],
                $stored['storage_location_id'] ?? null,
                $targetWarehouseId,
                $stored['target_storage_location_id'] ?? null,
                ['batch_id' => $stored['batch_id'] ?? null, 'batches' => (array) ($stored['batches'] ?? []), 'serial_ids' => (array) ($stored['serial_ids'] ?? [])],
                $lineNo,
            );
        }

        return $this->finish($document);
    }

    /**
     * Move $qty of one item (a plain line or a kit component) as out/in line pairs through PostingEngine::transferSlice():
     * one pair per batch (`batches`) or per serial (`serial_ids`, one per unit), else one pair (optionally `batch_id`).
     *
     * @param array{batch_id: ?int, batches: list<array{batch_id: int, qty: string}>, serial_ids: list<int>} $tracking
     * @param array<string, mixed> $lineMeta merged into every created line's meta
     * @return array{int, string} the next line number and the moved amount
     */
    private function moveItem(Document $document, Item $item, int $uomId, string $qty, int $sourceWarehouseId, ?int $sourceLocationId, int $targetWarehouseId, ?int $targetLocationId, array $tracking, int $lineNo, array $lineMeta = []): array
    {
        if (! $item->is_active || $item->item_type !== 'stock') {
            throw new \DomainException("Item {$item->getKey()}: transfer requires an active stock item.");
        }
        foreach ([[$sourceWarehouseId, $sourceLocationId], [$targetWarehouseId, $targetLocationId]] as [$warehouseId, $locationId]) {
            if (! DB::table('inv_organizations')->where('id', $warehouseId)->where('type', 'warehouse')->where('is_active', true)->exists()) {
                throw new \DomainException('An active warehouse is required.');
            }
            if ($locationId !== null && ! DB::table('inv_storage_locations')->where('id', $locationId)->where('organization_id', $warehouseId)->exists()) {
                throw new \DomainException("Item {$item->getKey()}: storage location {$locationId} does not belong to warehouse {$warehouseId}.");
            }
        }
        // Reservations and locks count as for any outbound movement from the source warehouse.
        if (Decimal::cmp($this->availability->forItem((int) $item->getKey(), $sourceWarehouseId)->availableQty(), $item->toBaseQty($qty, $uomId)) < 0) {
            throw new \DomainException('Insufficient available stock for transfer or reversal.');
        }
        $batchIds = array_values(array_filter([$tracking['batch_id'], ...array_column($tracking['batches'], 'batch_id')], fn($id): bool => $id !== null));
        if (Serial::query()->whereIn('id', $tracking['serial_ids'])->where('item_id', $item->getKey())->count() !== count($tracking['serial_ids'])
            || Batch::query()->whereIn('id', $batchIds)->where('item_id', $item->getKey())->count() !== count(array_unique($batchIds))) {
            throw new \DomainException("Item {$item->getKey()}: unknown serial or batch for this item.");
        }
        $this->engine->lockSerials($tracking['serial_ids']);
        $slices = $tracking['batches'] !== []
            ? array_map(fn(array $batch): array => ['qty' => (string) $batch['qty'], 'batch_id' => (int) $batch['batch_id'], 'serial_id' => null], $tracking['batches'])
            : KitService::componentSlices((int) $item->getKey(), $qty, '0', ['batch_id' => $tracking['batch_id'], 'serial_ids' => $tracking['serial_ids']]);
        $total = '0';
        foreach ($slices as $slice) {
            [$out, $in, $amount] = $this->engine->transferSlice($document, new LineData(
                (int) $item->getKey(),
                $uomId,
                $sourceWarehouseId,
                $slice['qty'],
                $sourceLocationId,
                batchId: $slice['batch_id'],
                serialId: $slice['serial_id'],
            ), $targetWarehouseId, $targetLocationId, $lineNo);
            $lineNo += 2;
            if ($lineMeta !== []) {
                foreach ([$out, $in] as $line) {
                    $line->meta = array_merge($line->meta ?? [], $lineMeta);
                    $line->save();
                }
            }
            $total = Decimal::add($total, $amount);
        }

        return [$lineNo, $total];
    }

    public function reverse(ReversalRequest $request): Document
    {
        $this->guard();
        if (trim($request->reason) === '') {
            throw new \DomainException('Reversal requires a reason.');
        }
        $key = $request->externalId ?? 'reversal:' . $request->documentId;
        $this->validateKey($key);
        $hash = hash('sha256', json_encode([$request->documentId, $request->reason, $key], JSON_THROW_ON_ERROR));
        $itemIds = Document::query()->findOrFail($request->documentId)->lines()
            ->pluck('item_id')->map(fn($id): int => (int) $id)->all();

        return DB::transaction(function () use ($request, $key, $hash, $itemIds): Document {
            $this->lockItems($itemIds);
            $original = Document::query()->lockForUpdate()->findOrFail($request->documentId);
            AccountingCatalog::assertDocumentTenant($original);
            app(StockLockService::class)->lockWarehouses($original->lines()->pluck('warehouse_id')->all());
            $this->engine->lockSerials($original->lines()->pluck('serial_id')->all());
            $existing = Document::query()->where('reversal_of_id', $original->id)->lockForUpdate()->first();
            if ($existing !== null) {
                return $this->retry($existing, $hash);
            }
            if ($original->status !== DocumentStatus::POSTED || $original->posting_completed_at === null
                || $original->reversal_of_id !== null || ! in_array($original->document_type, [
                    'purchase_receipt', 'positive_adjustment', 'goods_issue', 'negative_adjustment', 'scrap', 'warehouse_transfer',
                ], true) || ! empty($original->meta['_reservation_consumptions'])) {
                throw new \DomainException('Document cannot be reversed by the standard stock reversal service.');
            }
            $today = now()->toDateString();
            $this->assertPosting(new DocumentData(
                'reversal',
                (int) $original->organization_id,
                $today,
                [],
                $key,
                'inventory_reversal',
                (string) $original->id,
            ));
            $document = app(DocumentNumbering::class)->create('reversal', (int) $original->organization_id, $today, null, fn(?string $documentNo): Document => Document::create(($documentNo === null ? [] : ['document_no' => $documentNo]) + [
                'document_type' => 'reversal', 'organization_id' => $original->organization_id,
                'source_type' => 'inventory_reversal', 'source_id' => (string) $original->id,
                'external_id' => $key, 'idempotency_hash' => $hash, 'trx_date' => $today,
                'status' => DocumentStatus::DRAFT, 'reversal_of_id' => $original->id,
                'reversal_reason' => $request->reason,
            ]));
            $detail = $original->lines()->orderBy('line_no')->get()->map(fn(DocumentLine $line): array => $line->toArray())->all();
            if ($this->pausedForApproval($document, $detail)) {
                return $document->refresh()->load('lines');
            }

            return $this->executeReversal($document, $original);
        }, 3);
    }

    /** Mirror the original's ledger rows (rows already locked). */
    private function executeReversal(Document $document, Document $original): Document
    {
        $entries = StockLedger::query()->whereIn('document_line_id', $original->lines()->select('id'))->orderBy('id')->get();
        if ($entries->isEmpty()) {
            throw new \DomainException('Document has no stock effects to reverse.');
        }
        $this->assertAveragePoolsUntouched($entries);
        // Validate every original layer before writing any inverse movement.
        foreach ($entries->groupBy('cost_layer_id') as $layerId => $effects) {
            $layer = CostLayer::query()->lockForUpdate()->findOrFail($layerId);
            $delta = Decimal::sum($effects->map(fn(StockLedger $entry): string => $entry->direction === 'in' ? Decimal::sub(0, $entry->qty) : Decimal::of($entry->qty)));
            $result = Decimal::add($layer->remaining_qty, $delta);
            if ($layer->is_negative || Decimal::cmp($result, 0) < 0 || Decimal::cmp($result, $layer->received_qty) > 0
                || CostAdjustment::query()->where('negative_layer_id', $layerId)->orWhere('receipt_layer_id', $layerId)->exists()) {
                throw new \DomainException('Original stock has been consumed or adjusted; reverse dependent movements first.');
            }
            $layer->remaining_qty = $result;
            $layer->save();
        }
        foreach (DocumentLine::query()->where('document_id', $original->id)->orderBy('line_no')->get() as $oldLine) {
            $meta = (array) ($oldLine->meta ?? []);
            if (array_diff(array_keys($meta), ['_kit', '_kit_cost', '_total_cost', '_serial', 'components']) !== []) {
                throw new \DomainException('Reversal of custom line metadata is not supported.');
            }
            if (Item::query()->whereKey($oldLine->item_id)->value('item_type') === 'kit') {
                // The kit parent carries no stock: mirror it; its component lines reverse the movements.
                DocumentLine::create(array_merge($oldLine->only(['line_no', 'item_id', 'uom_id', 'warehouse_id', 'storage_location_id', 'qty', 'qty_bonus', 'meta']), [
                    'document_id' => $document->id,
                ]));

                continue;
            }
            $line = $this->line($document, new LineData(
                (int) $oldLine->item_id,
                (int) $oldLine->uom_id,
                (int) $oldLine->warehouse_id,
                $oldLine->qty,
                $oldLine->storage_location_id,
                $oldLine->qty_bonus ?? 0,
                batchId: $oldLine->batch_id,
                serialId: $oldLine->serial_id,
            ), (int) $oldLine->line_no);
            if ($meta !== []) {
                $line->forceFill(['meta' => $meta])->save();
            }
            $effects = $entries->where('document_line_id', $oldLine->id);
            $this->assertAvailable($line, Decimal::sum($effects->where('direction', 'in')->pluck('qty')));
            foreach ($effects as $entry) {
                $this->entry(
                    $line,
                    $entry->direction === 'in' ? 'out' : 'in',
                    $entry->qty,
                    $entry->unit_cost,
                    (int) $entry->cost_layer_id,
                    $entry->qty_bonus ?? 0,
                    $entry->amount,
                    $entry->costing_method,
                );
            }
        }
        $this->restoreSerials($original);
        $this->workflow->transition($original, DocumentStatus::REVERSED);

        return $this->finish($document);
    }

    /**
     * Post an approved transfer or reversal (called by ResumeApprovedDocument). Locks follow the direct path:
     * items (with kit components), then the documents, warehouses and serials.
     */
    public function resumeApproved(int $documentId): Document
    {
        $document = Document::query()->findOrFail($documentId);
        $original = $document->reversal_of_id === null ? null : Document::query()->findOrFail($document->reversal_of_id);
        $itemIds = $original === null
            ? array_map(fn(array $line): int => (int) $line['item_id'], (array) ($document->meta['_transfer']['lines'] ?? []))
            : $original->lines()->pluck('item_id')->map(fn($id): int => (int) $id)->all();
        $lockIds = $this->kits->lockIds($itemIds);

        return DB::transaction(function () use ($documentId, $itemIds, $lockIds): Document {
            $this->kits->lockItems($itemIds, $lockIds);
            $document = Document::query()->lockForUpdate()->findOrFail($documentId);
            if ($document->posting_completed_at !== null || $document->status === DocumentStatus::POSTED) {
                return $document->load('lines');
            }
            if ($document->status !== DocumentStatus::APPROVED) {
                throw new \DomainException('Only an approved document can resume posting.');
            }
            if ($document->document_type === 'warehouse_transfer') {
                $request = (array) $document->meta['_transfer'];
                app(StockLockService::class)->lockWarehouses([...array_column($request['lines'], 'warehouse_id'), $request['target_warehouse_id']]);

                return $this->executeTransfer($document);
            }
            $original = Document::query()->lockForUpdate()->findOrFail($document->reversal_of_id);
            app(StockLockService::class)->lockWarehouses($original->lines()->pluck('warehouse_id')->all());
            $this->engine->lockSerials($original->lines()->pluck('serial_id')->all());
            if ($original->status !== DocumentStatus::POSTED) {
                throw new \DomainException('The original document is no longer posted.');
            }

            return $this->executeReversal($document, $original);
        }, 3);
    }

    /**
     * Detach a cancelled reversal from its original: the unique reversal_of_id then covers only active
     * (pending or posted) reversals, and the idempotency key is free for a new request. The link stays in
     * source_id and in the `_cancelled_reversal` meta.
     */
    public static function releaseCancelledReversal(Document $document): void
    {
        $document->forceFill([
            'meta' => array_merge((array) ($document->meta ?? []), ['_cancelled_reversal' => [
                'reversal_of_id' => $document->reversal_of_id, 'external_id' => $document->external_id,
            ]]),
            'reversal_of_id' => null,
            'external_id' => null,
        ])->save();
    }

    /**
     * Ask the approval bridge (module = document type) once the document is SUBMITTED. Only a configured
     * workflow pauses it; an installed approval package without a workflow for the type lets it post.
     *
     * @param list<array<string, mixed>> $detail
     */
    private function pausedForApproval(Document $document, array $detail): bool
    {
        $this->workflow->transition($document, DocumentStatus::SUBMITTED);
        $paused = $this->approval->checkAndSubmitIfRequired($document, new ApprovalContext(
            action: 'create',
            data: $document->only(['id', 'document_type', 'organization_id', 'source_type', 'source_id', 'reversal_of_id', 'reversal_reason'])
                + ['document_id' => $document->getKey(), 'trx_date' => $document->trx_date?->toDateString()],
            detailData: $detail,
            tenantId: $this->tenants->resolve(null),
        ));
        if (! $paused) {
            return false;
        }
        $document->refresh();
        if ($document->status === DocumentStatus::SUBMITTED) {
            $this->workflow->transition($document, DocumentStatus::WAITING_APPROVAL);
        }

        return true;
    }

    /** Undo the serial moves of $original in reverse line order (rows already locked), refusing if a serial moved since. */
    private function restoreSerials(Document $original): void
    {
        $lines = DocumentLine::query()->where('document_id', $original->id)->whereNotNull('serial_id')->orderByDesc('line_no')->get();
        foreach ($lines as $line) {
            $state = $line->meta['_serial'] ?? null;
            if (! is_array($state)) {
                continue;
            }
            $serial = Serial::query()->findOrFail($line->serial_id);
            $current = $serial->only(['status', 'warehouse_id', 'storage_location_id']);
            if (array_map('strval', $current) != array_map('strval', (array) $state['after'])) {
                throw new \DomainException("Serial {$serial->serial_no} has moved since this document; reverse dependent movements first.");
            }
            $serial->forceFill((array) $state['before'])->save();
        }
    }

    /**
     * Average methods value every movement at the pool average, so re-posting an original amount after a
     * later movement re-averaged the pool would misstate it (e.g. quantity 0 with a negative value).
     * Such documents must be corrected by a new adjustment instead; FIFO/FEFO layers restore exactly.
     * The method is the one recorded on the original ledger rows (not the item's current method). Rows
     * from before 3.1.0 have none: they count as average unless every pool row since then carries its
     * cost layer's unit cost, i.e. the pool was costed like FIFO.
     *
     * @param \Illuminate\Support\Collection<int, StockLedger> $entries
     */
    private function assertAveragePoolsUntouched(\Illuminate\Support\Collection $entries): void
    {
        $rack = config('inventory.costing.scope') === 'rack';
        foreach ($entries->groupBy(fn(StockLedger $entry): string => $entry->item_id . ':' . ($rack ? $entry->storage_location_id : $entry->warehouse_id)) as $pool) {
            $first = $pool->first();
            $methods = $pool->pluck('costing_method')->unique();
            if ($methods->every(fn(?string $method): bool => $method !== null && ! in_array($method, ['moving_average', 'weighted_average'], true))) {
                continue;
            }
            $poolRows = fn() => StockLedger::query()->where('inv_stock_ledgers.item_id', $first->item_id)
                ->when($rack, fn($query) => $query->where('inv_stock_ledgers.storage_location_id', $first->storage_location_id), fn($query) => $query->where('inv_stock_ledgers.warehouse_id', $first->warehouse_id));
            if (! $poolRows()->where('inv_stock_ledgers.id', '>', $pool->max('id'))->exists()) {
                continue;
            }
            $legacyFifo = $methods->every(fn(?string $method): bool => $method === null || ! in_array($method, ['moving_average', 'weighted_average'], true))
                && ! $poolRows()->where('inv_stock_ledgers.id', '>=', $pool->min('id'))
                    ->join('inv_cost_layers', 'inv_cost_layers.id', '=', 'inv_stock_ledgers.cost_layer_id')
                    ->whereRaw('ABS(inv_stock_ledgers.unit_cost - inv_cost_layers.unit_cost) > 0.000001')->exists();
            if (! $legacyFifo) {
                throw new \DomainException('Average-costed stock has moved since this document; post a correcting adjustment instead of a reversal.');
            }
        }
    }

    /**
     * Expand a kit transfer line: a non-stocked parent line at the source, then an out/in pair per component line
     * (component qty = kit base qty x qty per kit, rounded once), each in-line receiving exactly the out amount.
     *
     * @return int the next line number
     */
    private function transferKit(Document $document, LineData $input, string $kitQty, int $targetWarehouseId, int $lineNo): int
    {
        $kit = Item::query()->findOrFail($input->itemId);
        if (! $kit->is_active || $input->storageLocationId !== null || $input->batchId !== null || $input->serialId !== null) {
            throw new \DomainException('A kit transfer line needs an active kit at warehouse level, without batch or serial on the kit line.');
        }
        $kitBaseQty = $kit->toBaseQty($kitQty, $input->uomId);
        $components = $this->kits->components((int) $kit->getKey());
        $tracking = $this->kits->componentTracking((int) $kit->getKey(), $input->meta, $components, 'transfer');
        $parent = DocumentLine::create([
            'document_id' => $document->id, 'line_no' => $lineNo, 'item_id' => $input->itemId, 'uom_id' => $input->uomId,
            'warehouse_id' => $input->warehouseId, 'qty' => $kitQty, 'qty_bonus' => 0, 'meta' => $input->meta === [] ? null : $input->meta,
        ]);
        $kitMeta = ['parent_line_no' => $lineNo++, 'kit_item_id' => (int) $kit->getKey()];
        $total = '0';
        foreach ($components as $component) {
            $item = $component['item'];
            $options = $tracking[(int) $item->getKey()] ?? null;
            [$lineNo, $amount] = $this->moveItem(
                $document,
                $item,
                (int) $item->base_uom_id,
                $this->kits->componentQty($component['per_kit'], $kitBaseQty),
                $input->warehouseId,
                $options['source_location_id'] ?? null,
                $targetWarehouseId,
                $options['target_location_id'] ?? null,
                ['batch_id' => $options['batch_id'] ?? null, 'batches' => [], 'serial_ids' => $options['serial_ids'] ?? []],
                $lineNo,
                ['_kit' => $kitMeta + ['qty_per_kit' => $component['per_kit']]],
            );
            $total = Decimal::add($total, $amount);
        }
        $parent->meta = array_merge($parent->meta ?? [], ['_kit_cost' => $total]);
        $parent->save();

        return $lineNo;
    }

    private function guard(): void
    {
        if (! config('inventory.policies.posting.enabled', true)) {
            throw new \DomainException('Standard transfer/reversal requires enabled posting.');
        }
    }

    private function assertPosting(DocumentData $data): void
    {
        if (! $this->postingPolicy->evaluate('posting', $data)) {
            throw new \DomainException('Inventory posting is disabled by policy.');
        }
    }

    /** @param list<int> $ids */
    private function lockItems(array $ids): void
    {
        Item::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
    }

    private function validateKey(string $key): void
    {
        if (trim($key) === '' || strlen($key) > 128) {
            throw new \DomainException('An idempotency key of at most 128 bytes is required.');
        }
    }

    private function retry(Document $document, string $hash): Document
    {
        if (! hash_equals((string) $document->idempotency_hash, $hash)
            || config('inventory.idempotency.mode') !== 'return_existing') {
            throw new \DomainException('Duplicate operation or idempotency key has a different payload.');
        }

        return $document->load('lines');
    }

    /** A reversal line mirrors an already-validated original line (any costing method, UOM, location or tracking). */
    private function line(Document $document, LineData $data, int $number): DocumentLine
    {
        if (Item::query()->whereKey($data->itemId)->value('item_type') !== 'stock') {
            throw new \DomainException('Only stock lines can be reversed.');
        }
        if (! DB::table('inv_organizations')->where('id', $data->warehouseId)->where('type', 'warehouse')->where('is_active', true)->exists()) {
            throw new \DomainException('An active warehouse is required.');
        }
        if (CostLayer::query()->where('item_id', $data->itemId)->where('scope_type', 'warehouse')
            ->where('scope_id', $data->warehouseId)->where('remaining_qty', '<', 0)->exists()) {
            throw new \DomainException('Settle negative cost layers before transfer or reversal.');
        }
        $line = new DocumentLine([
            'document_id' => $document->id, 'line_no' => $number, 'item_id' => $data->itemId,
            'uom_id' => $data->uomId, 'warehouse_id' => $data->warehouseId,
            'qty' => Decimal::of($data->qty), 'qty_bonus' => Decimal::of($data->qtyBonus), 'storage_location_id' => $data->storageLocationId,
            'batch_id' => $data->batchId, 'serial_id' => $data->serialId,
        ]);
        if ($this->policies->resolve($line) !== null) {
            throw new \DomainException('Custom movement policies are not supported by standard transfer/reversal.');
        }
        $line->save();

        return $line;
    }

    /** A six-decimal string, or null when the input is not a number or has more than six decimals. */
    private function sixDecimals(int|float|string $value): ?string
    {
        try {
            $decimal = Decimal::of($value);
        } catch (\DomainException) {
            return null;
        }

        return Decimal::cmp($decimal, $value) === 0 ? $decimal : null;
    }

    private function assertAvailable(DocumentLine $line, string $qty): void
    {
        if (Decimal::cmp($qty, 0) > 0
            && Decimal::cmp($this->availability->forItem((int) $line->item_id, (int) $line->warehouse_id)->availableQty(), $qty) < 0) {
            throw new \DomainException('Insufficient available stock for transfer or reversal.');
        }
    }

    private function entry(DocumentLine $line, string $direction, int|float|string $qty, int|float|string $cost, int $layerId, int|float|string $bonus = 0, int|float|string|null $amount = null, ?string $method = null): void
    {
        $qty = Decimal::of($qty);
        // Per slice: earlier slices are already in the ledger, so this equals checking the line total.
        app(StockLockService::class)->assertMovementAllowed(
            $line,
            $direction,
            (string) Document::query()->whereKey($line->document_id)->value('document_type'),
            $qty,
        );
        app(\ESolution\Inventory\Contracts\LedgerRepository::class)->append([
            'document_line_id' => $line->id, 'item_id' => $line->item_id, 'warehouse_id' => $line->warehouse_id,
            'storage_location_id' => $line->storage_location_id, 'direction' => $direction, 'qty' => $qty, 'qty_bonus' => Decimal::of($bonus), 'unit_cost' => Decimal::of($cost),
            'amount' => $amount === null ? Decimal::mul($qty, $cost) : Decimal::of($amount), 'cost_layer_id' => $layerId, 'costing_method' => $method,
        ]);
    }

    private function finish(Document $document): Document
    {
        foreach ($document->lines()->whereIn('item_id', Item::query()->select('id')->where('item_type', 'stock'))->get() as $line) {
            $this->cards->refresh($line);
        }
        $this->workflow->transition($document, DocumentStatus::POSTED);
        $document->forceFill(['posted_at' => now(), 'posting_started_at' => now(), 'posting_completed_at' => now(),
            'posting_marker' => 'document:' . $document->id])->save();
        // Validated in this transaction; the journal itself posts after commit and retries via inventory:accounting:sync.
        $accounting = $this->engine->validatedAccounting($document);
        DocumentPosted::dispatchAfterCommit($document->load('lines'));
        $this->engine->queueAccounting($document, $accounting);

        return $document;
    }
}
