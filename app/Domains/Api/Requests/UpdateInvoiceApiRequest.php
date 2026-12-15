<?php

namespace App\Domains\Api\Requests;

use App\Domains\Api\Support\ExternalReference;
use App\Domains\Contacts\Models\Contact;
use App\Domains\Invoicing\Enums\InvoiceLineUnit;
use App\Domains\Invoicing\Enums\InvoiceTaxTreatment;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Invoicing\Support\InvoiceLineCostCenters;
use App\Domains\Organizations\Services\CurrentOrganization;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateInvoiceApiRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('invoice')) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $org = app(CurrentOrganization::class);
        $orgId = $org->isBound() ? $org->id() : 0;

        return [
            ...ExternalReference::rules($this),
            'customer_id' => [
                'sometimes',
                'uuid',
                Rule::exists('contacts', 'uuid')
                    ->where('organization_id', $orgId)
                    ->whereNull('deleted_at'),
            ],
            'number' => 'nullable|string|max:50',
            'issue_date' => 'sometimes|date',
            'due_date' => 'nullable|date|after_or_equal:issue_date',
            'currency' => 'sometimes|string|size:3',
            'tax_treatment' => [
                'sometimes',
                Rule::enum(InvoiceTaxTreatment::class),
                function (string $attribute, mixed $value, \Closure $fail) use ($orgId): void {
                    if ($value !== InvoiceTaxTreatment::ReverseCharge->value) {
                        return;
                    }

                    $customerId = $this->input('customer_id');
                    $invoice = $this->route('invoice');
                    $existingCustomerId = $invoice instanceof Invoice ? $invoice->customer_id : null;
                    $customer = Contact::query()
                        ->where('organization_id', $orgId)
                        ->when($customerId !== null, fn ($query) => $query->where('uuid', $customerId))
                        ->when($customerId === null, fn ($query) => $query->whereKey($existingCustomerId))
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
            'lines' => 'sometimes|array|min:1',
            ...InvoiceLineCostCenters::rules((string) $orgId, $this->route('invoice')),
            'lines.*.description' => 'required|string',
            'lines.*.quantity' => 'required|numeric|min:0.01',
            'lines.*.unit_price' => 'required|numeric|min:0',
            'lines.*.discount_percent' => 'nullable|numeric|decimal:0,2|min:0|max:100',
            'lines.*.unit' => ['nullable', Rule::enum(InvoiceLineUnit::class)],
            'lines.*.vat_rate_id' => [
                'nullable',
                'uuid',
                Rule::exists('vat_rates', 'uuid')->where('organization_id', $orgId),
            ],
        ];
    }
}
