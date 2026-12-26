<?php

namespace Tests\Feature\Banking;

use App\Domains\Accounting\Enums\AccountType;
use App\Domains\Accounting\Models\Account;
use App\Domains\Banking\Models\BankAccount;
use App\Domains\Banking\Parsers\Camt\Camt053Parser;
use App\Domains\Banking\Parsers\Camt\Camt054Parser;
use App\Domains\Banking\Parsers\CsvBankParser;
use App\Domains\Banking\Services\BankImportService;
use App\Domains\Organizations\Services\CurrentOrganization;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Security\SecurityTestCase;

class CamtAccountMatchTest extends SecurityTestCase
{
    private const ACCOUNT = 'CH0900000000000000001';

    private const QR = 'CH3130000000000000001';

    private const OTHER = 'CH7900000000000000002';

    private BankAccount $bank;

    protected function setUp(): void
    {
        parent::setUp();
        app(CurrentOrganization::class)->set($this->orgA);

        $ledger = Account::create([
            'organization_id' => $this->orgA->id,
            'code' => '1020',
            'name' => 'Synthetic ledger',
            'type' => AccountType::Asset->value,
        ]);
        $this->bank = $this->orgA->bankAccounts()->create([
            'account_id' => $ledger->id,
            'name' => 'Synthetic account',
            'currency' => 'CHF',
            'balance' => '10.00',
            'iban' => 'ch09 0000 0000 0000 0000 1',
        ]);
    }

    /** @param  list<?string>  $accounts */
    private function document(string $format, array $accounts): string
    {
        [$root, $unit] = $format === '053' ? ['BkToCstmrStmt', 'Stmt'] : ['BkToCstmrDbtCdtNtfctn', 'Ntfctn'];
        $xml = "<?xml version=\"1.0\"?><Document xmlns=\"urn:iso:std:iso:20022:tech:xsd:camt.{$format}.001.08\"><{$root}>";
        foreach ($accounts as $index => $iban) {
            $account = $iban === null ? '<Othr><Id>local</Id></Othr>' : "<IBAN>{$iban}</IBAN>";
            $xml .= "<{$unit}><Id>test-{$index}</Id><Acct><Id>{$account}</Id></Acct>"
                .'<Ntry><Amt Ccy="CHF">1.00</Amt><CdtDbtInd>CRDT</CdtDbtInd><BookgDt><Dt>2026-01-01</Dt></BookgDt>'
                ."<NtryDtls><TxDtls><Refs><EndToEndId>ref-{$index}</EndToEndId></Refs><RltdPties>"
                .'<DbtrAcct><Id><IBAN>'.self::OTHER.'</IBAN></Id></DbtrAcct>'
                .'<CdtrAcct><Id><IBAN>'.self::ACCOUNT.'</IBAN></Id></CdtrAcct>'
                ."</RltdPties></TxDtls></NtryDtls></Ntry></{$unit}>";
        }

        return $xml."</{$root}></Document>";
    }

    /** @return iterable<string, array{string, list<?string>, bool}> */
    public static function wrongStatements(): iterable
    {
        foreach (['053', '054'] as $format) {
            yield $format.' different account' => [$format, [self::OTHER], true];
            yield $format.' unconfigured QR' => [$format, [self::QR], true];
            yield $format.' other account last' => [$format, [self::ACCOUNT, self::OTHER], true];
            yield $format.' missing first account' => [$format, [null, self::OTHER], true];
            yield $format.' missing last account' => [$format, [self::OTHER, null], true];
            yield $format.' missing middle account' => [$format, [self::ACCOUNT, null, self::OTHER], true];
            yield $format.' mixed without configured identifiers' => [$format, [self::ACCOUNT, self::OTHER], false];
        }
    }

    /** @param  list<?string>  $accounts */
    #[DataProvider('wrongStatements')]
    public function test_import_rejects_conflicting_accounts_before_any_bank_write(string $format, array $accounts, bool $configured): void
    {
        if (! $configured) {
            $this->bank->update(['iban' => null]);
        }
        $writes = 0;
        DB::listen(function (QueryExecuted $query) use (&$writes): void {
            if (preg_match('/\b(insert into|update|delete from)\s+"?bank_(transactions|imports)\b/i', $query->sql)) {
                $writes++;
            }
        });

        try {
            app(BankImportService::class)->importCamtFile($this->bank, $this->document($format, $accounts), 'test.xml');
            $this->fail('A contradictory statement was imported.');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(__('app.camt_account_mismatch'), $e->getMessage());
        }
        $this->assertSame(0, $writes);
        $this->assertDatabaseCount('bank_imports', 0);
        $this->assertDatabaseCount('bank_transactions', 0);
        $this->assertSame('10.00', $this->bank->refresh()->balance);
    }

