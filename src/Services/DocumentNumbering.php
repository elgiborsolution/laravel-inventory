<?php

namespace ESolution\Inventory\Services;

use ElgiborSolution\Support\Numbering\Sequence;
use ESolution\Inventory\Models\Document;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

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

    /** Auto numbers skipped (taken by a caller) before giving up on one document. */
    private const MAX_SKIPS = 50;

    /**
     * Create a document under the caller's number, no number (numbering off) or the next one in its series.
     * An auto number a caller already took is skipped: the insert runs in a savepoint and the next number is
     * drawn while the counter row stays locked, so the series stays gapless.
     *
     * @param  \Closure(?string): Document  $create  inserts the document with the given document_no
     */
    public function create(string $type, int $organizationId, string $trxDate, ?string $documentNo, \Closure $create): Document
    {
        if ($documentNo !== null || ($documentNo = $this->next($type, $organizationId, $trxDate)) === null) {
            return $create($documentNo);
        }
        for ($skips = 0; ; $skips++) {
            try {
                return DB::connection((new Document())->getConnectionName())->transaction(fn(): Document => $create($documentNo));
            } catch (UniqueConstraintViolationException $e) {
                // SQLite names the columns, MySQL/PostgreSQL the constraint.
                if (! str_contains($e->getMessage(), 'inv_document_number_unique') && ! str_contains($e->getMessage(), 'inv_documents.document_no')) {
                    throw $e;
                }
                if ($skips >= self::MAX_SKIPS) {
                    throw new \DomainException("Could not number the {$type} document: " . self::MAX_SKIPS . ' consecutive numbers are already taken. Seed the counter past them with Sequence::seed().', 0, $e);
                }
            }
            $documentNo = $this->next($type, $organizationId, $trxDate);
        }
    }

    /** A caller's number: stored as given once it is a non-blank string of at most 128 characters. */
    public static function assertValid(?string $documentNo): void
    {
        if ($documentNo !== null && (trim($documentNo) === '' || strlen($documentNo) > 128)) {
            throw new \DomainException('Document number must be a non-blank string of at most 128 characters.');
        }
    }
}
