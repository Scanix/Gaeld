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
     * Also used by the PDF preview, which renders the same unsaved settings.
     *
     * `invoice_pdf_layout` (see InvoicePdfLayout) holds visibility flags,
     * font sizes in points and positions in millimetres. The bounds keep the
     * sender, logo and recipient inside the printable header area and the
     * recipient inside the C5/C6 envelope window. Nullable values fall back
     * to the template default.
     *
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
            'invoice_pdf_layout' => 'sometimes|array:show_logo,show_sender_name,show_contact,show_references,show_header,show_footer,title_size,address_size,text_size,logo_x,logo_y,logo_width,sender_x,sender_y,recipient_x,recipient_y',
            'invoice_pdf_layout.show_logo' => 'required_with:invoice_pdf_layout|boolean',
            'invoice_pdf_layout.show_sender_name' => 'sometimes|boolean',
            'invoice_pdf_layout.show_contact' => 'required_with:invoice_pdf_layout|boolean',
            'invoice_pdf_layout.show_references' => 'required_with:invoice_pdf_layout|boolean',
            'invoice_pdf_layout.show_header' => 'required_with:invoice_pdf_layout|boolean',
            'invoice_pdf_layout.show_footer' => 'required_with:invoice_pdf_layout|boolean',
            'invoice_pdf_layout.title_size' => 'required_with:invoice_pdf_layout|numeric|min:12|max:22',
            'invoice_pdf_layout.address_size' => 'nullable|numeric|min:7|max:12',
            'invoice_pdf_layout.text_size' => 'required_with:invoice_pdf_layout|numeric|min:7|max:10',
            'invoice_pdf_layout.logo_x' => 'required_with:invoice_pdf_layout|numeric|min:15|max:65',
            'invoice_pdf_layout.logo_y' => 'required_with:invoice_pdf_layout|numeric|min:10|max:30',
            'invoice_pdf_layout.logo_width' => 'nullable|numeric|min:15|max:90',
            'invoice_pdf_layout.sender_x' => 'required_with:invoice_pdf_layout|numeric|min:15|max:100',
            'invoice_pdf_layout.sender_y' => 'nullable|numeric|min:15|max:55',
            'invoice_pdf_layout.recipient_x' => 'required_with:invoice_pdf_layout|numeric|min:105|max:130',
            'invoice_pdf_layout.recipient_y' => 'required_with:invoice_pdf_layout|numeric|min:40|max:65',
            'phone' => 'sometimes|nullable|string|max:50',
            'website' => 'sometimes|nullable|string|max:255',
        ];
    }
}
