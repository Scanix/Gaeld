# Implementation Plan: Invoice Bank Account Selection

**Spec**: [spec.md](spec.md)

## Data model

- Migration `2026_11_30_090000_add_invoice_bank_account_selection`:
  `invoices.bank_account_id` and `contacts.default_bank_account_id`, both
  nullable foreign keys to `bank_accounts` with `nullOnDelete`.
- `Invoice::bankAccount()` and `Contact::defaultBankAccount()` relations.

## Domain

- `Invoicing\Services\InvoiceBankAccountResolver` owns the resolution order,
  the printed IBAN and the payment slip type (`Invoicing\Enums\InvoicePaymentSlip`).
- `SwissQrInvoiceService`, `GenerateQrInvoicePdfAction`,
  `InvoiceDocumentController` and `Api\InvoicePdfApiController` use the
  resolver instead of reading the organization default directly.
- `GenerateQrInvoicePdfAction` switches on the payment slip: Swiss QR payment
  part, or `InvoicePdfRenderer::renderBankTransferDetails()`.
- `Invoicing\Support\EpcQrPayload` builds the GiroCode payload, rendered with
  TCPDF's built-in QR encoder (no new dependency).

## Validation and persistence

- `bank_account_id` and `default_bank_account_id`: nullable integer, existing,
  active, not deleted, scoped to the current organization.
- Invoice payload DTOs, create/update/duplicate/credit-note actions and the
  contact DTOs carry the new fields. Duplicates and credit notes keep the
  source invoice's account.

## UI

- `BankAccountQuery::forInvoicing()` provides the selectable accounts to the
  invoice and contact forms.
- `Components/Invoices/InvoiceBankAccountSelect.vue` with automatic preview
  and currency mismatch hint; `lib/bankAccountOptions.js` mirrors the
  resolver for the preview.
- Contact billing tab: "Default bank account".
- Invoice detail: payment details card; the download button reads
  "Download PDF" when no Swiss QR-bill is attached.
- Translations in en, de, fr, it.

## Tests

- `tests/Unit/Invoicing/EpcQrPayloadTest.php`
- `tests/Feature/Invoicing/InvoiceBankAccountSelectionTest.php`
