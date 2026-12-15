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

class StoreInvoiceApiRequest extends FormRequest
{
    /**
     * Defense-in-depth: enforce policy at the FormRequest layer in addition to the controller.
     */
    public function authorize(): bool
    {
        return $this->routeIs('api.invoices.upsert')
            ? $this->user() !== null
            : ($this->user()?->can('create', Invoice::class) ?? false);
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
                'required',
                'uuid',
                Rule::exists('contacts', 'uuid')
                    ->where('organization_id', $orgId)
                    ->whereNull('deleted_at'),
            ],
            'number' => 'nullable|string|max:50',
            'issue_date' => 'required|date',
            'due_date' => 'nullable|date|after_or_equal:issue_date',
            'currency' => 'string|size:3',
            'tax_treatment' => [
                'nullable',
                Rule::enum(InvoiceTaxTreatment::class),
                function (string $attribute, mixed $value, \Closure $fail) use ($orgId): void {
                    if ($value !== InvoiceTaxTreatment::ReverseCharge->value) {
                        return;
                    }

                    $customer = Contact::where('uuid', $this->input('customer_id'))
                        ->where('organization_id', $orgId)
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
            'lines' => 'required|array|min:1|max:500',
            ...InvoiceLineCostCenters::rules((string) $orgId, upsert: $this->routeIs('api.invoices.upsert')),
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
