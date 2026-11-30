<?php

namespace App\Domains\Invoicing\Services;

use App\Domains\Banking\Models\BankAccount;
use App\Domains\Invoicing\Enums\InvoicePaymentSlip;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Organizations\Models\Organization;
use Illuminate\Database\Eloquent\Builder;

/**
 * Decides which bank account receives the payment for an invoice and which
 * payment part (Swiss QR-bill or bank transfer details) can be printed.
 *
 * Resolution order:
 *  1. the account selected on the invoice;
 *  2. the customer's default account, when it matches the invoice currency;
 *  3. an active account in the invoice currency (the invoicing default first);
 *  4. the organization's default invoicing account.
 */
class InvoiceBankAccountResolver
{
    /** Currencies accepted on a Swiss QR-bill. */
    private const SWISS_QR_CURRENCIES = ['CHF', 'EUR'];

    public function resolve(Invoice $invoice, ?Organization $organization = null): ?BankAccount
    {
        $organization ??= $invoice->organization;
        $currency = strtoupper((string) ($invoice->currency ?: 'CHF'));

        if ($invoice->bank_account_id !== null) {
            $selected = $this->accounts($invoice->organization_id)->whereKey($invoice->bank_account_id)->first();
            if ($selected !== null) {
                return $selected;
            }
        }

        $invoice->loadMissing('customer');
        $customerDefaultId = $invoice->customer?->default_bank_account_id;
        if ($customerDefaultId !== null) {
            $customerDefault = $this->accounts($invoice->organization_id)
                ->whereKey($customerDefaultId)
                ->where('is_active', true)
                ->first();
            if ($customerDefault !== null && strtoupper($customerDefault->currency) === $currency) {
                return $customerDefault;
            }
        }

        $currencyMatch = $this->accounts($invoice->organization_id)
            ->where('is_active', true)
            ->where('currency', $currency)
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $query) => $query->whereNotNull('qr_iban')->where('qr_iban', '!=', ''))
                ->orWhere(fn (Builder $query) => $query->whereNotNull('iban')->where('iban', '!=', '')))
            ->orderByDesc('is_default_for_invoicing')
            ->orderBy('name')
            ->orderBy('id')
            ->first();

        return $currencyMatch ?? $organization->defaultInvoicingBankAccount();
    }

    /**
     * The IBAN printed on the invoice. A legacy per-invoice QR-IBAN is only
     * honored when no account was explicitly selected on the invoice.
     */
    public function paymentIban(Invoice $invoice, ?Organization $organization = null): string
    {
        $account = $this->resolve($invoice, $organization);

        if ($invoice->bank_account_id === null && filled($invoice->qr_iban)) {
            return $this->normalizeIban((string) $invoice->qr_iban);
        }

        return $this->normalizeIban((string) ($account?->qr_iban ?: $account?->iban ?: ''));
    }

    public function paymentSlip(Invoice $invoice, ?Organization $organization = null): InvoicePaymentSlip
    {
        $iban = $this->paymentIban($invoice, $organization);
        $currency = strtoupper((string) ($invoice->currency ?: 'CHF'));

        return self::isSwissIban($iban) && in_array($currency, self::SWISS_QR_CURRENCIES, true)
            ? InvoicePaymentSlip::SwissQrBill
            : InvoicePaymentSlip::BankTransfer;
    }

    public static function isSwissIban(string $iban): bool
    {
        return (bool) preg_match('/^(CH|LI)/i', preg_replace('/\s+/', '', $iban) ?? '');
    }

    private function normalizeIban(string $iban): string
    {
        return strtoupper(preg_replace('/\s+/', '', $iban) ?? '');
    }

    /** @return Builder<BankAccount> */
    private function accounts(string $organizationId): Builder
    {
        return BankAccount::withoutGlobalScope('organization')->where('organization_id', $organizationId);
    }
}
