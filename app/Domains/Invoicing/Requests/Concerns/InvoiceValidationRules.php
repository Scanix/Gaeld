<?php

namespace App\Domains\Invoicing\Requests\Concerns;

use App\Domains\Accounting\Models\VatRate;
use App\Domains\Contacts\Models\Contact;
use App\Domains\Invoicing\Enums\InvoiceLineType;
use App\Domains\Invoicing\Enums\InvoiceLineUnit;
use App\Domains\Invoicing\Enums\InvoiceTaxTreatment;
use App\Domains\Invoicing\Models\InvoiceLine;
use App\Domains\Invoicing\Support\InvoiceLineCostCenters;
use App\Support\Money;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Validation\Rule;

trait InvoiceValidationRules
{
    /** @return array<string, mixed> */
    protected function sharedRules(string $orgId, ?string $ignoreInvoiceId = null): array
    {
        $finalize = $this->boolean('finalize');

        return [
            'number' => [
                'required',
                'string',
                'max:50',
                Rule::unique('invoices', 'number')
                    ->where('organization_id', $orgId)
                    ->when($ignoreInvoiceId !== null, fn ($rule) => $rule->ignore($ignoreInvoiceId)),
            ],
            'issue_date' => 'required|date',
            'due_date' => [$finalize ? 'required' : 'nullable', 'date', 'after_or_equal:issue_date'],
            'currency' => 'string|size:3',
            'tax_treatment' => [
                'nullable',
                Rule::enum(InvoiceTaxTreatment::class),
                function (string $attribute, mixed $value, \Closure $fail) use ($orgId): void {
                    if ($value !== InvoiceTaxTreatment::ReverseCharge->value) {
                        return;
                    }

                    $customer = Contact::withoutGlobalScope('organization')
                        ->where('organization_id', $orgId)
                        ->whereKey($this->input('customer_id'))
                        ->first();

                    if ($customer === null || ! InvoiceTaxTreatment::isEuCountry($customer->country)) {
                        $fail(__('app.invoice_reverse_charge_eu_customer_required'));
                    } elseif (! InvoiceTaxTreatment::hasValidEuVatNumber($customer->country, $customer->vat_number)) {
                        $fail(__('app.invoice_reverse_charge_vat_number_required'));
                    }
                },
            ],
            'notes' => 'nullable|string',
            'payment_terms' => 'nullable|string',
            'customer_reference' => ['nullable', 'string', 'max:120'],
            'purchase_order_reference' => ['nullable', 'string', 'max:120'],
            'delivery_reference' => ['nullable', 'string', 'max:120'],
            'lines' => 'required|array|min:1',
            ...InvoiceLineCostCenters::rules($orgId, $this->route('invoice')),
            'lines.*.type' => ['nullable', Rule::enum(InvoiceLineType::class)],
            'lines.*.discount_type' => ['nullable', 'in:flat,percentage'],
            'lines.*.description' => 'required|string',
            'lines.*.quantity' => 'required_unless:lines.*.type,text|numeric|min:0.01',
            'lines.*.unit_price' => 'required_unless:lines.*.type,text|numeric',
            'lines.*.discount_percent' => 'nullable|numeric|decimal:0,2|min:0|max:100',
            'lines.*.unit' => ['nullable', Rule::enum(InvoiceLineUnit::class)],
            'customer_id' => [
                $finalize ? 'required' : 'nullable',
                Rule::exists('contacts', 'id')
                    ->where('organization_id', $orgId)
                    ->whereNull('deleted_at'),
            ],
            'bank_account_id' => [
                'nullable',
                'integer',
                Rule::exists('bank_accounts', 'id')
                    ->where('organization_id', $orgId)
                    ->where('is_active', true)
                    ->whereNull('deleted_at'),
            ],
            'lines.*.vat_rate_id' => [
                'nullable',
                Rule::exists('vat_rates', 'id')->where('organization_id', $orgId),
            ],
            'justificatif' => 'nullable|file|mimes:'.config('uploads.allowed_mimes.document').'|max:'.config('uploads.max_size.document'),
        ];
    }

    /** @return array<int, \Closure(Validator): void> */
    public function after(): array
    {
        if (! $this->boolean('finalize')) {
            return [];
        }

        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $lines = (array) $this->input('lines', []);
            $rates = $this->input('tax_treatment') === InvoiceTaxTreatment::ReverseCharge->value
                ? collect()
                : VatRate::whereIn('id', array_column($lines, 'vat_rate_id'))->pluck('rate', 'id');

            $itemSubtotal = '0.00';
            $itemAmounts = [];
            foreach ($lines as $index => $line) {
                if (($line['type'] ?? 'item') === InvoiceLineType::Item->value) {
                    $itemAmounts[$index] = InvoiceLine::netAmount(
                        Money::round((string) $line['quantity']),
                        Money::round((string) $line['unit_price']),
                        (string) ($line['discount_percent'] ?? '0'),
                    );
                    $itemSubtotal = Money::add($itemSubtotal, $itemAmounts[$index]);
                }
            }

            $total = $itemSubtotal;
            foreach ($lines as $index => $line) {
                $type = InvoiceLineType::from($line['type'] ?? InvoiceLineType::Item->value);
                if (! $type->hasAmount()) {
                    continue;
                }

                if ($type === InvoiceLineType::Discount) {
                    $amount = ($line['discount_type'] ?? null) === 'percentage'
                        ? Money::percentage($itemSubtotal, Money::round((string) $line['unit_price']))
                        : Money::multiply2(Money::round((string) $line['quantity']), Money::round((string) $line['unit_price']));
                    $total = Money::subtract($total, $amount);
                    $amount = Money::negate($amount);
                } else {
                    $amount = $itemAmounts[$index];
                }

                $rate = $rates->get($line['vat_rate_id'] ?? '');
                if ($rate !== null) {
                    $total = Money::add($total, Money::percentage($amount, (string) $rate));
                }
            }

            if (! Money::isPositive($total)) {
                $validator->errors()->add('lines', __('app.invoice_total_must_be_positive'));
            }
        }];
    }
}