    public function test_both_formats_accept_the_explicit_pair_and_ignore_counterparties(): void
    {
        $this->bank->update(['qr_iban' => self::QR]);
        $xml = $this->document('053', [self::ACCOUNT, "ch31\u{00a0}3000 0000 0000 0000 1", null]);
        $service = app(BankImportService::class);
        $this->assertSame(3, $service->importCamtFile($this->bank, $xml, 'test.xml')->transaction_count);
        $this->assertSame(0, $service->importCamtFile($this->bank, $xml, 'repeat.xml')->transaction_count);

        $other = str_replace('ref-0', 'new-qr', $this->document('054', [self::QR]));
        $this->bank->update(['iban' => null]);
        $this->assertSame(1, $service->importCamtFile($this->bank, $other, 'notice.xml')->transaction_count);
    }

    public function test_a_single_identifier_without_a_configured_iban_remains_compatible(): void
    {
        $this->bank->update(['iban' => null]);
        $xml = $this->document('054', [self::OTHER, null, self::OTHER]);
        $this->assertSame(3, app(BankImportService::class)->importCamtFile($this->bank, $xml, 'test.xml')->transaction_count);
    }

    public function test_each_entry_keeps_its_own_iban_and_parser_reuse_clears_all_identifiers(): void
    {
        foreach (['053' => new Camt053Parser, '054' => new Camt054Parser] as $format => $parser) {
            $ibans = [self::ACCOUNT, null, self::QR];
            $parser->parse($this->document($format, $ibans));
            $this->assertSame([self::ACCOUNT, self::QR], $parser->getStatementIbans());
            $this->assertSame($ibans, array_column($parser->getEntries(), 'iban'));
            $parser->parse($this->document($format, [null]));
            $this->assertSame([], $parser->getStatementIbans());
            $this->assertNull($parser->getIban());
        }
    }

    public function test_prefixed_notification_checks_the_selected_account_even_with_a_matching_counterparty(): void
    {
        $xml = str_replace('xmlns=', 'xmlns:c=', $this->document('054', [self::OTHER]));
        $xml = (string) preg_replace('~<(/?)([A-Za-z])~', '<$1c:$2', $xml);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(__('app.camt_account_mismatch'));
        app(BankImportService::class)->importCamtFile($this->bank, $xml, 'prefixed.xml');
    }

    public function test_an_explicit_foreign_iban_even_without_transactions_blocks_the_file(): void
    {
        $xml = str_replace('</BkToCstmrStmt>', '<Stmt><Acct><Id><IBAN>'.self::OTHER.'</IBAN></Id></Acct></Stmt></BkToCstmrStmt>',
            $this->document('053', [self::ACCOUNT]));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(__('app.camt_account_mismatch'));
        app(BankImportService::class)->importCamtFile($this->bank, $xml, 'empty-section.xml');
    }

    public function test_an_additional_notification_cannot_hide_a_foreign_statement_account(): void
    {
        $notice = '<BkToCstmrDbtCdtNtfctn xmlns="urn:iso:std:iso:20022:tech:xsd:camt.054.001.08"><Ntfctn>'
            .'<Acct><Id><IBAN>'.self::OTHER.'</IBAN></Id></Acct></Ntfctn></BkToCstmrDbtCdtNtfctn>';
        $xml = str_replace('</Document>', $notice.'</Document>', $this->document('053', [self::ACCOUNT]));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(__('app.camt_account_mismatch'));
        app(BankImportService::class)->importCamtFile($this->bank, $xml, 'mixed.xml');
    }

    public function test_csv_detects_a_quoted_currency_header_after_a_byte_order_mark(): void
    {
        $url = "/reconciliation/{$this->bank->uuid}";
        $response = $this->actingAs($this->ownerA)->withSession(['current_organization_id' => $this->orgA->id])
            ->from($url)->post($url.'/import', [
                'camt_file' => UploadedFile::fake()->createWithContent('statement.csv', "\u{FEFF}\"Devise\";Date;Montant\nCHF;01.04.2026;100\nEUR;02.04.2026;50\n"),
                'csv_mapping' => ['date' => 1, 'amount' => 2, 'currency' => null],
                'csv_delimiter' => ';',
            ]);

        $response->assertRedirect($url)->assertSessionHas('error', __('app.csv_currency_mismatch'));
        $this->assertDatabaseCount('bank_imports', 0);
        $this->assertDatabaseCount('bank_transactions', 0);
    }

