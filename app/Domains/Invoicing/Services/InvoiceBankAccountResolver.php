<?php

namespace App\Domains\Invoicing\Services;

use App\Domains\Banking\Models\BankAccount;
use App\Domains\Invoicing\Enums\InvoicePaymentSlip;
use App\Domains\Invoicing\Enums\InvoiceStatus;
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
            // An issued invoice keeps its account even after it was archived.
            $selected = $this->accounts($invoice->organization_id)
                ->when($invoice->status !== InvoiceStatus::Draft, fn (Builder $query) => $query->withTrashed())
                ->whereKey($invoice->bank_account_id)
                ->first();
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
     * The account to store on an invoice when it is issued, so that later
     * changes to customer or organization defaults do not alter the payment
     * details of an invoice that was already sent. A legacy per-invoice
     * QR-IBAN is already stored on the invoice and needs no account.
     */
    public function accountIdToPinOnIssue(Invoice $invoice, ?Organization $organization = null): ?int
    {
        if ($invoice->bank_account_id !== null || filled($invoice->qr_iban)) {
            return $invoice->bank_account_id;
        }

        return $this->resolve($invoice, $organization)?->id;
    }

    /**
     * The IBAN printed on the invoice for its payment slip: the QR-IBAN (or
     * Swiss IBAN) on a Swiss QR-bill, the regular IBAN for a bank transfer.
     * A QR-IBAN only accepts QR-bill payments with a QR reference, so it is
     * never printed for an ordinary bank transfer or in an EPC QR code.
     */
    public function paymentIban(Invoice $invoice, ?Organization $organization = null): string
    {
        $account = $this->resolve($invoice, $organization);

        return match ($this->slipFor($invoice, $account)) {
            InvoicePaymentSlip::SwissQrBill => $this->qrBillIban($invoice, $account),
            InvoicePaymentSlip::BankTransfer => $this->normalizeIban((string) $account?->iban),
        };
    }

    public function paymentSlip(Invoice $invoice, ?Organization $organization = null): InvoicePaymentSlip
    {
        return $this->slipFor($invoice, $this->resolve($invoice, $organization));
    }

    /**
     * A Swiss QR-bill needs a CH/LI (QR-)IBAN and CHF or EUR. An account whose
     * regular IBAN is foreign is paid by bank transfer, even when a QR-IBAN is
     * also stored on it.
     */
    private function slipFor(Invoice $invoice, ?BankAccount $account): InvoicePaymentSlip
    {
        $currency = strtoupper((string) ($invoice->currency ?: 'CHF'));
        $regularIban = $this->normalizeIban((string) $account?->iban);

        return in_array($currency, self::SWISS_QR_CURRENCIES, true)
            && ($regularIban === '' || self::isSwissIban($regularIban))
            && self::isSwissIban($this->qrBillIban($invoice, $account))
            ? InvoicePaymentSlip::SwissQrBill
            : InvoicePaymentSlip::BankTransfer;
    }

    /** A legacy per-invoice QR-IBAN is only honored when no account was selected. */
    private function qrBillIban(Invoice $invoice, ?BankAccount $account): string
    {
        if ($invoice->bank_account_id === null && filled($invoice->qr_iban)) {
            return $this->normalizeIban((string) $invoice->qr_iban);
        }

        return $this->normalizeIban((string) ($account?->qr_iban ?: $account?->iban ?: ''));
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
