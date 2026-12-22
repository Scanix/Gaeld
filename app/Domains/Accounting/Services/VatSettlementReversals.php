<?php

namespace App\Domains\Accounting\Services;

use App\Domains\Accounting\Models\JournalEntry;
use App\Domains\Accounting\Models\JournalEvent;
use App\Domains\Accounting\Models\TransactionLine;
use App\Domains\Banking\Models\BankAccount;
use App\Domains\Banking\Models\BankTransaction;
use App\Domains\Organizations\Models\Organization;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;

final class VatSettlementReversals
{
    /**
     * A closing locks the organization and then archives journal rows. Take
     * locks in this order too, before updating a linked VAT reversal draft.
     * Its editable reference is not a reliable way to identify the source.
     */
    public static function synchronizePosting(JournalEntry $draft): void
    {
        if ($draft->type !== 'reversal') {
            return;
        }

        $payload = JournalEvent::withoutGlobalScopes()
            ->where('organization_id', $draft->organization_id)
            ->where('journal_entry_id', $draft->id)
            ->where('event_type', 'reversed')
            ->first(['payload'])?->getAttribute('payload');
        $source = is_array($payload) ? ($payload['original_entry_id'] ?? null) : null;
        if (! is_string($source) || ! Str::isUuid($source)) {
            return;
        }

        $settlement = JournalEntry::withoutGlobalScopes()
            ->where('organization_id', $draft->organization_id)
            ->where('type', 'vat_settlement')
            ->whereKey($source)
            ->select('organization_id');

        Organization::withoutGlobalScopes()->whereKey($draft->organization_id)
            ->whereIn('id', $settlement)
            ->sharedLock()->first(['id']);
    }

    /**
     * A reference is editable. Only the original link AND the posted inverse
     * prove a reversal. A draft still has no effect, even if the link exists.
     *
     * @param  Collection<int,JournalEntry>  $entries
     * @return array<string,'reversed'|'review'> keyed by original settlement ID
     */
    public static function inspect(string $organizationId, Collection $entries, bool $lock = false): array
    {
        if ($entries->isEmpty()) {
            return [];
        }

        [$matches, $postings] = self::candidates($organizationId, $entries, $lock);
        if ($postings->isEmpty()) {
            return [];
        }

        // A posted inverse cannot account for an outstanding bank link.
        // Leave both records intact until the payment has been reviewed.
        // Historical payments count even on a soft-deleted account. Scope
        // these checks to the explicit organization, like the journal above.
        $accounts = BankAccount::withoutGlobalScope('organization')->withTrashed()
            ->where('organization_id', $organizationId)->select('id');
        $paid = BankTransaction::query()
            ->whereIn('bank_account_id', $accounts)
            ->whereIn('vat_settlement_journal_entry_id', array_keys($matches))
            ->pluck('vat_settlement_journal_entry_id')
            ->flip();

        [$chains] = self::candidates($organizationId, $postings);
        $links = JournalEvent::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('event_type', 'reversed')
            ->whereIn('journal_entry_id', $postings->modelKeys())
            ->get(['journal_entry_id', 'payload'])
            ->groupBy('journal_entry_id');
        $entries->loadMissing('lines');
        $postings->loadMissing('lines');

        $result = [];
        foreach ($entries as $original) {
            $candidates = $matches[$original->id] ?? [];
            if (! $candidates) {
                continue;
            }

            $reversal = reset($candidates);
            $events = $links->get($reversal->id);
            $link = $events?->count() === 1 ? $events->first()->getAttribute('payload') : null;
            $verified = is_array($link)
                && ! $paid->has($original->id)
                && count($candidates) === 1
                && ! isset($chains[$reversal->id])
                && $reversal->type === 'reversal'
                && $reversal->reference === 'REV-'.$original->reference
                && ($link['original_entry_id'] ?? null) === $original->id
                && ($link['original_reference'] ?? null) === $original->reference
                && ($link['reversal_reference'] ?? null) === $reversal->reference
                && $original->lines->isNotEmpty()
                && self::lines($original) === self::lines($reversal, inverse: true);

            $result[$original->id] = $verified ? 'reversed' : 'review';
        }

        return $result;
    }

    /**
     * Include renamed reversals via the event, and manual reference collisions
     * even when no event exists. Lock drafts too when confirming a bank match.
     *
     * @param  Collection<int,JournalEntry>  $entries
     * @return array{array<string,array<string,JournalEntry>>,Collection<int,JournalEntry>}
     */
    private static function candidates(string $organizationId, Collection $entries, bool $lock = false): array
    {
        $references = [];
        foreach ($entries as $entry) {
            $references['REV-'.$entry->reference][] = $entry->id;
        }

        $linked = [];
        $events = JournalEvent::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('event_type', 'reversed')
            ->whereIn('payload->original_entry_id', $entries->modelKeys())
            ->get(['journal_entry_id', 'payload']);
        foreach ($events as $event) {
            $payload = $event->getAttribute('payload');
            if (is_array($payload) && is_string($payload['original_entry_id'] ?? null)) {
                $linked[$event->journal_entry_id][] = $payload['original_entry_id'];
            }
        }

        $query = JournalEntry::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where(fn ($query) => $query->whereIn('reference', array_keys($references))
                ->orWhereIn('id', array_keys($linked)));
        if ($lock) {
            $query->orderBy('id')->lockForUpdate();
        }
        $postings = $query->get()->filter(fn (JournalEntry $entry): bool => $entry->is_posted);
        $matches = [];
        foreach ($postings as $posting) {
            foreach (array_merge($references[$posting->reference] ?? [], $linked[$posting->id] ?? []) as $id) {
                $matches[$id][$posting->id] = $posting;
            }
        }

        return [$matches, $postings];
    }

    /** @return array<int,array{int,string|null,string,string}> */
    private static function lines(JournalEntry $entry, bool $inverse = false): array
    {
        return $entry->lines->map(fn (TransactionLine $line): array => [
            $line->account_id, $line->cost_center_id,
            $inverse ? $line->credit : $line->debit,
            $inverse ? $line->debit : $line->credit,
        ])->sort()->values()->all();
    }
}