    public function test_csv_requires_distinct_columns_and_imports_a_tab_separated_statement(): void
    {
        $url = "/reconciliation/{$this->bank->uuid}";
        $this->actingAs($this->ownerA)->withSession(['current_organization_id' => $this->orgA->id]);
        $payload = [
            'camt_file' => UploadedFile::fake()->createWithContent('statement.csv', "Date\tMontant\tISO\n01.04.2026\t-1,234.50\tCHF\n"),
            'csv_delimiter' => 'tab',
        ];
        $this->from($url)->post($url.'/import', $payload)->assertSessionHasErrors('csv_mapping');
        $this->from($url)->post($url.'/import', $payload + ['csv_mapping' => ['date' => 0, 'amount' => 0]])
            ->assertSessionHasErrors('csv_mapping.amount');
        $this->assertDatabaseCount('bank_imports', 0);

        $this->from($url)->post($url.'/import', $payload + ['csv_mapping' => ['date' => 0, 'amount' => 1, 'currency' => 2]])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertDatabaseHas('bank_transactions', ['bank_account_id' => $this->bank->id, 'amount' => '1234.50', 'type' => 'debit']);
    }

    public function test_csv_rejects_a_malformed_amount_and_preserves_legacy_decimal_strings(): void
    {
        $mapping = ['date' => 0, 'amount' => 1, 'description' => null, 'reference' => null];
        $parser = new CsvBankParser;
        $parser->parse("Date;Amount\n01.04.2026;1'234.50\n02.04.2026;-1.234,50\n03.04.2026;100.00\n", $mapping, ';', 'EUR');
        $this->assertSame(['1234.5', '1234.5', '100'], array_column($parser->getEntries(), 'amount'));
        $this->assertSame(['EUR', 'EUR', 'EUR'], array_column($parser->getEntries(), 'currency'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(__('app.csv_invalid_amount', ['row' => 3]));
        $parser->parse("Date;Amount\n01.04.2026;1\n02.04.2026;12,3,4\n", $mapping, ';');
    }

    public function test_csv_preserves_local_statement_dates_and_currencies(): void
    {
        $csv = "Date,Amount,Currency\n2026-04-04,-100.00,EUR\n2026-04-05 13:15:00,-25.41,EUR\n2026-04-06T00:15:00+02:00,40.00,EUR\n";
        $mapping = ['date' => 0, 'amount' => 1, 'description' => null, 'reference' => null];
        $parser = new CsvBankParser;
        $parser->parse($csv, $mapping);
        $this->assertSame(['2026-04-04', '2026-04-05', '2026-04-06'], array_column($parser->getEntries(), 'date'));
        $this->assertSame(['EUR', 'EUR', 'EUR'], array_column($parser->getEntries(), 'currency'));

        $this->bank->update(['currency' => 'EUR']);
        $service = app(BankImportService::class);
        $this->assertSame(3, $service->importCsvFile($this->bank, $csv, 'test.csv', $mapping)->transaction_count);
        $this->assertSame(0, $service->importCsvFile($this->bank, $csv, 'again.csv', $mapping)->transaction_count);
    }

    public function test_csv_rejects_mixed_currencies_before_persisting_any_rows(): void
    {
        $csv = "CCY;Date;Amount\nCHF;01.04.2026;100\nEUR;02.04.2026;101\n";
        $mapping = ['date' => 1, 'amount' => 2, 'currency' => 0, 'description' => null, 'reference' => null];
        try {
            app(BankImportService::class)->importCsvFile($this->bank, $csv, 'mixed.csv', $mapping, ';');
            $this->fail('A foreign-currency row must block the whole import.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame(__('app.csv_currency_mismatch'), $exception->getMessage());
            $this->assertDatabaseCount('bank_imports', 0);
            $this->assertDatabaseCount('bank_transactions', 0);
        }
    }

    public function test_csv_does_not_silently_discard_an_invalid_timestamp(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(__('app.csv_invalid_date', ['row' => 3]));
        (new CsvBankParser)->parse("Date,Amount\n01.04.2026,1\n2026-04-02 25:35:10,2\n", [
            'date' => 0, 'amount' => 1, 'description' => null, 'reference' => null,
        ]);
    }

    public function test_formats_without_statement_ibans_remain_compatible(): void
    {
        $service = app(BankImportService::class);
        $camt = $this->document('053', [null]);
        $this->assertSame(1, $service->importCamtFile($this->bank, $camt, 'test.xml')->transaction_count);
        $csv = $service->importCsvFile($this->bank, "Date,Amount\n2026-01-02,2.00\n", 'test.csv',
            ['date' => 0, 'amount' => 1, 'description' => null, 'reference' => null]);
        $this->assertSame(1, $csv->transaction_count);
        $mt940 = $service->importMt940File($this->bank, ":20:TEST\n:61:260103C3,00NTRFEXAMPLE\n:86:TEST\n", 'test.sta');
        $this->assertSame(1, $mt940->transaction_count);
    }

    public function test_web_error_is_translated_without_identifying_either_account(): void
    {
        $messages = [];
        foreach (['fr', 'de', 'it', 'en'] as $locale) {
            $this->assertTrue(Lang::hasForLocale('app.camt_account_mismatch', $locale));
            $this->assertTrue(Lang::hasForLocale('app.camt_receipt_account_mismatch', $locale));
            $messages[] = __('app.camt_account_mismatch', [], $locale);
        }
        $this->assertCount(4, array_unique($messages));

        $url = "/reconciliation/{$this->bank->uuid}";
        $response = $this->actingAs($this->ownerA)->withSession(['current_organization_id' => $this->orgA->id])
            ->from($url)->post($url.'/import', [
                'camt_file' => UploadedFile::fake()->createWithContent('notice.xml', $this->document('054', [self::OTHER])),
            ]);
        $response->assertRedirect($url)->assertSessionHas('error', __('app.camt_account_mismatch'));
        $this->assertDatabaseCount('bank_imports', 0);
        $this->assertDatabaseCount('bank_transactions', 0);
    }

    public function test_api_never_replays_an_import_receipt_for_a_different_account(): void
    {
        $other = $this->orgA->bankAccounts()->create([
            'name' => 'Synthetic secondary',
            'currency' => 'CHF',
            'iban' => self::OTHER,
        ]);
        $token = $this->createApiToken($this->ownerA, $this->orgA);
        $xml = $this->document('053', [self::ACCOUNT]);
        $send = fn (BankAccount $bank) => $this->withToken($token)
            ->post("/api/v1/bank-accounts/{$bank->uuid}/imports/camt053", [
                'camt_file' => UploadedFile::fake()->createWithContent('test.xml', $xml),
            ]);

        $send($this->bank)->assertCreated();
        $send($other)->assertStatus(409)->assertJsonPath('code', 'idempotency_conflict')
            ->assertJsonPath('message', __('app.camt_receipt_account_mismatch'))
            ->assertJsonMissingPath('data')->assertDontSee($this->bank->uuid);
        $send($this->bank)->assertCreated()->assertJsonPath('data.bank_account_id', $this->bank->uuid);
        $this->assertDatabaseCount('bank_imports', 1);
        $this->assertDatabaseCount('bank_transactions', 1);
        $this->assertDatabaseCount('api_idempotency_keys', 1);
    }

    public function test_api_rejects_another_account_and_releases_the_key_for_a_corrected_file(): void
    {
        $token = $this->createApiToken($this->ownerA, $this->orgA);
        $url = "/api/v1/bank-accounts/{$this->bank->uuid}/imports/camt053";
        $send = fn (string $iban) => $this->withToken($token)->withHeader('Idempotency-Key', 'synthetic-camt')
            ->post($url, ['camt_file' => UploadedFile::fake()->createWithContent('test.xml', $this->document('053', [$iban]))]);

        $send(self::OTHER)->assertUnprocessable()->assertJsonPath('code', 'bank_import_invalid')
            ->assertJsonPath('message', __('app.camt_account_mismatch'))->assertDontSee(self::OTHER)->assertDontSee(self::ACCOUNT);
        $this->assertDatabaseCount('bank_imports', 0);
        $this->assertDatabaseCount('bank_transactions', 0);
        $this->assertDatabaseCount('api_idempotency_keys', 0);
        $send(self::ACCOUNT)->assertCreated();
        $send(self::ACCOUNT)->assertCreated();
        $this->assertDatabaseCount('bank_imports', 1);
        $this->assertDatabaseCount('bank_transactions', 1);
    }
}
