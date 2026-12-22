<?php

namespace Tests\Feature\Accounting;

use App\Domains\Accounting\Actions\PostVatSettlementAction;
use App\Domains\Accounting\Actions\YearEndClosingAction;
use App\Domains\Accounting\Constants\AccountCode;
use App\Domains\Accounting\DTOs\JournalEntryData;
use App\Domains\Accounting\DTOs\JournalLineData;
use App\Domains\Accounting\Enums\AccountType;
use App\Domains\Accounting\Enums\VatEntryType;
use App\Domains\Accounting\Exceptions\FiscalYearClosedException;
use App\Domains\Accounting\Exceptions\VatPeriodLockedException;
use App\Domains\Accounting\Models\Account;
use App\Domains\Accounting\Models\JournalEntry;
use App\Domains\Accounting\Models\VatEntry;
use App\Domains\Accounting\Models\VatRate;
use App\Domains\Accounting\Services\LedgerService;
use App\Domains\Accounting\Services\VatPeriodLockService;
use App\Domains\Banking\Enums\BankTransactionType;
use App\Domains\Banking\Exceptions\ReconciliationFailedException;
use App\Domains\Banking\Models\BankAccount;
use App\Domains\Banking\Models\BankTransaction;
use App\Domains\Banking\Services\ReconciliationService;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Users\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

class VatSettlementConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    public function runDatabaseMigrations(): void
    {
        // Workers need committed fixtures. Reset the schema for subsequent
        // tests that rely on RefreshDatabase's transaction.
        $this->artisan('migrate:fresh')->assertSuccessful();
        $this->beforeApplicationDestroyed(function (): void {
            $this->artisan('migrate:fresh')->assertSuccessful();
            RefreshDatabaseState::$migrated = false;
        });
    }

    #[TestWith(['quarter', 'january', false, 'locked'])]
    #[TestWith(['january', 'quarter', false, 'locked'])]
    #[TestWith(['january', 'february', false, 'posted'])]
    #[TestWith(['quarter', 'january', true, 'posted'])]
    public function test_a_second_settlement_uses_the_committed_period_only(string $first, string $second, bool $rollback, string $expected): void
    {
        $ids = $this->fixtures();
        $race = $this->race($ids, $first, $second, $rollback);
        $this->assertSame($expected, $race[1]['outcome']);
        $this->assertSame($second === 'february' ? 2 : 1, JournalEntry::where('type', 'vat_settlement')->count());
        $periods = app(VatPeriodLockService::class);
        $this->assertTrue($periods->isLocked($ids['org'], '2026-01-15'));
        $this->assertSame($second === 'february' || ($first === 'quarter' && ! $rollback), $periods->isLocked($ids['org'], '2026-02-15'));
    }

    #[TestWith(['reverse', 'close', 'unsettled'])]
    #[TestWith(['close', 'reverse', 'closed'])]
    public function test_closing_and_reversing_inside_the_same_year_cannot_both_succeed(string $first, string $second, string $expected): void
    {
        $ids = $this->fixtures('reverse');
        $race = $this->race($ids, $first, $second);
        $this->assertSame($expected, $race[1]['outcome']);
        $closed = $first === 'close';
        $this->assertSame($closed, Organization::findOrFail($ids['org'])->isFiscalYearClosed(2026));
        $this->assertSame($closed, JournalEntry::where('type', 'year_end_closing')->exists());
        $this->assertSame(! $closed, JournalEntry::findOrFail($ids['draft'])->is_posted);
        $this->assertSame($closed ? [] : ['Q1 2026'], app(VatPeriodLockService::class)->unsettledQuarters($ids['org'], '2026-01-01', '2026-12-31'));
    }

    #[TestWith(['pay'])]
    #[TestWith(['pay_again'])]
    public function test_only_one_payment_can_match_the_settlement(string $second): void
    {
        $ids = $this->fixtures('payment');
        $race = $this->race($ids, 'pay', $second);
        $this->assertSame('already matched', $race[1]['outcome']);
        $posted = JournalEntry::where('type', 'bank_match')->sole();
        $paid = BankTransaction::where('is_reconciled', true)->sole();
        $this->assertSame($ids['pay'], $paid->id);
        $this->assertSame($ids['settlement'], $paid->vat_settlement_journal_entry_id);
        $this->assertSame($posted->id, $paid->journal_entry_id);
        $this->assertSame('983.80', (string) $paid->bankAccount->balance);
    }

    public function test_a_reversal_in_progress_cannot_strand_a_concurrent_close(): void
    {
        $ids = $this->fixtures('reverse');
        $race = $this->race($ids, 'reverse_in_progress', 'close');
        $this->assertSame('unsettled', $race[1]['outcome']);
        $this->assertFalse(Organization::findOrFail($ids['org'])->isFiscalYearClosed(2026));
        $this->assertTrue(JournalEntry::findOrFail($ids['draft'])->is_posted);
        $this->assertFalse(JournalEntry::where('type', 'year_end_closing')->exists());
    }

    #[TestWith(['pay', 'reverse', false, 'posted', 'review'])]
    #[TestWith(['pay', 'reverse', true, 'posted', 'open'])]
    #[TestWith(['reverse', 'pay', false, 'unavailable', 'open'])]
    #[TestWith(['reverse', 'pay', true, 'posted', 'settled'])]
    public function test_paid_review_follows_the_commit_order_of_reversal_and_payment(
        string $first,
        string $second,
        bool $rollback,
        string $outcome,
        string $status,
    ): void {
        $ids = $this->fixtures('payment');
        $settlement = JournalEntry::findOrFail($ids['settlement']);
        $ids['draft'] = app(LedgerService::class)->reverseEntry($settlement, date: '2026-04-02')->id;
        $race = $this->race($ids, $first, $second, $rollback);
        $this->assertTrue($race[0]['waiting']);
        $this->assertSame($outcome, $race[1]['outcome']);
        $periods = app(VatPeriodLockService::class);
        $this->assertSame($status, $periods->status($ids['org'], '2026-01-01', '2026-03-31'));
        $this->assertSame($status === 'settled' ? [] : ['Q1 2026'], $periods->unsettledQuarters($ids['org'], '2026-01-01', '2026-12-31'));
        $bank = BankTransaction::findOrFail($ids['pay']);
        $paid = $status !== 'open';
        $this->assertSame($paid, $bank->is_reconciled);
        $this->assertSame($paid ? $ids['settlement'] : null, $bank->vat_settlement_journal_entry_id);
        $this->assertSame($paid ? '983.80' : '1000.00', $bank->bankAccount->balance);
        $this->assertSame((int) $paid, JournalEntry::where('type', 'bank_match')->count());
        $this->assertSame(JournalEntry::where('type', 'bank_match')->value('id'), $bank->journal_entry_id);
        $this->assertSame($status !== 'settled', JournalEntry::findOrFail($ids['draft'])->is_posted);
    }

    /** @return array<string,string> */
    private function fixtures(string $mode = 'post'): array
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Requires independent PostgreSQL sessions.');
        }

        $org = Organization::factory()->create(['currency' => 'CHF']);
        $ids = ['org' => $org->id, 'user' => User::factory()->create()->id, 'database' => DB::getDatabaseName()];
        foreach ([
            1020 => AccountType::Asset, 1170 => AccountType::Asset,
            2200 => AccountType::Liability, 2201 => AccountType::Liability,
            2900 => AccountType::Equity, 3000 => AccountType::Revenue,
            AccountCode::OPENING_BALANCE => AccountType::Equity,
        ] as $code => $type) {
            $accounts[$code] = Account::create([
                'organization_id' => $org->id, 'code' => (string) $code, 'name' => 'Synthetic '.$code, 'type' => $type->value,
                'is_active' => true,
            ])->id;
        }
        $rate = VatRate::create(['organization_id' => $org->id, 'name' => 'VAT', 'rate' => 8.10, 'code' => 'NORMAL']);
        $ledger = app(LedgerService::class);
        foreach (['2026-01-10', '2026-02-20'] as $date) {
            $sale = $ledger->postEntry($org->id, new JournalEntryData($date, 'SALE-'.$date, 'Synthetic sale', [
                new JournalLineData($accounts[1020], '108.10', '0.00'),
                new JournalLineData($accounts[3000], '0.00', '100.00'),
                new JournalLineData($accounts[2200], '0.00', '8.10'),
            ]));
            VatEntry::create([
                'journal_entry_id' => $sale->id, 'vat_rate_id' => $rate->id,
                'type' => VatEntryType::Output->value, 'base_amount' => '100.00', 'vat_amount' => '8.10',
            ]);
        }
        if ($mode !== 'post') {
            $settlement = app(PostVatSettlementAction::class)->execute($org->id, '2026-01-01', '2026-03-31');
            $ids['settlement'] = $settlement->id;
        }
        if ($mode === 'reverse') {
            $ids['draft'] = $ledger->reverseEntry($settlement, date: '2026-03-31')->id;
        }
        if ($mode === 'payment') {
            $bank = BankAccount::create([
                'organization_id' => $org->id, 'account_id' => $accounts[1020],
                'name' => 'Synthetic bank', 'iban' => 'CH9300762011623852957',
                'currency' => 'CHF', 'balance' => '1000.00',
            ]);
            foreach (['pay', 'pay_again'] as $name) {
                $ids[$name] = BankTransaction::create([
                    'bank_account_id' => $bank->id, 'date' => '2026-04-01', 'description' => 'Synthetic payment',
                    'amount' => '16.20', 'type' => BankTransactionType::Debit, 'reference' => $name,
                ])->id;
            }
        }

        return $ids;
    }

    /**
     * Both workers are real PHP processes. The first holds its transaction
     * until PostgreSQL reports the wait or the contender has already finished.
     *
     * @param  array<string,string>  $ids
     * @return array<int,array<string,mixed>>
     */
    protected function race(array $ids, string $first, string $second, bool $rollback = false): array
    {
        $path = storage_path('framework/testing/vat-'.Str::uuid());
        File::makeDirectory($path, 0700, true);
        try {
            $workers = Concurrency::driver('process')->run([
                static function () use ($ids, $first, $path, $rollback): array {
                    return VatSettlementConcurrencyTest::worker($ids, $first, $path, true, $rollback);
                },
                static function () use ($ids, $second, $path): array {
                    return VatSettlementConcurrencyTest::worker($ids, $second, $path, false, false);
                },
            ], timeout: 35);
            $this->assertNotSame($workers[0]['session'], $workers[1]['session']);
            $this->assertSame('posted', $workers[0]['outcome']);

            return $workers;
        } finally {
            File::deleteDirectory($path);
        }
    }

    /**
     * @param  array<string,string>  $ids
     * @return array<string,mixed>
     */
    public static function worker(array $ids, string $action, string $path, bool $first, bool $rollback): array
    {
        if (! app()->environment('testing') || DB::getDatabaseName() !== $ids['database']) {
            throw new RuntimeException('The race requires the isolated test database.');
        }
        $session = (int) DB::selectOne('SELECT pg_backend_pid() AS id')->id;
        $deadline = microtime(true) + 20;
        if (! $first) {
            while (! file_exists($path.'/open')) {
                self::pause($deadline);
            }
            file_put_contents($path.'/contender', (string) $session);
            try {
                return ['session' => $session, 'outcome' => self::act($ids, $action)];
            } finally {
                touch($path.'/done');
            }
        }

        DB::beginTransaction();
        try {
            $waiting = null;
            if ($action === 'reverse_in_progress') {
                // Pause after updating the draft but before recording the
                // posting event. This exercises both sides of the lock order.
                JournalEntry::updated(static function (JournalEntry $entry) use ($ids, $path, $deadline, &$waiting): void {
                    if ($entry->id === $ids['draft'] && $entry->is_posted) {
                        $waiting = self::awaitContender($path, $deadline);
                    }
                });
                $action = 'reverse';
            }
            $outcome = self::act($ids, $action);
            $waiting ??= self::awaitContender($path, $deadline);
            if ($rollback) {
                DB::rollBack();
            } else {
                DB::commit();
            }

            return ['session' => $session, 'outcome' => $outcome, 'waiting' => $waiting];
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }
    }

    private static function awaitContender(string $path, float $deadline): bool
    {
        touch($path.'/open');
        $waiting = false;
        while (! file_exists($path.'/done')) {
            if (file_exists($path.'/contender')) {
                $other = (int) file_get_contents($path.'/contender');
                $waiting = (bool) DB::selectOne('SELECT pg_backend_pid() = ANY(pg_blocking_pids(?)) AS waiting', [$other])->waiting;
                if ($waiting) {
                    break;
                }
            }
            self::pause($deadline);
        }

        return $waiting;
    }

    private static function pause(float $deadline): void
    {
        if (microtime(true) >= $deadline) {
            throw new RuntimeException('The other PostgreSQL session did not reach the barrier.');
        }
        usleep(10000);
    }

    /** @param array<string,string> $ids */
    private static function act(array $ids, string $action): string
    {
        try {
            $org = Organization::findOrFail($ids['org']);
            match ($action) {
                'quarter' => app(PostVatSettlementAction::class)->execute($org->id, '2026-01-01', '2026-03-31'),
                'january' => app(PostVatSettlementAction::class)->execute($org->id, '2026-01-01', '2026-01-31'),
                'february' => app(PostVatSettlementAction::class)->execute($org->id, '2026-02-01', '2026-02-28'),
                'reverse' => app(LedgerService::class)->postDraft(JournalEntry::findOrFail($ids['draft'])),
                'close' => app(YearEndClosingAction::class)->execute($org, [
                    'year' => 2026, 'closing_date' => '2026-12-31', 'reference' => 'YEAR-2026', 'result_account_code' => '2900',
                ], User::findOrFail($ids['user'])),
                'pay', 'pay_again' => app(ReconciliationService::class)->reconcileWithVatSettlement(
                    BankTransaction::findOrFail($ids[$action]), JournalEntry::findOrFail($ids['settlement'])
                ),
            };

            return 'posted';
        } catch (VatPeriodLockedException) {
            return 'locked';
        } catch (FiscalYearClosedException) {
            return 'closed';
        } catch (ReconciliationFailedException $e) {
            if ($e->getMessage() === __('app.vat_settlement_already_reconciled')) {
                return 'already matched';
            }
            if ($e->getMessage() === __('app.vat_settlement_not_available')) {
                return 'unavailable';
            }
            throw $e;
        } catch (QueryException $e) {
            // ProcessDriver cannot reconstruct a QueryException without its
            // bindings. Pass the SQLSTATE instead of the statement or values.
            throw new RuntimeException('SQLSTATE '.$e->getCode().' during '.$action);
        } catch (RuntimeException $e) {
            if ($e->getMessage() === __('app.fiscal_year_unsettled_vat', ['year' => 2026, 'periods' => 'Q1 2026'])) {
                return 'unsettled';
            }
            throw $e;
        }
    }
}
