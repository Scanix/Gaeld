<?php

namespace App\Domains\Banking\Services;

use App\Domains\Banking\Enums\BankMatchType;
use App\Domains\Banking\Enums\BankTransactionType;
use App\Domains\Banking\Enums\MatchConfidence;
use App\Domains\Banking\Models\BankMatch;
use App\Domains\Banking\Models\BankTransaction;
use App\Domains\Invoicing\Models\Invoice;
use App\Support\Money;
use Illuminate\Support\Collection;

/**
 * Finds candidate invoice matches for bank transactions and persists them.
 *
 * Priority order:
 *   1. QR reference match (confidence = 100)
 *   2. Amount + customer name match (confidence = 90)
 *   3. Heuristic match (confidence = 70)
 *
 * Results are stored in the bank_matches table.
 */
class MatchingService
{
    private const MAX_MATCH_CANDIDATES = 5;

    // ──────────────────────────────────────────────────────────────
    //  Match Orchestration
    // ──────────────────────────────────────────────────────────────

    /**
     * Find and store matches for a bank transaction.
     *
     * Only credit transactions can match invoices.
     *
     * @return Collection<int, BankMatch>
     */
    public function findAndStoreMatches(BankTransaction $transaction): Collection
    {
        $orgId = $transaction->bankAccount->organization_id;
        $amount = Money::absoluteAmount((string) $transaction->amount);

        if ($transaction->type !== BankTransactionType::Credit) {
            return collect();
        }

        $currency = $transaction->bankAccount->documentReconciliationCurrency();
        if ($currency === null) {
            return collect();
        }

        $matches = collect();

        // Priority 1: Exact QR reference match
        $qrMatch = $this->matchByQrReference($orgId, $transaction);
        if ($qrMatch) {
            // Never fall back to a different invoice when an exact reference needs FX.
            if (strtoupper($qrMatch->currency) !== $currency) {
                return collect();
            }

            $matches->push([
                'invoice_id' => $qrMatch->id,
                'confidence' => MatchConfidence::QrReference->value,
                'match_type' => BankMatchType::QrReference,
            ]);

            return $this->storeMatches($transaction, $matches);
        }

        // Priority 2: Amount + customer name match
        $amountCustomerMatches = $this->matchByAmountAndCustomer($orgId, $transaction, $amount);
        $matches = $matches->merge($amountCustomerMatches);

        // Priority 3: Heuristic matching (amount or reference)
        $heuristicMatches = $this->matchByHeuristics($orgId, $transaction, $amount);
        $existingInvoiceIds = $matches->pluck('invoice_id')->toArray();
        $heuristicMatches = $heuristicMatches->filter(fn ($m) => ! in_array($m['invoice_id'], $existingInvoiceIds));
        $matches = $matches->merge($heuristicMatches);

        return $this->storeMatches($transaction, $matches);
    }

    // ──────────────────────────────────────────────────────────────
    //  Matching Strategies
    // ──────────────────────────────────────────────────────────────

    /**
     * Match by exact QR reference (structured_reference ↔ invoice.qr_reference).
     */
    private function matchByQrReference(string $orgId, BankTransaction $transaction): ?Invoice
    {
        $ref = $transaction->structured_reference;
        if (! $ref) {
            return null;
        }

        return Invoice::where('organization_id', $orgId)
            ->where('qr_reference', $ref)
            ->open()
            ->first();
    }

    /**
     * Match by exact amount AND customer name.
     * Confidence: 90
     */
    /**
     * @return Collection<int, mixed>
     */
    private function matchByAmountAndCustomer(string $orgId, BankTransaction $transaction, string $amount): Collection
    {
        if (! $transaction->debtor_name) {
            return collect();
        }

        $invoices = Invoice::where('organization_id', $orgId)
            ->whereRaw('UPPER(currency) = ?', [strtoupper($transaction->bankAccount->currency)])
            ->open()
            ->byAmountRange($amount, MatchConfidence::AMOUNT_TOLERANCE)
            ->with(['customer'])
            ->get();

        return $invoices->filter(function ($invoice) use ($transaction) {
            $contact = $invoice->customer;
            if (! $contact) {
                return false;
            }

            return str_contains(strtolower($transaction->debtor_name), strtolower($contact->name))
                || str_contains(strtolower($contact->name), strtolower($transaction->debtor_name));
        })->map(fn ($invoice) => [
            'invoice_id' => $invoice->id,
            'confidence' => MatchConfidence::AmountAndCustomer->value,
            'match_type' => BankMatchType::AmountCustomer,
        ])->values();
    }

    /**
     * Match by amount OR reference (fallback).
     * Confidence: 70
     */
    /**
     * @return Collection<int, mixed>
     */
    private function matchByHeuristics(string $orgId, BankTransaction $transaction, string $amount): Collection
    {
        $query = Invoice::where('organization_id', $orgId)
            ->whereRaw('UPPER(currency) = ?', [strtoupper($transaction->bankAccount->currency)])
            ->open()
            ->where(function ($q) use ($amount, $transaction) {
                $q->whereBetween('total', [
                    Money::subtract($amount, MatchConfidence::AMOUNT_TOLERANCE),
                    Money::add($amount, MatchConfidence::AMOUNT_TOLERANCE),
                ]);

                if ($transaction->reference) {
                    $q->orWhere('number', 'like', '%'.$transaction->reference.'%');
                }
                if ($transaction->end_to_end_id) {
                    $q->orWhere('number', 'like', '%'.$transaction->end_to_end_id.'%');
                }
            })
            ->orderBy('total')
            ->limit(self::MAX_MATCH_CANDIDATES)
            ->get();

        return $query->map(fn ($invoice) => [
            'invoice_id' => $invoice->id,
            'confidence' => MatchConfidence::Heuristic->value,
            'match_type' => BankMatchType::Heuristic,
        ])->values();
    }

    // ──────────────────────────────────────────────────────────────
    //  Persistence
    // ──────────────────────────────────────────────────────────────

    /**
     * Persist match candidates to bank_matches table, replacing any unconfirmed existing matches.
     *
     * @param  Collection<int, mixed>  $matches
     * @return Collection<int, BankMatch>
     */
    private function storeMatches(BankTransaction $transaction, Collection $matches): Collection
    {
        BankMatch::where('bank_transaction_id', $transaction->id)
            ->where('is_confirmed', false)
            ->delete();

        return $matches
            ->sortByDesc('confidence')
            ->unique('invoice_id')
            ->values()
            ->map(fn ($match) => BankMatch::firstOrCreate(
                [
                    'bank_transaction_id' => $transaction->id,
                    'invoice_id' => $match['invoice_id'],
                ],
                [
                    'confidence' => $match['confidence'],
                    'match_type' => $match['match_type'],
                ],
            ));
    }
}
