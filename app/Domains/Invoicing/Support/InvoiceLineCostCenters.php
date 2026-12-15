<?php

namespace App\Domains\Invoicing\Support;

use App\Domains\Accounting\Support\CostCenterAssignment;
use App\Domains\Invoicing\Enums\InvoiceLineType;
use App\Domains\Invoicing\Enums\InvoiceType;
use App\Domains\Invoicing\Models\Invoice;
use Illuminate\Validation\Rule;

final class InvoiceLineCostCenters
{
    public static function linkedCredit(Invoice $invoice): bool
    {
        return $invoice->type === InvoiceType::CreditNote && $invoice->related_invoice_id !== null;
    }

    public static function allowed(string $organizationId, ?Invoice $invoice = null): bool
    {
        return ($invoice === null || ! self::linkedCredit($invoice))
            && CostCenterAssignment::visible($organizationId);
    }

    /** @return array<string, mixed> */
    public static function props(string $organizationId, ?Invoice $invoice = null): array
    {
        if (! self::allowed($organizationId, $invoice)) {
            return [];
        }

        $invoice?->lines->load('costCenter:id,code,name')->makeVisible('cost_center_id');

        return ['costCenters' => CostCenterAssignment::options($organizationId)];
    }

    /** @return array<string, mixed> */
    public static function rules(string $organizationId, ?Invoice $invoice = null, bool $upsert = false): array
    {
        $rules = [
            'lines.*.issued_cost_center_id' => ['missing'],
            'lines.*.cost_center_id' => ['missing'],
        ];
        if ($invoice !== null || $upsert) {
            $rules['lines.*.id'] = ['nullable', 'integer', 'min:1', 'distinct'];
        }
        if (! self::allowed($organizationId, $invoice)) {
            return $rules;
        }

        $active = CostCenterAssignment::rules($organizationId);
        $existing = $invoice?->loadMissing('lines')->lines->keyBy('id');
        $rules['lines.*.cost_center_id'] = Rule::forEach(static function (mixed $value, string $attribute, array $data, mixed $line) use ($existing, $active): array {
            if (($line['type'] ?? null) === InvoiceLineType::Text->value) {
                return ['nullable', 'integer', 'prohibited'];
            }

            $id = $line['id'] ?? null;
            $previous = is_int($id) || is_string($id) ? $existing?->get($id) : null;
            if ($previous?->cost_center_id !== null && (is_int($value) || is_string($value))
                && (string) $previous->cost_center_id === (string) $value) {
                return ['integer'];
            }

            return $active;
        });

        return $rules;
    }
}
