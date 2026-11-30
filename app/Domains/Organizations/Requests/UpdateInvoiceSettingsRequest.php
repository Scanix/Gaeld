<?php

namespace App\Domains\Organizations\Requests;

use App\Domains\Invoicing\Enums\InvoicePdfTemplate;
use App\Domains\Organizations\Services\CurrentOrganization;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateInvoiceSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', app(CurrentOrganization::class)->get()) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'invoice_header_text' => 'nullable|string|max:1000',
            'invoice_footer_text' => 'nullable|string|max:1000',
            'default_invoice_notes' => 'nullable|string|max:1000',
            'invoice_show_branding' => 'sometimes|boolean',
            'invoice_pdf_template' => ['sometimes', 'string', Rule::in(InvoicePdfTemplate::values())],
            'phone' => 'sometimes|nullable|string|max:50',
            'website' => 'sometimes|nullable|string|max:255',
        ];
    }
}
