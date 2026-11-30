<?php

namespace App\Domains\Invoicing\Support;

use App\Domains\Contacts\Models\Contact;
use App\Domains\Organizations\Models\Organization;
use Carbon\CarbonInterface;

final class InvoiceDueDate
{
    /**
     * Resolve a duplicate's due date from its original terms, customer, then organization.
     * Accept the simple day counts and localized terms used in invoice forms and imports.
     */
    public static function from(CarbonInterface $issueDate, ?string $invoiceTerms, ?Contact $customer, ?Organization $organization): string
    {
        $days = $organization->default_payment_terms_days ?? 30;
        $latestDueDate = $issueDate->copy()->setDate(9999, 12, 31);
        foreach ([$invoiceTerms, $customer?->payment_terms] as $terms) {
            $matched = preg_match('/^(?:net(?:to)?\s+)?([0-9]+)(?:\s+(?:days?|jours?|tage?|giorn[oi])(?:\s+net(?:to)?)?)?$/iD', trim((string) $terms), $match);
            if ($matched === 1 && (int) $match[1] <= $issueDate->diffInDays($latestDueDate)) {
                $days = (int) $match[1];
                break;
            }
        }

        return $issueDate->copy()->addDays($days)->toDateString();
    }
}
