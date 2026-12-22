<?php

namespace App\Domains\Accounting\Services;

use App\Domains\Accounting\Models\JournalEntry;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

final class VatPeriodCoverage
{
    /** @var list<array{string,string,bool}> */
    private array $periods = [];

    private bool $undated = false;

    /**
     * Snapshot for one decision, never cached between bookings.
     *
     * @param  Collection<int,JournalEntry>  $entries
     * @param  array<string,'reversed'|'review'>  $reversals
     */
    public function __construct(Collection $entries, array $reversals)
    {
        foreach ($entries as $entry) {
            $state = $reversals[$entry->id] ?? 'active';
            if ($state !== 'reversed') {
                $this->includePeriod($entry, $state === 'review');
            }
        }
        sort($this->periods);
    }

    private function includePeriod(JournalEntry $entry, bool $review): void
    {
        $start = $entry->vat_period_start?->toDateString();
        $end = $entry->vat_period_end?->toDateString();
        $inferred = $this->referencePeriod((string) $entry->reference);
        if ($start !== null && $end !== null && $start <= $end) {
            $conflict = $inferred !== null && $inferred !== [$start, $end];
            $this->periods[] = [$start, $end, $review || $conflict];
            if ($conflict) {
                $this->periods[] = [$inferred[0], $inferred[1], true];
            }

            return;
        }

        // Preserve each known boundary as a disputed day. A conflicting
        // reference cannot erase it, nor can a single day define a range.
        foreach ([$start, $end] as $boundary) {
            if ($boundary !== null) {
                $this->periods[] = [$boundary, $boundary, true];
            }
        }

        // Mirror the historical migration only for two absent dates. Never
        // infer the period from the posting date, nor repair old records here.
        if ($inferred !== null) {
            $this->periods[] = [$inferred[0], $inferred[1], $review || $start !== null || $end !== null];
        } else {
            $this->undated = true;
        }
    }

    /** @return array{string,string}|null */
    private function referencePeriod(string $reference): ?array
    {
        if (! preg_match('/^VAT-SETTLEMENT-(\d{4}-\d\d-\d\d)-(\d{4}-\d\d-\d\d)(?:-v\d+)?$/D', $reference, $matches)) {
            return null;
        }

        return self::validInterval($matches[1], $matches[2]) ? [$matches[1], $matches[2]] : null;
    }

    private static function validInterval(string $from, string $to): bool
    {
        foreach ([$from, $to] as $date) {
            if (! preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $date, $parts)
                || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
                return false;
            }
        }

        return $from <= $to;
    }

    /** @return 'open'|'settled'|'partial'|'review' */
    public function status(string $from, string $to, bool $includeUndated = true): string
    {
        // Lexicographic comparisons are valid only for canonical dates.
        if (! self::validInterval($from, $to) || ($includeUndated && $this->undated)) {
            return 'review';
        }

        $through = null;
        $gap = false;
        foreach ($this->periods as [$start, $end, $review]) {
            if ($end < $from || $start > $to) {
                continue;
            }

            if ($review || ($through !== null && $start <= $through)) {
                return 'review';
            }

            $next = $through === null ? $from : CarbonImmutable::parse($through)->addDay()->toDateString();
            $gap = $gap || $start > $next;
            $through = $end;
        }

        if ($through === null) {
            return 'open';
        }

        return $gap || $through < $to ? 'partial' : 'settled';
    }
}
