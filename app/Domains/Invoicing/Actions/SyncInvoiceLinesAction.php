<?php

namespace App\Domains\Invoicing\Actions;

use App\Domains\Invoicing\DTOs\InvoiceLineData;
use App\Domains\Invoicing\Enums\InvoiceLineType;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Invoicing\Models\InvoiceLine;
use App\Domains\Invoicing\Support\InvoiceLineCostCenters;
use App\Support\Money;
use Illuminate\Validation\ValidationException;

/**
 * Syncs invoice line items: creates or replaces all lines for an invoice.
 */
class SyncInvoiceLinesAction
{
    /**
     * @param  array<int, InvoiceLineData>  $lines
     */
    public function create(Invoice $invoice, array $lines, bool $applyVat = true): void
    {
        $this->write($invoice, $lines, $applyVat);
    }

    /**
     * @param  array<int, InvoiceLineData>  $lines
     * @param  array<int, array{override: int|null, issued: int|null}>  $allocations
     */
    private function write(Invoice $invoice, array $lines, bool $applyVat, array $allocations = []): void
    {
        // First pass: create and calculate all non-percentage-discount lines
        $createdLines = [];
        foreach ($lines as $index => $lineData) {
            $line = new InvoiceLine([
                'invoice_id' => $invoice->id,
                'type' => $lineData->type->value,
                'discount_type' => $lineData->discountType,
                'description' => $lineData->description,
                'quantity' => $lineData->quantity,
                'unit_price' => $lineData->unitPrice,
                'discount_percent' => $lineData->type === InvoiceLineType::Item ? $lineData->discountPercent : '0',
                'unit' => $lineData->type === InvoiceLineType::Item ? $lineData->unit : null,
                'vat_rate_id' => $applyVat ? $lineData->vatRateId : null,
                'cost_center_id' => $lineData->type->hasAmount() ? ($allocations[$index]['override'] ?? $lineData->costCenterId) : null,
                'sort_order' => $lineData->sortOrder ?? $index,
            ]);
            if (isset($allocations[$index]['issued'])) {
                $line->issued_cost_center_id = $allocations[$index]['issued'];
            }

            if ($lineData->type === InvoiceLineType::Discount && $lineData->discountType === 'percentage') {
                // Placeholder until the second pass knows the item subtotal;
                // `amount` is NOT NULL, so it cannot be left unset.
                $line->amount = '0.00';
                $line->vat_amount = '0.00';
                $line->save();
            } else {
                $line->calculateAndSave();
            }
            $createdLines[] = $line;
        }

        // Second pass: compute percentage discount amounts based on item subtotal
        $itemSubtotal = '0.00';
        foreach ($createdLines as $line) {
            if ($line->type === InvoiceLineType::Item) {
                $itemSubtotal = Money::add($itemSubtotal, $line->amount);
            }
        }

        foreach ($createdLines as $line) {
            if ($line->type === InvoiceLineType::Discount && $line->discount_type === 'percentage') {
                $line->amount = Money::percentage($itemSubtotal, (string) $line->unit_price);
                $vatRate = $applyVat ? $line->vatRate : null;
                if ($vatRate) {
                    $line->vat_amount = Money::percentage($line->amount, (string) $vatRate->rate);
                } else {
                    $line->vat_amount = '0.00';
                }
                $line->save();
            }
        }
    }

    /**
     * @param  array<int, InvoiceLineData>  $lines
     */
    public function replace(Invoice $invoice, array $lines, bool $applyVat = true): void
    {
        $allocations = $this->retainedAllocations($invoice, $lines);
        $invoice->lines()->delete();
        $this->write($invoice, $lines, $applyVat, $allocations);
    }

    /**
     * Match stored lines by identity, never by their editable position. A credit
     * with multiple historical allocations cannot infer the centre of a new line.
     *
     * @param  array<int, InvoiceLineData>  $lines
     * @return array<int, array{override: int|null, issued: int|null}>
     */
    private function retainedAllocations(Invoice $invoice, array $lines): array
    {
        $stored = $invoice->lines()->lockForUpdate()->get()->keyBy('id');
        $credit = InvoiceLineCostCenters::linkedCredit($invoice);
        $assigned = $stored->whereNotNull('cost_center_id');
        $protected = ! $credit && $assigned->isNotEmpty() && ! InvoiceLineCostCenters::allowed($invoice->organization_id);
        $monetary = $stored->filter(fn (InvoiceLine $line) => $line->type->hasAmount());
        $issued = $monetary->pluck('issued_cost_center_id')->uniqueStrict();
        $mixedCredit = $credit && $issued->count() > 1;
        $retained = [];
        $allocations = [];
        foreach ($lines as $index => $line) {
            $previous = $line->id === null ? null : $stored->get($line->id);
            if ($line->id !== null && ($previous === null || isset($retained[$line->id]))) {
                throw ValidationException::withMessages(["lines.$index.id" => __('validation.exists', ['attribute' => 'id'])]);
            }
            if (! $line->type->hasAmount()) {
                continue;
            }
            if (($mixedCredit && ! $previous?->type->hasAmount()) || (($credit || $protected) && $line->hasCostCenterId)) {
                throw ValidationException::withMessages(["lines.$index.cost_center_id" => __('validation.prohibited', ['attribute' => __('app.cost_center')])]);
            }
            if ($previous !== null) {
                $retained[$previous->id] = true;
            }
            $allocations[$index] = [
                'override' => $line->hasCostCenterId ? ($line->costCenterId === null ? null : (int) $line->costCenterId) : $previous?->cost_center_id,
                'issued' => $credit ? ($previous->issued_cost_center_id ?? ($mixedCredit ? null : $issued->first())) : null,
            ];
        }
        if (($protected && $assigned->diffKeys($retained)->isNotEmpty()) || ($mixedCredit && $monetary->diffKeys($retained)->isNotEmpty())) {
            throw ValidationException::withMessages(['lines' => __('validation.prohibited', ['attribute' => __('app.cost_center')])]);
        }

        return $allocations;
    }
}
