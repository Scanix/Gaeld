<?php

namespace App\Domains\Accounting\Services;

use App\Domains\Accounting\Models\ArchiveAccessEvent;
use App\Domains\Accounting\Models\IssuedDocumentFile;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Users\Models\User;

final class ArchiveAccessLog
{
    /** Keep invoice review events in the invoice's fiscal period and record only internal identifiers. */
    public function recordInvoiceAccess(Invoice $invoice, string $action, ?User $actor, ?IssuedDocumentFile $copy = null): ArchiveAccessEvent
    {
        $metadata = [
            'snapshot_scope' => 'invoice', 'document_type' => 'invoice_pdf', 'document_id' => $invoice->getKey(),
        ];
        if ($copy !== null) {
            $metadata['evidence_id'] = $copy->getKey();
            $metadata['version'] = $copy->version;
        }

        return ArchiveAccessEvent::create([
            'organization_id' => $invoice->organization_id,
            'actor_id' => $actor?->getKey(), 'action' => $action,
            'metadata' => $metadata, 'occurred_at' => now(),
        ]);
    }

    /** @param array<string, mixed> $metadata */
    public function record(string $orgId, ?string $packageId, string $action, ?User $actor = null, array $metadata = []): ArchiveAccessEvent
    {
        if ($actor !== null) {
            $metadata['actor_identity'] = ['name' => $actor->name, 'email' => $actor->email];
        }

        return ArchiveAccessEvent::create([
            'organization_id' => $orgId, 'archive_package_id' => $packageId,
            'actor_id' => $actor?->id, 'action' => $action, 'metadata' => $metadata, 'occurred_at' => now(),
        ]);
    }
}
