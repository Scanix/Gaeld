<?php

namespace App\Domains\Invoicing\Actions;

use App\Domains\Invoicing\DTOs\InvoiceLineData;
use App\Domains\Invoicing\Enums\InvoiceLineType;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Invoicing\Models\InvoiceLine;
use App\Support\Money;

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
                'sort_order' => $lineData->sortOrder ?? $index,
            ]);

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
        $invoice->lines()->delete();
        $this->create($invoice, $lines, $applyVat);
    }
}
