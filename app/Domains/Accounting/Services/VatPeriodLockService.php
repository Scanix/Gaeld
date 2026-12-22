<?php

namespace App\Domains\Accounting\Services;

use App\Domains\Accounting\Exceptions\VatPeriodLockedException;
use App\Domains\Accounting\Models\JournalEntry;
use App\Domains\Accounting\Models\VatEntry;
use Carbon\CarbonImmutable;

final class VatPeriodLockService
{
    private function coverage(string $organizationId): VatPeriodCoverage
    {
        $settlements = JournalEntry::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('type', 'vat_settlement')
            ->where('is_posted', true)
            ->get();

        return new VatPeriodCoverage($settlements, VatSettlementReversals::inspect($organizationId, $settlements));
    }

    public function status(string $organizationId, string $from, string $to): string
    {
        return $this->coverage($organizationId)->status($from, $to);
    }

    public function isSettled(string $organizationId, string $from, string $to): bool
    {
        return $this->status($organizationId, $from, $to) === 'settled';
    }

    /** @return list<string> */
    public function unsettledQuarters(string $orgId, string $fromDate, string $toDate): array
    {
        $dates = VatEntry::query()
            ->join('journal_entries', 'journal_entries.id', '=', 'vat_entries.journal_entry_id')
            ->where('journal_entries.organization_id', $orgId)
            ->where('journal_entries.is_posted', true)
            ->whereBetween('journal_entries.date', [$fromDate, $toDate])
            ->distinct()->orderBy('journal_entries.date')->pluck('journal_entries.date');

        $unsettled = [];
        $coverage = $this->coverage($orgId);
        $until = null;
        foreach ($dates as $date) {
            if ($until !== null && $date <= $until) {
                continue;
            }

            $day = CarbonImmutable::parse($date);
            $from = max($fromDate, $day->startOfQuarter()->toDateString());
            $until = min($toDate, $day->endOfQuarter()->toDateString());
            if ($coverage->status($from, $until) !== 'settled') {
                $unsettled[] = 'Q'.$day->quarter.' '.$day->year;
            }
        }

        return $unsettled;
    }

    public function assertUnlockedForJournalEntry(string $journalEntryId): void
    {
        $journalEntry = JournalEntry::withoutGlobalScopes()
            ->whereKey($journalEntryId)
            ->first(['id', 'organization_id', 'date']);

        if ($journalEntry !== null) {
            $date = $journalEntry->date->toDateString();
            $this->assertPeriodUnlocked($journalEntry->organization_id, $date, $date);
        }
    }

    public function isLocked(string $organizationId, string $date): bool
    {
        return $this->coverage($organizationId)->status($date, $date, includeUndated: false) !== 'open';
    }

    public function assertPeriodUnlocked(string $organizationId, string $fromDate, string $toDate, bool $forSettlement = false): void
    {
        // A legacy row with no identifiable interval needs review before
        // settlement, but cannot lock every ordinary sale in every year.
        $status = $this->coverage($organizationId)->status($fromDate, $toDate, $forSettlement);
        if ($status !== 'open') {
            throw new VatPeriodLockedException($fromDate, $status === 'review');
        }
    }
}
