<?php

namespace App\Domains\Invoicing\Services;

use App\Domains\Accounting\Models\CostCenter;
use App\Domains\Accounting\Models\TransactionLine;
use App\Domains\Accounting\Support\CostCenterAssignment;
use App\Domains\Invoicing\Enums\InvoiceLineType;
use App\Domains\Invoicing\Enums\InvoiceStatus;
use App\Domains\Invoicing\Exceptions\InvalidInvoiceStateException;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Invoicing\Models\InvoiceLine;
use App\Domains\Invoicing\Support\InvoiceLineCostCenters;

final class InvoiceCostCenterResolver
{
    /** Freeze attribution inside the same transaction as the locked invoice and its posting. */
    public function snapshot(Invoice $invoice, int $revenueAccountId): void
    {
        $linkedCredit = InvoiceLineCostCenters::linkedCredit($invoice);
        $default = $linkedCredit ? $this->originalAllocation($invoice, $revenueAccountId) : $this->activeDefault($invoice);

        foreach ($invoice->lines as $line) {
            if ($line->type === InvoiceLineType::Text) {
                $line->issued_cost_center_id = null;
            } elseif ($linkedCredit) {
                $line->issued_cost_center_id ??= $default;
            } else {
                $line->issued_cost_center_id = $line->cost_center_id ?? $default;
            }
        }

        $changes = $invoice->lines->filter(fn (InvoiceLine $line) => $line->isDirty('issued_cost_center_id'));
        foreach ($changes->groupBy('issued_cost_center_id') as $group) {
            $invoice->lines()->whereKey($group->modelKeys())->update([
                'issued_cost_center_id' => $group->first()->issued_cost_center_id,
            ]);
        }
    }

    /** A stale explicit choice requires review, while an unavailable contact preference is optional. */
    private function activeDefault(Invoice $invoice): ?int
    {
        $organizationId = $invoice->organization_id;
        $customer = $invoice->customer;
        $default = $customer?->organization_id === $organizationId ? $customer->default_cost_center_id : null;
        $overrides = $invoice->lines->pluck('cost_center_id')->filter()->unique();
        if ($overrides->isEmpty() && $default === null) {
            return null;
        }

        $active = CostCenterAssignment::enabled($organizationId)
            ? CostCenter::query()->where('organization_id', $organizationId)
                ->where('is_active', true)->whereKey($overrides->concat([$default])->filter()->all())
                ->sharedLock()->pluck('id')
            : collect();
        if ($overrides->diff($active)->isNotEmpty()) {
            throw new InvalidInvoiceStateException(__('app.invoice_line_cost_center_unavailable'));
        }

        return $active->containsStrict($default) ? $default : null;
    }

    /**
     * Linked credits carry the original issued centres. An old invoice can have
     * a single journal allocation predating the per-line snapshots.
     */
    private function originalAllocation(Invoice $invoice, int $revenueAccountId): ?int
    {
        $original = $invoice->relatedInvoice()->withTrashed()->without('customer')
            ->where('organization_id', $invoice->organization_id)->first();
        if ($original === null || $original->status === InvoiceStatus::Draft) {
            throw new InvalidInvoiceStateException('Cannot identify the original posted invoice.');
        }

        $centers = $original->lines()->reorder()->where('type', '!=', InvoiceLineType::Text->value)
            ->distinct()->pluck('issued_cost_center_id');
        if ($centers->filter()->isEmpty() && $original->journal_entry_id !== null) {
            $centers = TransactionLine::query()
                ->where('journal_entry_id', $original->journal_entry_id)->where('account_id', $revenueAccountId)
                ->whereHas('journalEntry', fn ($query) => $query->where('organization_id', $invoice->organization_id)->where('is_posted', true))
                ->distinct()->pluck('cost_center_id')
                ->map(fn ($id): ?int => $id === null ? null : (int) $id);
            if ($centers->count() !== 1) {
                throw new InvalidInvoiceStateException('Cannot identify the original invoice revenue allocation.');
            }
        }

        $single = $centers->count() === 1 ? $centers->first() : null;
        foreach ($invoice->lines as $line) {
            if ($line->type === InvoiceLineType::Text) {
                continue;
            }
            $issued = $line->issued_cost_center_id ?? $single;
            if (! $centers->containsStrict($issued) || ($line->cost_center_id !== null && $line->cost_center_id !== $issued)) {
                throw new InvalidInvoiceStateException('The credit note must retain the original invoice cost centers.');
            }
        }

        return $single;
    }
}
