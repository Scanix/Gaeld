<?php

namespace App\Domains\Invoicing\Support;

use App\Domains\Contacts\Models\Contact;
use App\Domains\Organizations\Models\Organization;
use Carbon\CarbonInterface;

/**
 * Due date for invoices created without a form (duplicates, credit notes,
 * recurring runs), using the same precedence as the invoice form: the
 * invoice's own payment terms, then the customer's, then the organization
 * default, then 30 days.
 */
final class InvoiceDueDate
{
    public const FALLBACK_DAYS = 30;

    public static function paymentTermsDays(?string $invoiceTerms, ?Contact $customer, ?Organization $organization): int
    {
        foreach ([$invoiceTerms, $customer?->payment_terms] as $terms) {
            $terms = trim((string) $terms);
            if ($terms !== '' && ctype_digit($terms)) {
                return (int) $terms;
            }
        }

        return $organization->default_payment_terms_days ?? self::FALLBACK_DAYS;
    }

    public static function from(CarbonInterface $issueDate, ?string $invoiceTerms, ?Contact $customer, ?Organization $organization): string
    {
        return $issueDate->copy()
            ->addDays(self::paymentTermsDays($invoiceTerms, $customer, $organization))
            ->toDateString();
    }
}
