<?php

namespace ESolution\Inventory\Services;

use ESolution\Inventory\Bridges\Support\TenantResolver;
use ESolution\Inventory\Contracts\AccountingBridge;
use ESolution\Inventory\Contracts\ApprovalBridge;
use ESolution\Inventory\Contracts\DocumentTypeRegistry;
use ESolution\Inventory\Contracts\LedgerRepository;
use ESolution\Inventory\Contracts\MovementPolicyRegistry;
use ESolution\Inventory\Contracts\OwnershipNeutralMovementPolicy;
use ESolution\Inventory\Contracts\ValidatesAccountingPosting;
use ESolution\Inventory\Drivers\Costing\MovingAverageDriver;
use ESolution\Inventory\Drivers\Costing\WeightedAverageDriver;
use ESolution\Inventory\DTO\AccountingPostingData;
use ESolution\Inventory\DTO\ApprovalContext;
use ESolution\Inventory\DTO\DocumentData;
use ESolution\Inventory\DTO\LineData;
use ESolution\Inventory\DTO\ReservationConsumptionData;
use ESolution\Inventory\Enums\DocumentStatus;
use ESolution\Inventory\Events\AccountingSyncFailed;
use ESolution\Inventory\Events\DocumentPosted;
use ESolution\Inventory\Models\Batch;
use ESolution\Inventory\Models\CostAdjustment;
use ESolution\Inventory\Models\CostLayer;
use ESolution\Inventory\Models\Document;
use ESolution\Inventory\Models\DocumentLine;
use ESolution\Inventory\Models\Item;
use ESolution\Inventory\Models\Reservation;
use ESolution\Inventory\Models\Serial;
use ESolution\Inventory\Models\StockLedger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class PostingEngine
{
    public function __construct(
        private readonly DocumentTypeRegistry $documentTypes,
        private readonly WorkflowEngine $workflow,
        private readonly PolicyEngine $policies,
        private readonly ConfigurationDepthResolver $depth,
        private readonly StockCardManager $stockCards,
        private readonly AccountingBridge $accounting,
        private readonly ApprovalBridge $approval,
        private readonly TenantResolver $tenants,
        private readonly ReservationService $reservations,
        private readonly MovementPolicyRegistry $movementPolicies,
        private readonly TrackingPolicy $tracking,
        private readonly CostingMethodResolver $costingMethods,
        private readonly StockLockService $locks,
        private readonly LedgerRepository $ledger,
        private readonly KitService $kits,
    ) {}

    public function post(DocumentData $data): Document
    {
        $hash = $this->payloadHash($data);
        $itemIds = array_map(fn(LineData $line): int => $line->itemId, $data->lines);
        $lockIds = $this->kits->lockIds($itemIds);

        return DB::transaction(function () use ($data, $hash, $itemIds, $lockIds): Document {
            // Kit components lock with the line items in one id order; the locking read must come first.
            $this->kits->lockItems($itemIds, $lockIds);
            $existing = $this->findIdempotentDocument($data);
            if ($existing !== null) {
                if (! hash_equals((string) $existing->idempotency_hash, $hash)) {
                    throw new \DomainException('Idempotency key was already used with a different payload.');
                }

                if (config('inventory.idempotency.mode', 'return_existing') !== 'return_existing') {
                    throw new \DomainException('Duplicate document submission is not allowed.');
                }

                return $existing->load('lines');
            }

            if (! $this->policies->evaluate('posting', $data)) {
                throw new \DomainException('Inventory posting is disabled by policy.');
            }

            $definition = $this->documentTypes->get($data->type);
            $this->validateReservationConsumptions($data, $definition->direction);
            $meta = $data->meta;
            $meta['_accounting_context'] = [
                'additional_journal_lines' => $data->additionalJournalLines,
                'service_code' => $data->accountingServiceCode,
                'tenant_identity' => $data->tenantIdentity,
            ];
            $meta['_approval_context'] = [
                'action' => $data->approvalAction,
                'data' => $data->approvalData,
                'metadata' => $data->approvalMetadata,
                'tenant_identity' => $data->tenantIdentity,
            ];
            $meta['_reservation_consumptions'] = array_map(
                static fn(ReservationConsumptionData $consumption): array => get_object_vars($consumption),
                $data->reservationConsumptions,
            );
            $document = Document::create([
                'document_type' => $data->type,
                'organization_id' => $data->organizationId,
                'external_id' => $data->externalId,
                'idempotency_hash' => $hash,
                'party_type' => $data->partyType,
                'party_id' => $data->partyId,
                'source_type' => $data->sourceType,
                'source_id' => $data->sourceId,
                'trx_date' => $data->trxDate,
                'status' => DocumentStatus::DRAFT,
                'meta' => $meta,
            ]);

            if (in_array($data->type, ['stock_count', 'stock_opname'], true)) {
                $keys = [];
                foreach ($data->lines as $input) {
                    $key = $input->itemId . ':' . $input->warehouseId . ':' . ($input->storageLocationId ?? 'all');
                    if (isset($keys[$key])) {
                        throw new \DomainException('Stock count has duplicate item/location lines.');
                    }
                    $keys[$key] = true;
                    foreach ($data->lines as $other) {
                        if ($other !== $input && $other->itemId === $input->itemId && $other->warehouseId === $input->warehouseId
                            && $other->storageLocationId !== $input->storageLocationId
                            && ($other->storageLocationId === null || $input->storageLocationId === null)) {
                            throw new \DomainException('Stock count cannot mix warehouse totals and rack counts for one item.');
                        }
                    }
                }
            }
            $lines = [];
            foreach ($data->lines as $index => $lineData) {
                $lines[] = $this->createAndValidateLine($document, $lineData, $index + 1, $definition->direction);
            }
            $this->expandKits($document, $lines, count($lines) + 1, $definition->direction);

            if ($document->lines()->count() === 0) {
                throw new \DomainException('An inventory document must contain at least one line.');
            }

            $this->workflow->transition($document, DocumentStatus::SUBMITTED);

            $approvalData = array_merge([
                'document_id' => $document->getKey(),
                'document_type' => $document->document_type,
                'organization_id' => $document->organization_id,
                'trx_date' => $document->trx_date?->toDateString(),
                'party_type' => $document->party_type,
                'party_id' => $document->party_id,
                'source_type' => $document->source_type,
                'source_id' => $document->source_id,
            ], $data->approvalData);
            $detailData = DocumentLine::query()
                ->where('document_id', $document->getKey())
                ->orderBy('line_no')
                ->get()
                ->map(fn(DocumentLine $line): array => $line->toArray())
                ->all();
            $paused = $this->approval->checkAndSubmitIfRequired($document, new ApprovalContext(
                action: $data->approvalAction,
                data: $approvalData,
                detailData: $detailData,
                metadata: $data->approvalMetadata,
                tenantId: $this->tenants->resolve($data->tenantIdentity),
            ));
            if ($paused) {
                $document->refresh();
                if ($document->posting_completed_at !== null || $document->status === DocumentStatus::POSTED) {
                    return $document->load('lines');
                }
                if ($document->status === DocumentStatus::WAITING_APPROVAL) {
                    return $document->load('lines');
                }
                $this->workflow->transition($document, DocumentStatus::WAITING_APPROVAL);

                return $document->refresh()->load('lines');
            }

            $this->completePosting($document, $definition->direction, $definition->costing);

            return $document->refresh()->load('lines');
        }, 3);
    }

    public function resumeApproved(int $documentId): Document
    {
        return DB::transaction(function () use ($documentId): Document {
            $document = Document::query()->lockForUpdate()->findOrFail($documentId);

            if ($document->posting_completed_at !== null || $document->status === DocumentStatus::POSTED) {
                return $document->load('lines');
            }

            if ($document->status !== DocumentStatus::APPROVED) {
                throw new \DomainException('Only an approved document can resume posting.');
            }

            $definition = $this->documentTypes->get($document->document_type);
            $this->completePosting($document, $definition->direction, $definition->costing);

            return $document->refresh()->load('lines');
        }, 3);
    }

    private function completePosting(Document $document, string $direction, bool $costing): void
    {
        $document = Document::query()->lockForUpdate()->findOrFail($document->getKey());
        if ($document->posting_completed_at !== null) {
            return;
        }

        $guard = $this->documentTypes->get($document->document_type)->beforePosting;
        if ($guard !== null) {
            $guard($document);
        }

        $document->forceFill([
            'posting_started_at' => now(),
            'posting_marker' => 'document:' . $document->getKey(),
        ])->save();

        $stockLines = [];
        // Serialize stock mutations with transfers/reversals, including empty scopes.
        Item::query()->whereIn('id', $document->lines()->select('item_id'))
            ->orderBy('id')->lockForUpdate()->get();
        $this->locks->lockWarehouses(DocumentLine::query()->where('document_id', $document->getKey())->pluck('warehouse_id')->all());
        $hasOwnershipNeutralReceipt = false;
        $hasOwnedReceipt = false;
        foreach (DocumentLine::query()->where('document_id', $document->getKey())->orderBy('line_no')->get() as $line) {
            $movementPolicy = $this->movementPolicies->resolve($line);
            $lineDirection = $direction;
            if (in_array($document->document_type, ['stock_count', 'stock_opname'], true)) {
                if ($movementPolicy !== null) {
                    throw new \DomainException('Stock count does not support custom movement policies.');
                }
                $lineDirection = $this->prepareStockCount($line);
            }
            $movementPolicy?->validate($line, $lineDirection);
            $lineItem = Item::query()->findOrFail($line->item_id);
            if ($lineItem->item_type !== 'stock' || $lineDirection === 'none') {
                continue;
            }
            $this->locks->assertMovementAllowed(
                $line,
                $lineDirection,
                (string) $document->document_type,
                $lineItem->toBaseQty((float) $line->qty + (float) $line->qty_bonus, (int) $line->uom_id),
            );
            if ($lineDirection === 'in') {
                $movementPolicy instanceof OwnershipNeutralMovementPolicy
                    ? $hasOwnershipNeutralReceipt = true
                    : $hasOwnedReceipt = true;
            }

            $lineDirection === 'in'
                ? $this->receive($line, $costing)
                : $this->issue($line, $costing);

            $stockLines[] = $line;
        }

        $this->consumeLinkedReservations($document);

        if ($hasOwnershipNeutralReceipt && $hasOwnedReceipt) {
            throw new \DomainException('One receipt cannot mix owned and ownership-neutral stock lines.');
        }

        foreach ($stockLines as $line) {
            $this->stockCards->refresh($line);
        }
        $this->recordKitCosts($document);

        $meta = $document->meta ?? [];
        $meta['_accounting_context']['skip'] = $hasOwnershipNeutralReceipt;
        $this->workflow->transition($document, DocumentStatus::POSTED);
        $document->forceFill([
            'meta' => $meta,
            'posted_at' => now(),
            'posting_completed_at' => now(),
        ])->save();

        $accountingData = $this->accountingData($document);
        if ($accountingData !== null) {
            // Validate mappings inside the transaction so bad configuration still rolls the posting back.
            if ($this->accounting instanceof ValidatesAccountingPosting) {
                $this->accounting->validate($document, $accountingData);
            }
        }

        DocumentPosted::dispatchAfterCommit($document->refresh()->load('lines'));
        // The journal may live on another connection: post it only once inventory has committed,
        // so a deadlock retry or rollback can never leave an orphan or duplicate journal.
        // A failure is recorded on the document (not thrown) so other after-commit callbacks still run.
        $document->getConnection()->afterCommit(function () use ($document, $accountingData): void {
            try {
                $this->postAccounting($document, $accountingData);
            } catch (\Throwable $exception) {
                Log::error('Inventory accounting journal failed; retry with inventory:accounting:sync.', [
                    'document_id' => $document->getKey(),
                    'exception' => $exception::class,
                    'message' => $exception->getMessage(),
                ]);
                event(new AccountingSyncFailed($document, $exception));
            }
        });
    }

    /** Post (or find) the journal and record the outcome on the document; rethrows after recording a failure. */
    private function postAccounting(Document $document, ?AccountingPostingData $data): ?string
    {
        $documents = Document::query()->whereKey($document->getKey());
        try {
            $journalId = $data === null ? null : $this->accounting->post($document, $data);
        } catch (\Throwable $exception) {
            $documents->toBase()->update(['accounting_error' => mb_substr($exception->getMessage(), 0, 2000)]);

            throw $exception;
        }
        $documents->toBase()->update([
            'accounting_journal_id' => $journalId,
            'accounting_synced_at' => now(),
            'accounting_error' => null,
        ]);

        return $journalId;
    }

    /**
     * Re-send the journal of a posted document, e.g. after the accounting call failed post-commit.
     * Idempotent: the bridge returns the existing journal for the same (source_type, source_id).
     * Must run outside a transaction: under REPEATABLE READ an older snapshot could miss a journal
     * another worker just created.
     */
    public function syncAccounting(int $documentId): ?string
    {
        $document = Document::query()->findOrFail($documentId);
        if ($document->getConnection()->transactionLevel() > 0) {
            throw new \LogicException('syncAccounting must be called outside a database transaction.');
        }
        if ($document->posting_completed_at === null) {
            throw new \DomainException('Only a posted document can be sent to accounting.');
        }

        return $this->postAccounting($document, $this->accountingData($document));
    }

    private function accountingData(Document $document): ?AccountingPostingData
    {
        $context = (array) ($document->meta['_accounting_context'] ?? []);
        if ((bool) ($context['skip'] ?? false)) {
            return null;
        }

        return new AccountingPostingData(
            totalCost: (float) StockLedger::query()
                ->whereIn('document_line_id', $document->lines()->select('id'))
                ->sum('amount'),
            direction: $this->documentTypes->get($document->document_type)->direction,
            additionalJournalLines: (array) ($context['additional_journal_lines'] ?? []),
            serviceCode: isset($context['service_code']) ? (string) $context['service_code'] : null,
            tenantIdentity: $context['tenant_identity'] ?? null,
        );
    }

    private function createAndValidateLine(
        Document $document,
        LineData $data,
        int $lineNo,
        string $direction,
    ): DocumentLine {
        $isCount = in_array($document->document_type, ['stock_count', 'stock_opname'], true);
        if (! is_finite($data->qty) || ! is_finite($data->qtyBonus)
            || ($isCount ? $data->qty < 0 : $data->qty <= 0) || $data->qtyBonus < 0) {
            throw new \DomainException("Line {$lineNo}: quantity must be positive and bonus cannot be negative.");
        }

        $item = Item::query()->findOrFail($data->itemId);
        if (! $item->is_active) {
            throw new \DomainException("Line {$lineNo}: item is inactive.");
        }

        if ($isCount && ($item->item_type !== 'stock' || $item->trackingPolicy() !== []
            || $data->batchId !== null || $data->serialId !== null || $data->qtyBonus !== 0.0
            || (int) $item->base_uom_id !== $data->uomId || $data->transactionPrice !== null)) {
            throw new \DomainException('Stock count requires untracked stock in base UOM without bonus or transaction pricing.');
        }
        $meta = $data->meta;
        if (isset($meta['_inventory_pricing']) || isset($meta['_stock_count']) || isset($meta['_kit']) || isset($meta['_kit_cost'])) {
            throw new \DomainException('Reserved inventory metadata cannot be supplied by callers.');
        }
        $unitCost = $data->unitCost;
        if (! is_finite($data->discountPerUnit) || $data->discountPerUnit < 0
            || ($data->transactionPrice === null && $data->discountPerUnit !== 0.0)) {
            throw new \DomainException('Discount requires a transaction price and must be non-negative.');
        }
        if ($data->transactionPrice !== null) {
            if (! is_finite($data->transactionPrice) || $data->transactionPrice < $data->discountPerUnit) {
                throw new \DomainException('Transaction price must be finite and cover the discount.');
            }
            $net = round($data->transactionPrice - $data->discountPerUnit, 6);
            if (in_array($document->document_type, ['purchase', 'purchase_receipt'], true)) {
                if ($unitCost !== null && abs($unitCost - $net) > 0.000001) {
                    throw new \DomainException('Purchase unit cost must equal price less discount.');
                }
                $unitCost = $net;
            }
            $meta['_inventory_pricing'] = ['price' => $data->transactionPrice, 'discount' => $data->discountPerUnit, 'net' => $net];
        }
        if ($unitCost !== null && (! is_finite($unitCost) || $unitCost < 0)) {
            throw new \DomainException('Unit cost must be finite and non-negative.');
        }
        if ($item->item_type === 'kit') {
            if ($direction === 'in' && ! (bool) config('inventory.kits.explode_on_receipt', false)) {
                throw new \DomainException("Line {$lineNo}: receiving a kit is disabled; receive its components or enable inventory.kits.explode_on_receipt.");
            }
            if ($data->batchId !== null || $data->serialId !== null) {
                throw new \DomainException("Line {$lineNo}: a kit line cannot carry a batch or serial.");
            }
        }
        if ($direction === 'in' && in_array($item->item_type, ['stock', 'kit'], true) && ($unitCost === null || $unitCost < 0)) {
            throw new \DomainException("Line {$lineNo}: inbound stock requires a non-negative unit cost.");
        }

        if (in_array($item->item_type, ['stock', 'kit'], true)) {
            $item->baseUnitsPer($data->uomId);
        }
        if ($data->uomId !== (int) $item->base_uom_id
            && ($item->trackingPolicy() !== [] || $data->batchId !== null || $data->serialId !== null)) {
            throw new \DomainException("Line {$lineNo}: batch- or serial-tracked lines must use the item's base UOM.");
        }

        $batch = $data->batchId === null ? null : Batch::query()->findOrFail($data->batchId);
        if ($batch !== null && (int) $batch->item_id !== $data->itemId) {
            throw new \DomainException("Line {$lineNo}: batch belongs to a different item.");
        }
        $this->tracking->validateLine($item, $batch, $direction, $data, $document->trx_date);

        $serial = $data->serialId === null ? null : Serial::query()->findOrFail($data->serialId);
        if ($serial !== null) {
            if ((int) $serial->item_id !== $data->itemId) {
                throw new \DomainException("Line {$lineNo}: serial belongs to a different item.");
            }
            if (($data->qty + $data->qtyBonus) !== 1.0) {
                throw new \DomainException("Line {$lineNo}: a serialized line must represent exactly one unit.");
            }
            if ($direction === 'out' && ($serial->status !== 'in_stock'
                || (int) $serial->warehouse_id !== $data->warehouseId
                || ($serial->storage_location_id !== null && (int) $serial->storage_location_id !== $data->storageLocationId))) {
                throw new \DomainException("Line {$lineNo}: serial is unavailable at the requested location.");
            }
        }

        $line = new DocumentLine([
            'line_no' => $lineNo,
            'item_id' => $data->itemId,
            'uom_id' => $data->uomId,
            'warehouse_id' => $data->warehouseId,
            'storage_location_id' => $data->storageLocationId,
            'qty' => $data->qty,
            'qty_bonus' => $data->qtyBonus,
            'unit_cost' => $unitCost,
            'batch_id' => $data->batchId,
            'serial_id' => $data->serialId,
            'meta' => $meta,
        ]);
        $line->document()->associate($document);
        $line->save();

        return $line;
    }

    private function validateReservationConsumptions(DocumentData $data, string $direction): void
    {
        if ($data->reservationConsumptions === []) {
            return;
        }
        if ($direction !== 'out') {
            throw new \DomainException('Reservation consumption can only be linked to an outbound document.');
        }
        if ($data->sourceId === null || $data->sourceId === '') {
            throw new \DomainException('A reservation fulfillment requires the document source reference.');
        }

        $keys = [];
        foreach ($data->reservationConsumptions as $consumption) {
            if (! $consumption instanceof ReservationConsumptionData) {
                throw new \InvalidArgumentException('Reservation consumptions must use ReservationConsumptionData.');
            }
            if ($consumption->lineNo < 1 || ! isset($data->lines[$consumption->lineNo - 1])) {
                throw new \DomainException('Reservation fulfillment references an unknown document line.');
            }
            if ($consumption->qty <= 0 || $consumption->idempotencyKey === '' || strlen($consumption->idempotencyKey) > 128) {
                throw new \DomainException('Reservation fulfillment requires a positive quantity and a valid idempotency key.');
            }

            $scopedKey = $consumption->reservationId . ':' . $consumption->idempotencyKey;
            if (isset($keys[$scopedKey])) {
                throw new \DomainException('A reservation fulfillment key may only appear once in a document payload.');
            }
            $keys[$scopedKey] = true;
        }
    }

    private function consumeLinkedReservations(Document $document): void
    {
        foreach ((array) ($document->meta['_reservation_consumptions'] ?? []) as $consumption) {
            $line = DocumentLine::query()->where('document_id', $document->getKey())
                ->where('line_no', (int) ($consumption['lineNo'] ?? 0))
                ->firstOrFail();
            if ($this->kits->isKit((int) $line->item_id)) {
                // A kit reservation is held on its components: consume against the matching component line.
                $itemId = (int) Reservation::query()->whereKey((int) ($consumption['reservationId'] ?? 0))->value('item_id');
                $parentLineNo = (int) $line->line_no;
                $line = DocumentLine::query()->where('document_id', $document->getKey())->where('item_id', $itemId)->get()
                    ->first(fn(DocumentLine $component): bool => (int) ($component->meta['_kit']['parent_line_no'] ?? 0) === $parentLineNo)
                    ?? throw new \DomainException('Reservation item is not a component of the referenced kit line.');
            }
            $this->reservations->consume(
                (int) ($consumption['reservationId'] ?? 0),
                (float) ($consumption['qty'] ?? 0),
                (string) ($consumption['idempotencyKey'] ?? ''),
                (int) $line->getKey(),
            );
        }
    }

    /**
     * Append one component line per kit line: component base qty = kit base qty x qty per kit.
     * The kit parent line stays non-stocked (no ledger, no Stock Card); components post with their own costing.
     *
     * @param list<DocumentLine> $lines
     */
    private function expandKits(Document $document, array $lines, int $nextLineNo, string $direction): void
    {
        foreach ($lines as $parent) {
            if (! $this->kits->isKit((int) $parent->item_id)) {
                continue;
            }
            $kit = Item::query()->findOrFail($parent->item_id);
            $kitQty = $kit->toBaseQty((float) $parent->qty, (int) $parent->uom_id);
            $kitBonus = $kit->toBaseQty((float) $parent->qty_bonus, (int) $parent->uom_id);
            $components = $this->kits->components((int) $kit->getKey());
            // Receipt cost (paid quantity only) is split by cost share, default equal per component line.
            $shares = $direction === 'in'
                ? KitService::splitCost(bcmul(KitService::decimal((float) $parent->qty), KitService::decimal((float) $parent->unit_cost), 6), $components)
                : [];
            foreach ($components as $index => $component) {
                $paidQty = $this->kits->componentQty($component['per_kit'], $kitQty);
                // shortcut: the ledger stores qty x unit cost at 6 dp, so a share not divisible by qty may drift by < qty x 0.0000005.
                $unitCost = $direction === 'in' && $paidQty > 0
                    ? (float) KitService::roundHalfUp(bcdiv($shares[$index], KitService::decimal($paidQty), 12))
                    : null;
                $line = $this->createAndValidateLine($document, new LineData(
                    (int) $component['item']->getKey(),
                    (int) $component['item']->base_uom_id,
                    (int) $parent->warehouse_id,
                    $paidQty,
                    $parent->storage_location_id === null ? null : (int) $parent->storage_location_id,
                    $this->kits->componentQty($component['per_kit'], $kitBonus),
                    $unitCost,
                ), $nextLineNo++, $direction);
                $line->meta = array_merge($line->meta ?? [], ['_kit' => [
                    'parent_line_no' => (int) $parent->line_no,
                    'kit_item_id' => (int) $kit->getKey(),
                    'qty_per_kit' => $component['per_kit'],
                ]]);
                $line->save();
            }
        }
    }

    /** Kit cost = sum of its component ledger amounts, recorded on the kit line for reporting. */
    private function recordKitCosts(Document $document): void
    {
        $lines = DocumentLine::query()->where('document_id', $document->getKey())->orderBy('line_no')->get();
        foreach ($lines as $parent) {
            $componentIds = $lines->filter(fn(DocumentLine $line): bool => (int) ($line->meta['_kit']['parent_line_no'] ?? 0) === (int) $parent->line_no)
                ->map(fn(DocumentLine $line): int => (int) $line->getKey())->values()->all();
            if ($componentIds === []) {
                continue;
            }
            $cost = '0';
            foreach (StockLedger::query()->whereIn('document_line_id', $componentIds)->pluck('amount') as $amount) {
                $cost = bcadd($cost, KitService::decimal((float) $amount), 6);
            }
            $parent->meta = array_merge($parent->meta ?? [], ['_kit_cost' => $cost]);
            $parent->save();
        }
    }

    private function costingMethod(DocumentLine $line): string
    {
        return $this->costingMethods->resolve(
            Item::query()->findOrFail($line->item_id),
            $line->storage_location_id === null ? null : (int) $line->storage_location_id,
        );
    }

    /** Average methods value issues from the scope pool; layers then only track quantity. */
    private function usesAverageCost(DocumentLine $line): bool
    {
        return in_array($this->costingMethod($line), ['moving_average', 'weighted_average'], true);
    }

    /**
     * Weighted Average unit cost per `inventory.costing.weighted_average.basis`:
     * `period` = (opening balance before the period + receipts in the period up to the document date, excluding
     * reversals and reversed documents)
     * over the same quantities, period = the organization's inventory calendar row, else the calendar month;
     * `batch` = weighted average of the open cost layers being consumed.
     *
     * @param list<array{id: int, qty: float, unit_cost: float}> $openLayers
     */
    private function weightedAverageCost(DocumentLine $line, float $quantity, array $openLayers): ?float
    {
        if (config('inventory.costing.weighted_average.basis', 'period') === 'batch') {
            return (new WeightedAverageDriver())->issue($openLayers, $quantity)->unitCost;
        }
        $document = Document::query()->findOrFail($line->document_id);
        $trxDate = $document->trx_date->toDateString();
        $periodStart = DB::table('inv_inventory_calendars')
            ->where('organization_id', $document->organization_id)
            ->whereDate('period_start', '<=', $trxDate)->whereDate('period_end', '>=', $trxDate)
            ->value('period_start') ?? $document->trx_date->copy()->startOfMonth()->toDateString();
        [$scope] = $this->depth->costingScope((int) $line->warehouse_id, $line->storage_location_id === null ? null : (int) $line->storage_location_id);
        $scoped = fn(\Closure $dates): Builder => StockLedger::query()->where('item_id', $line->item_id)
            ->where('warehouse_id', $line->warehouse_id)
            ->when($scope === 'rack', fn(Builder $query) => $query->where('storage_location_id', $line->storage_location_id))
            ->whereIn('document_line_id', DocumentLine::query()->select('id')->whereIn(
                'document_id',
                Document::query()->select('id')->whereKeyNot($line->document_id)->where($dates),
            ));
        [$openQty, $openValue] = StockLedger::signedTotals($scoped(fn($query) => $query->whereDate('trx_date', '<', (string) $periodStart)));
        // Period receipts are genuine inbound documents: a reversal and the document it reversed cancel out.
        // Transfer-ins count at their carried cost.
        [$inQty, $inValue] = StockLedger::signedTotals($scoped(fn($query) => $query->whereDate('trx_date', '>=', (string) $periodStart)
            ->whereDate('trx_date', '<=', $trxDate)->where('document_type', '!=', 'reversal')
            ->where('status', '!=', DocumentStatus::REVERSED->value))->where('direction', 'in'));
        $poolQty = $openQty + $inQty;

        return $poolQty > 0 ? ($openValue + $inValue) / $poolQty : null;
    }

    /** @return array{float, float} */
    private function balance(DocumentLine $line, bool $physical = false): array
    {
        [$scope, $id] = $this->depth->costingScope((int) $line->warehouse_id, $line->storage_location_id === null ? null : (int) $line->storage_location_id);
        $query = StockLedger::query()->where('item_id', $line->item_id)->where('warehouse_id', $line->warehouse_id);
        if ($scope === 'rack' || ($physical && $line->storage_location_id !== null)) {
            $query->where('storage_location_id', $line->storage_location_id);
        }
        [$quantity, $value] = StockLedger::signedTotals($query);
        $value -= (float) CostAdjustment::query()->where('item_id', $line->item_id)
            ->where('scope_type', $scope)->where('scope_id', $id)->sum('amount_delta');

        return [round($quantity, 6), round($value, 6)];
    }

    private function prepareStockCount(DocumentLine $line): string
    {
        [$systemQty] = $this->balance($line, true);
        $counted = (float) $line->qty;
        $difference = round($counted - $systemQty, 6);
        $meta = $line->meta ?? [];
        $meta['_stock_count'] = ['counted_qty' => $counted, 'system_qty' => $systemQty, 'difference' => $difference];
        $line->meta = $meta;
        $line->qty = abs($difference);
        if ($difference > 0 && $line->unit_cost === null) {
            [$qty, $value] = $this->balance($line);
            if ($qty <= 0) {
                throw new \DomainException('Stock count gain without an existing balance requires unitCost.');
            }
            $line->unit_cost = $value / $qty;
        }
        $line->save();

        return $difference > 0 ? 'in' : ($difference < 0 ? 'out' : 'none');
    }

    private function receive(DocumentLine $line, bool $costing): void
    {
        [$scopeType, $scopeId] = $this->depth->costingScope(
            (int) $line->warehouse_id,
            $line->storage_location_id === null ? null : (int) $line->storage_location_id,
        );
        $item = Item::query()->findOrFail($line->item_id);
        // Ledger and layers are kept in base UOM; the purchase amount is UOM-independent.
        $quantity = $item->toBaseQty((float) $line->qty + (float) $line->qty_bonus, (int) $line->uom_id);
        $bonusQuantity = $item->toBaseQty((float) $line->qty_bonus, (int) $line->uom_id);
        $purchaseAmount = (float) $line->qty * (float) $line->unit_cost;
        $blendedUnitCost = $costing ? $purchaseAmount / $quantity : 0.0;

        if ($this->usesAverageCost($line)) {
            [$currentQty, $currentValue] = $this->balance($line);
            if ($currentQty < 0 || $currentValue < 0) {
                throw new \DomainException('Settle negative stock before using average costing.');
            }
            $receipt = (new MovingAverageDriver())->receipt($currentQty, $currentValue, $quantity, $blendedUnitCost);
            $purchaseAmount = $receipt->amount - $currentValue;
        }
        $layer = CostLayer::create([
            'item_id' => $line->item_id,
            'scope_type' => $scopeType,
            'scope_id' => $scopeId,
            'received_qty' => $quantity,
            'remaining_qty' => $quantity,
            'unit_cost' => $blendedUnitCost,
            'received_at' => Document::query()->findOrFail($line->document_id)->trx_date,
            'source_document_id' => $line->document_id,
            'batch_id' => $line->batch_id,
        ]);

        $this->settleNegativeLayers($layer);

        $this->appendLedger($line, 'in', $quantity, $blendedUnitCost, $layer->getKey(), $bonusQuantity, round($costing ? $purchaseAmount : 0.0, 6));
    }

    private function settleNegativeLayers(CostLayer $receiptLayer): void
    {
        $available = (float) $receiptLayer->remaining_qty;
        $negativeLayers = CostLayer::query()
            ->where('item_id', $receiptLayer->item_id)
            ->where('scope_type', $receiptLayer->scope_type)
            ->where('scope_id', $receiptLayer->scope_id)
            ->where('is_negative', true)
            ->where('remaining_qty', '<', 0)
            ->orderBy('received_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($negativeLayers as $negativeLayer) {
            if ($available <= 0) {
                break;
            }

            $settled = min($available, abs((float) $negativeLayer->remaining_qty));
            $negativeLayer->remaining_qty = (float) $negativeLayer->remaining_qty + $settled;
            $negativeLayer->save();
            $available -= $settled;

            CostAdjustment::create([
                'item_id' => $receiptLayer->item_id,
                'scope_type' => $receiptLayer->scope_type,
                'scope_id' => $receiptLayer->scope_id,
                'negative_layer_id' => $negativeLayer->getKey(),
                'receipt_layer_id' => $receiptLayer->getKey(),
                'settled_qty' => $settled,
                'provisional_unit_cost' => $negativeLayer->unit_cost,
                'actual_unit_cost' => $receiptLayer->unit_cost,
                'amount_delta' => ((float) $receiptLayer->unit_cost - (float) $negativeLayer->unit_cost) * $settled,
            ]);
        }

        $receiptLayer->remaining_qty = $available;
        $receiptLayer->save();
    }

    private function issue(DocumentLine $line, bool $costing): void
    {
        [$scopeType, $scopeId] = $this->depth->costingScope(
            (int) $line->warehouse_id,
            $line->storage_location_id === null ? null : (int) $line->storage_location_id,
        );
        $item = Item::query()->findOrFail($line->item_id);
        $remaining = $item->toBaseQty((float) $line->qty + (float) $line->qty_bonus, (int) $line->uom_id);
        $totalQuantity = $remaining;
        $bonusQuantity = $item->toBaseQty((float) $line->qty_bonus, (int) $line->uom_id);
        $this->assertNotReservedForOthers($line, $remaining);

        if ($line->storage_location_id !== null) {
            [$physicalQty] = $this->balance($line, true);
            if ($physicalQty + 0.0000001 < $remaining) {
                throw new \DomainException('Insufficient stock at the requested storage location.');
            }
        }
        $method = $costing ? $this->costingMethod($line) : null;
        $layersQuery = CostLayer::query()
            ->where('inv_cost_layers.item_id', $line->item_id)
            ->where('inv_cost_layers.scope_type', $scopeType)
            ->where('inv_cost_layers.scope_id', $scopeId)
            ->where('inv_cost_layers.remaining_qty', '>', 0)
            ->when($line->batch_id !== null, fn(Builder $query) => $query->where('inv_cost_layers.batch_id', $line->batch_id));
        $layers = $this->tracking
            ->prepareIssueLayers($layersQuery, $item, Document::query()->findOrFail($line->document_id)->trx_date)
            ->lockForUpdate()
            ->get();
        $averageCost = null;
        $averageAmount = null;
        if ($method === 'moving_average' || $method === 'weighted_average') {
            [$balanceQty, $balanceValue] = $this->balance($line);
            if ($balanceValue < 0) {
                throw new \DomainException('Average costing requires a non-negative inventory value.');
            }
            $poolCost = $balanceQty > 0 ? $balanceValue / $balanceQty : 0.0;
            if ($method === 'weighted_average') {
                $poolCost = $this->weightedAverageCost($line, $remaining, $layers->map(fn(CostLayer $layer): array => [
                    'id' => (int) $layer->getKey(), 'qty' => (float) $layer->remaining_qty, 'unit_cost' => (float) $layer->unit_cost,
                ])->all()) ?? $poolCost;
            }
            // A finite positive stock pool is required even when FIFO negative stock is enabled.
            $result = (new MovingAverageDriver())->issue([['qty' => $balanceQty, 'unit_cost' => $poolCost]], $remaining);
            $averageCost = $result->unitCost;
            // Emptying the scope takes exactly its remaining value, so no residue is left behind.
            $averageAmount = round($balanceQty - $remaining < 0.0000001
                ? $balanceValue : min($result->amount, max(0.0, $balanceValue)), 6);
        }
        $issuedAmount = 0.0;

        foreach ($layers as $layer) {
            if ($remaining <= 0) {
                break;
            }

            $taken = min($remaining, (float) $layer->remaining_qty);
            $layer->remaining_qty = (float) $layer->remaining_qty - $taken;
            $layer->save();
            $bonus = $bonusQuantity * ($taken / $totalQuantity);
            $unitCost = $costing ? ($averageCost ?? (float) $layer->unit_cost) : 0.0;
            $amount = $averageAmount === null ? null : ($remaining - $taken < 0.0000001
                ? round($averageAmount - $issuedAmount, 6) : round($taken * $unitCost, 6));
            $this->appendLedger($line, 'out', $taken, $unitCost, $layer->getKey(), $bonus, $amount);
            $issuedAmount += $amount ?? $taken * $unitCost;
            $remaining = round($remaining - $taken, 6);
        }

        if ($remaining < 0.0000001) {
            return;
        }

        if ($averageCost !== null || config('inventory.policies.negative_stock.mode', 'block') !== 'allow') {
            throw new \DomainException('Insufficient stock for inventory issue.');
        }

        $lastKnownCost = CostLayer::query()
            ->where('item_id', $line->item_id)
            ->where('scope_type', $scopeType)
            ->where('scope_id', $scopeId)
            ->where('unit_cost', '>', 0)
            ->latest('received_at')
            ->latest('id')
            ->value('unit_cost');
        if ($lastKnownCost === null) {
            throw new \DomainException('Negative stock requires a valid last-known cost.');
        }

        $negativeLayer = CostLayer::create([
            'item_id' => $line->item_id,
            'scope_type' => $scopeType,
            'scope_id' => $scopeId,
            'received_qty' => 0,
            'remaining_qty' => -$remaining,
            'unit_cost' => $lastKnownCost,
            'received_at' => Document::query()->findOrFail($line->document_id)->trx_date,
            'source_document_id' => $line->document_id,
            'batch_id' => $line->batch_id,
            'is_negative' => true,
        ]);
        $bonus = $bonusQuantity * ($remaining / $totalQuantity);
        $this->appendLedger($line, 'out', $remaining, $costing ? (float) $lastKnownCost : 0.0, $negativeLayer->getKey(), $bonus);
    }

    /** Stock reserved by other sources is not available to this issue (its own source's reservations are). */
    private function assertNotReservedForOthers(DocumentLine $line, float $quantity): void
    {
        $document = Document::query()->findOrFail($line->document_id);
        // Only fulfilment-type issues; counts, write-offs and adjustments must always be bookable.
        if (config('inventory.policies.negative_stock.mode', 'block') === 'allow'
            || ! in_array($document->document_type, (array) config('inventory.policies.reservation.protect_on', []), true)) {
            return;
        }
        $reservedForOthers = (float) Reservation::query()
            ->where('item_id', $line->item_id)
            ->where('warehouse_id', $line->warehouse_id)
            ->where('status', 'active')
            ->when($document->source_id !== null, fn(Builder $query) => $query
                ->where(fn(Builder $query) => $query->where('source_type', '!=', $document->source_type)
                    ->orWhere('source_id', '!=', (string) $document->source_id)))
            ->selectRaw('COALESCE(SUM(reserved_qty - consumed_qty - released_qty), 0) AS aggregate')
            ->value('aggregate');
        if ($reservedForOthers <= 0) {
            return;
        }
        [$onHand] = StockLedger::signedTotals(StockLedger::query()
            ->where('item_id', $line->item_id)->where('warehouse_id', $line->warehouse_id));
        if ($onHand - $reservedForOthers + 0.0000001 < $quantity) {
            throw new \DomainException('Insufficient unreserved stock for inventory issue.');
        }
    }

    private function appendLedger(
        DocumentLine $line,
        string $direction,
        float $quantity,
        float $unitCost,
        int $layerId,
        float $bonusQuantity = 0.0,
        ?float $amount = null,
    ): void {
        $this->ledger->append([
            'document_line_id' => $line->getKey(),
            'item_id' => $line->item_id,
            'warehouse_id' => $line->warehouse_id,
            'storage_location_id' => $line->storage_location_id,
            'direction' => $direction,
            'qty' => $quantity,
            'qty_bonus' => $bonusQuantity,
            'unit_cost' => $unitCost,
            'amount' => $amount ?? round($quantity * $unitCost, 6),
            'cost_layer_id' => $layerId,
            'costing_method' => $this->costingMethod($line),
        ]);
    }

    private function findIdempotentDocument(DocumentData $data): ?Document
    {
        if ($data->externalId === null) {
            return null;
        }

        return Document::query()
            ->where('organization_id', $data->organizationId)
            ->where('source_type', $data->sourceType)
            ->where('external_id', $data->externalId)
            ->lockForUpdate()
            ->first();
    }

    private function payloadHash(DocumentData $data): string
    {
        $payload = get_object_vars($data);
        $payload['lines'] = array_map(static fn(LineData $line): array => $line->jsonSerialize(), $data->lines);
        $payload['reservationConsumptions'] = array_map(
            static fn(ReservationConsumptionData $consumption): array => get_object_vars($consumption),
            $data->reservationConsumptions,
        );

        return hash('sha256', (string) json_encode($payload, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
    }
}
