<?php

namespace ESolution\Inventory\Services;

use ElgiborSolution\Support\Numbering\Sequence;
use ESolution\Inventory\Models\Document;
use Illuminate\Support\Carbon;

/** Document numbers from config('inventory.numbering'); see the config file. */
final class DocumentNumbering
{
    /**
     * The number for a document the caller did not number, or null when numbering is off. Call inside the
     * transaction that creates the document, after its locking reads (the counter row stays locked until commit).
     * The organization is the counter's tenant, so queued jobs never share one series across organizations.
     */
    public function next(string $type, int $organizationId, string $trxDate): ?string
    {
        if (! config('inventory.numbering.enabled', false)) {
            return null;
        }
        $format = config("inventory.numbering.{$type}") ?? config('inventory.numbering.default');
        if (! is_string($format) || $format === '') {
            throw new \DomainException("No inventory.numbering format for document type {$type}.");
        }

        return Sequence::next(
            $format,
            (string) $organizationId,
            Carbon::parse($trxDate),
            str_contains($format, '{TYPE}') ? ['TYPE' => strtoupper($type)] : [],
            (new Document())->getConnectionName(),
        );
    }

    /** A caller's number: stored as given once it is a non-blank string of at most 128 characters. */
    public static function assertValid(?string $documentNo): void
    {
        if ($documentNo !== null && (trim($documentNo) === '' || strlen($documentNo) > 128)) {
            throw new \DomainException('Document number must be a non-blank string of at most 128 characters.');
        }
    }
}
