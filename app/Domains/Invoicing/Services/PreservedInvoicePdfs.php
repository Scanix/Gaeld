<?php

namespace App\Domains\Invoicing\Services;

use App\Domains\Accounting\Models\ArchiveAccessEvent;
use App\Domains\Accounting\Models\IssuedDocumentFile;
use App\Domains\Accounting\Services\ArchiveAccessLog;
use App\Domains\Invoicing\Enums\InvoiceStatus;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\UnableToReadFile;

/** A preserved copy can be reviewed even when the delivered version cannot be established. */
final class PreservedInvoicePdfs
{
    public function __construct(private readonly ArchiveAccessLog $audit) {}

    /** @return list<array{version: int, date: string, url: string}> */
    public function available(Invoice $invoice, User $user): array
    {
        if (! $user->can('view', $invoice) || ! $user->can('viewAny', IssuedDocumentFile::class)) {
            return [];
        }

        $copies = [];
        foreach ($this->versions($invoice)->orderByDesc('version')->get() as $file) {
            if ($user->can('view', $file)) {
                $copies[] = [
                    'version' => $file->version,
                    'date' => $file->getAttribute('created_at')->toIso8601String(),
                    'url' => route('invoices.preserved-pdfs.show', [$invoice, $file->id], false),
                ];
            }
        }

        return $copies;
    }

    /** @return array{bytes: string, version: int}|null */
    public function read(Invoice $invoice, string $evidence, User $user): ?array
    {
        $gate = Gate::forUser($user);
        $gate->authorize('view', $invoice);
        $gate->authorize('viewAny', IssuedDocumentFile::class);
        $file = $this->versions($invoice)->whereKey($evidence)->firstOrFail();
        $gate->authorize('view', $file);
        $bytes = $this->verifiedBytes($invoice, $file);

        $this->audit->recordInvoiceAccess(
            $invoice, $bytes === null ? 'document.version_blocked' : 'document.version_viewed', $user, $file,
        );

        return $bytes === null ? null : ['bytes' => $bytes, 'version' => $file->version];
    }

    /** @return Builder<IssuedDocumentFile> */
    private function versions(Invoice $invoice): Builder
    {
        abort_if($invoice->status === InvoiceStatus::Draft || $invoice->issued_payment_details !== null, 404);

        return IssuedDocumentFile::query()->where('organization_id', $invoice->organization_id)
            ->where('document_type', 'invoice_pdf')->where('document_id', $invoice->getKey());
    }

    private function verifiedBytes(Invoice $invoice, IssuedDocumentFile $file): ?string
    {
        $path = 'archives/issued/'.$invoice->organization_id.'/invoice_pdf/'.$invoice->getKey().'/'.$file->getKey().'.pdf';
        if ($file->storage_path !== $path || $file->version < 1) {
            return null;
        }

        $events = ArchiveAccessEvent::query()->where('organization_id', $invoice->organization_id)
            ->where('action', 'document.version_preserved')->where('metadata->evidence_id', $file->getKey())
            ->limit(2)->get();
        $receipt = $events->first()?->getAttribute('metadata');
        if ($events->count() !== 1 || ! is_array($receipt)
            || ($receipt['evidence_id'] ?? null) !== $file->getKey()
            || ($receipt['document_type'] ?? null) !== 'invoice_pdf'
            || ($receipt['document_id'] ?? null) !== $invoice->getKey()
            || ($receipt['sha256'] ?? null) !== $file->checksum_sha256) {
            return null;
        }

        $disk = Storage::disk('local');
        $root = realpath($disk->path(''));
        if ($root === false || realpath($disk->path($path)) !== $root.DIRECTORY_SEPARATOR.$path) {
            return null;
        }
        try {
            $bytes = $disk->get($path);
        } catch (UnableToReadFile) {
            return null;
        }

        return is_string($bytes) && str_starts_with($bytes, '%PDF-')
            && hash_equals($file->checksum_sha256, hash('sha256', $bytes)) ? $bytes : null;
    }
}
