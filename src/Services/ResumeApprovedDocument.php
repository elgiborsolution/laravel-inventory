<?php

namespace ESolution\Inventory\Services;

use ESolution\Inventory\Models\Document;

final class ResumeApprovedDocument
{
    public function __construct(
        private readonly PostingEngine $posting,
        private readonly TransferReversalService $transfers,
    ) {}

    public function handle(int $documentId): Document
    {
        // Transfers and reversals are not registered document types; their own service executes them.
        $type = Document::query()->whereKey($documentId)->value('document_type');

        return in_array($type, ['warehouse_transfer', 'reversal'], true)
            ? $this->transfers->resumeApproved($documentId)
            : $this->posting->resumeApproved($documentId);
    }

    public function __invoke(int $documentId): Document
    {
        return $this->handle($documentId);
    }
}
