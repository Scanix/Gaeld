<?php

namespace App\Domains\Invoicing\Enums;

/**
 * Payment part printed on an invoice PDF.
 *
 * - SwissQrBill: Swiss QR-bill payment slip (CH/LI IBAN, CHF or EUR).
 * - BankTransfer: printed bank transfer details, with an EPC (SEPA) QR code
 *   when the account and currency allow it.
 */
enum InvoicePaymentSlip: string
{
    case SwissQrBill = 'swiss_qr_bill';
    case BankTransfer = 'bank_transfer';
}
