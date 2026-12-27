<?php

namespace Tests\Feature\Invoicing;

use App\Domains\Accounting\Enums\AccountType;
use App\Domains\Accounting\Models\Account;
use App\Domains\Accounting\Models\ExchangeRate;
use App\Domains\Accounting\Models\IssuedDocumentFile;
use App\Domains\Accounting\Services\ArchiveAccessLog;
use App\Domains\Accounting\Services\IssuedDocumentPreservation;
use App\Domains\Banking\Models\BankAccount;
use App\Domains\Contacts\Models\Contact;
use App\Domains\Invoicing\Actions\GenerateQrInvoicePdfAction;
use App\Domains\Invoicing\Enums\InvoicePaymentSlip;
use App\Domains\Invoicing\Enums\InvoicePdfTemplate;
use App\Domains\Invoicing\Enums\InvoiceStatus;
use App\Domains\Invoicing\Exceptions\InvalidInvoiceStateException;
use App\Domains\Invoicing\Exceptions\QrBillValidationException;
use App\Domains\Invoicing\Mail\InvoiceMail;
use App\Domains\Invoicing\Mail\InvoiceReminderMail;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Invoicing\Models\InvoiceLine;
use App\Domains\Invoicing\Services\InvoiceBankAccountResolver;
use App\Domains\Invoicing\Services\InvoiceMailerService;
use App\Domains\Invoicing\Services\InvoicePdfRenderer;
use Com\Tecnick\Pdf\Parser\Parser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use Tests\TestCase;
use Tests\Traits\WithAuthenticatedOrganization;

/**
 * Choosing the bank account that receives an invoice payment: per invoice,
 * per customer default and by invoice currency, plus the bank transfer
 * payment details printed for accounts outside the Swiss QR-bill scheme.
 */
class InvoiceBankAccountSelectionTest extends TestCase
{
    use RefreshDatabase, WithAuthenticatedOrganization;

    private BankAccount $chfAccount;

    private BankAccount $eurAccount;

    private BankAccount $swissEurAccount;

    private Contact $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrganization();

        $this->organization->update([
            'legal_name' => 'This Matters GmbH',
            'address' => 'Bahnhofstrasse 1',
            'postal_code' => '8001',
            'city' => 'Zürich',
            'country' => 'CH',
        ]);

        $this->chfAccount = $this->account('UBS CHF', 'CHF', ['iban' => 'CH9300762011623852957', 'is_default_for_invoicing' => true]);
        $this->eurAccount = $this->account('Revolut EUR', 'EUR', ['iban' => 'LT123250012345678901', 'bic' => 'REVOLT21', 'bank_name' => 'Revolut Bank UAB']);
        $this->swissEurAccount = $this->account('PostFinance EUR', 'EUR', ['iban' => 'CH5604835012345678009']);

        $this->customer = Contact::create([
            'organization_id' => $this->organization->id,
            'name' => 'Client GmbH',
            'address' => 'Hauptstrasse 5',
            'postal_code' => '10115',
            'city' => 'Berlin',
            'country' => 'DE',
        ]);
    }

    public function test_falls_back_to_the_organization_default_account(): void
    {
        $invoice = $this->invoice('CHF');

        $this->assertTrue($this->resolver()->resolve($invoice)->is($this->chfAccount));
        $this->assertSame(InvoicePaymentSlip::SwissQrBill, $this->resolver()->paymentSlip($invoice));
    }

    public function test_prefers_an_account_in_the_invoice_currency(): void
    {
        $invoice = $this->invoice('EUR', ['status' => InvoiceStatus::Draft]);

        // Alphabetical among equally ranked EUR accounts.
        $this->assertTrue($this->resolver()->resolve($invoice)->is($this->swissEurAccount));
    }

    public function test_customer_default_account_wins_when_its_currency_matches(): void
    {
        $this->customer->update(['default_bank_account_id' => $this->eurAccount->id]);

        $eurInvoice = $this->invoice('EUR', ['status' => InvoiceStatus::Draft]);
        $chfInvoice = $this->invoice('CHF', ['status' => InvoiceStatus::Draft]);

        $this->assertTrue($this->resolver()->resolve($eurInvoice)->is($this->eurAccount));
        $this->assertTrue($this->resolver()->resolve($chfInvoice)->is($this->chfAccount));
    }

    public function test_inactive_customer_default_is_ignored(): void
    {
        $this->eurAccount->update(['is_active' => false]);
        $this->customer->update(['default_bank_account_id' => $this->eurAccount->id]);

        $invoice = $this->invoice('EUR', ['status' => InvoiceStatus::Draft]);
        $this->assertTrue($this->resolver()->resolve($invoice)->is($this->swissEurAccount));
    }

    public function test_a_disabled_selection_cannot_supply_or_redirect_the_first_payment_pdf(): void
    {
        $this->createLedgerAccounts();
        $this->customer->update(['default_bank_account_id' => $this->swissEurAccount->id]);
        $invoice = $this->invoice('EUR', ['bank_account_id' => $this->eurAccount->id, 'status' => InvoiceStatus::Draft], withLine: true);
        $this->eurAccount->update(['is_active' => false]);

        $this->assertSame('', $this->resolver()->paymentIban($invoice));
        $this->actAsOrg()->post(route('invoices.finalize', $invoice))->assertSessionHasNoErrors();
        $this->assertSame(InvoiceStatus::Sent, $invoice->refresh()->status);
        $this->assertSame($this->eurAccount->id, $invoice->bank_account_id);
        $this->assertSame('', $invoice->issued_payment_details['iban']);
        $this->actAsOrg()->get(route('invoices.qr-pdf', $invoice))
            ->assertRedirect()->assertSessionHas('error', __('app.qr_iban_required'));
        $this->assertDatabaseMissing('issued_document_files', ['document_id' => $invoice->id]);

        $this->eurAccount->update(['is_active' => true]);
        $text = $this->downloadPdfText($invoice);
        $this->assertStringContainsString('LT12 3250 0123 4567 8901', $text);
        $this->assertStringNotContainsString('CH56 0483 5012 3456 7800 9', $text);
        $this->assertSame('LT123250012345678901', $invoice->refresh()->issued_payment_details['iban']);
    }

    public function test_a_deleted_selection_cannot_reappear_after_issuance_without_an_iban(): void
    {
        $invoice = $this->invoice('EUR', ['bank_account_id' => $this->eurAccount->id, 'status' => InvoiceStatus::Draft], withLine: true);
        $this->eurAccount->delete();

        $this->assertSame('', $this->resolver()->paymentIban($invoice));
        $invoice->update(['status' => InvoiceStatus::Sent, ...$this->resolver()->attributesForIssue($invoice)]);
        $this->assertSame('', $this->resolver()->paymentIban($invoice->refresh()));
        $this->assertSame('', $this->resolver()->attributesForIssue($invoice)['issued_payment_details']['iban']);
        $this->actAsOrg()->get(route('invoices.qr-pdf', $invoice))
            ->assertRedirect()->assertSessionHas('error', __('app.qr_iban_required'));
        $this->assertDatabaseMissing('issued_document_files', ['document_id' => $invoice->id]);
    }

    public function test_an_inaccessible_selection_never_falls_back_to_another_organization_or_account(): void
    {
        $foreign = BankAccount::factory()->create(['iban' => 'DE89370400440532013000', 'currency' => 'EUR', 'is_active' => true]);
        $this->assertNotSame($this->organization->id, $foreign->organization_id);
        $invoice = $this->invoice('EUR', ['status' => InvoiceStatus::Draft]);
        $invoice->bank_account_id = $foreign->id;

        $this->assertSame('', $this->resolver()->paymentIban($invoice));
        $invoice->fill(['status' => InvoiceStatus::Sent, ...$this->resolver()->attributesForIssue($invoice)]);
        $this->assertNull($this->resolver()->resolve($invoice));
        $this->assertSame('', $this->resolver()->paymentIban($invoice));
    }

    public function test_account_selected_on_the_invoice_wins(): void
    {
        $this->customer->update(['default_bank_account_id' => $this->swissEurAccount->id]);
        $invoice = $this->invoice('EUR', ['bank_account_id' => $this->eurAccount->id]);

        $this->assertTrue($this->resolver()->resolve($invoice)->is($this->eurAccount));
        $this->assertSame('LT123250012345678901', $this->resolver()->paymentIban($invoice));
        $this->assertSame(InvoicePaymentSlip::BankTransfer, $this->resolver()->paymentSlip($invoice));
    }

    public function test_legacy_invoice_qr_iban_is_kept_without_an_explicit_selection(): void
    {
        $invoice = $this->invoice('CHF', ['qr_iban' => 'CH4431999123000889012']);

        $this->assertSame('CH4431999123000889012', $this->resolver()->paymentIban($invoice));

        $invoice->update(['bank_account_id' => $this->chfAccount->id]);

        $this->assertSame('CH9300762011623852957', $this->resolver()->paymentIban($invoice->fresh()));
    }

    public function test_legacy_invoice_qr_iban_survives_new_foreign_customer_and_organization_defaults(): void
    {
        $invoice = $this->invoice('EUR', ['qr_iban' => 'CH4431999123000889012'], withLine: true);
        app(GenerateQrInvoicePdfAction::class)->execute($invoice, $this->organization);
        $this->customer->update(['default_bank_account_id' => $this->eurAccount->id]);
        $this->chfAccount->update(['is_default_for_invoicing' => false]);
        $this->eurAccount->update(['is_default_for_invoicing' => true]);

        $props = $this->actAsOrg()->get(route('invoices.show', $invoice))->assertOk()->viewData('page')['props'];
        $this->assertSame('CH4431999123000889012', $props['paymentIban']);
        $this->assertSame(InvoicePaymentSlip::SwissQrBill->value, $props['paymentSlip']);
        $this->assertNull($props['paymentAccount']);
        $text = $this->downloadPdfText($invoice);
        $this->assertStringContainsString('CH44 3199 9123 0008 8901 2', $text);
        $this->assertStringNotContainsString('LT12 3250 0123 4567 8901', $text);
        $this->assertNull($invoice->refresh()->issued_payment_details);
    }

    public function test_legacy_invoice_keeps_the_organization_default_instead_of_selecting_a_new_currency_match(): void
    {
        $invoice = $this->invoice('EUR', withLine: true);
        app(GenerateQrInvoicePdfAction::class)->execute($invoice, $this->organization);
        $this->assertSame('CH9300762011623852957', $this->resolver()->paymentIban($invoice));
        $this->customer->update(['default_bank_account_id' => $this->eurAccount->id]);

        $this->assertStringContainsString('CH93 0076 2011 6238 5295 7', $this->downloadPdfText($invoice));
        $this->assertNull($invoice->refresh()->issued_payment_details);
        $this->assertNull($invoice->bank_account_id);
    }

    public function test_issuing_before_bank_setup_freezes_only_the_first_successful_payment_pdf(): void
    {
        $this->createLedgerAccounts();
        foreach ([$this->eurAccount, $this->swissEurAccount, $this->chfAccount] as $account) {
            $account->update(['is_active' => false]);
        }
        $invoice = $this->invoice('CHF', ['status' => InvoiceStatus::Draft], withLine: true);
        $this->actAsOrg()->post(route('invoices.finalize', $invoice))->assertSessionHasNoErrors();
        $this->assertSame(InvoiceStatus::Sent, $invoice->refresh()->status);
        $this->assertSame('', $invoice->issued_payment_details['iban']);
        $action = app(GenerateQrInvoicePdfAction::class);

        try {
            $action->execute($invoice, $this->organization);
            $this->fail('A payment PDF needs a receiving account.');
        } catch (QrBillValidationException $exception) {
            $this->assertSame([__('app.qr_iban_required')], $exception->violations);
        }
        $this->assertDatabaseMissing('issued_document_files', ['document_id' => $invoice->id]);

        $this->chfAccount->update(['is_active' => true]);
        $stale = $invoice->fresh();
        $action->preview($invoice, $this->organization);
        $this->assertSame('', $invoice->refresh()->issued_payment_details['iban']);
        $this->assertStringContainsString('CH93 0076 2011 6238 5295 7', $this->downloadPdfText($invoice));
        $this->assertSame($this->chfAccount->id, $invoice->refresh()->bank_account_id);

        $this->chfAccount->update(['iban' => 'CH5604835012345678009']);
        $action->execute($stale, $this->organization);
        $this->assertSame('CH9300762011623852957', $invoice->refresh()->issued_payment_details['iban']);
        $this->assertStringContainsString('CH93 0076 2011 6238 5295 7', $this->downloadPdfText($invoice));
    }

    public function test_failed_preservation_does_not_freeze_new_bank_details(): void
    {
        $invoice = $this->invoice('CHF', ['issued_payment_details' => [
            'slip' => InvoicePaymentSlip::BankTransfer->value, 'iban' => '', 'bic' => null, 'bank_name' => null,
        ]], withLine: true);
        $this->mock(IssuedDocumentPreservation::class, function (MockInterface $mock): void {
            $mock->shouldReceive('store')->once()->andThrow(new \RuntimeException('Storage unavailable'));
        });

        try {
            app(GenerateQrInvoicePdfAction::class)->execute($invoice, $this->organization);
            $this->fail('The failure must propagate to the caller.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Storage unavailable', $exception->getMessage());
        }

        $this->assertNull($invoice->refresh()->bank_account_id);
        $this->assertSame('', $invoice->issued_payment_details['iban']);
    }

    public function test_draft_preview_uses_the_current_selection_after_reverting_an_issued_invoice(): void
    {
        $invoice = $this->invoice('EUR', ['bank_account_id' => $this->eurAccount->id], withLine: true);
        $invoice->update($this->resolver()->attributesForIssue($invoice));
        $invoice->update(['status' => InvoiceStatus::Draft, 'bank_account_id' => $this->swissEurAccount->id]);
        $this->assertStringContainsString('CH56 0483 5012 3456 7800 9', $this->downloadPdfText($invoice));
        $this->assertSame('LT123250012345678901', $invoice->refresh()->issued_payment_details['iban']);
    }

    public function test_swiss_iban_in_an_unsupported_currency_uses_bank_transfer(): void
    {
        $usdAccount = $this->account('UBS USD', 'USD', ['iban' => 'CH5604835012345678009']);
        $invoice = $this->invoice('USD', ['bank_account_id' => $usdAccount->id]);

        $this->assertSame(InvoicePaymentSlip::BankTransfer, $this->resolver()->paymentSlip($invoice));
    }

    public function test_bank_transfer_pdf_renders_without_a_swiss_qr_bill(): void
    {
        $invoice = $this->invoice('EUR', ['bank_account_id' => $this->eurAccount->id], withLine: true);

        $this->partialMock(InvoicePdfRenderer::class, function (MockInterface $mock): void {
            $mock->shouldReceive('renderBankTransferDetails')->once()->passthru();
        });

        $pdf = app(GenerateQrInvoicePdfAction::class)->execute($invoice, $this->organization, 'de');

        $this->assertStringStartsWith('%PDF-', $pdf);
    }

    public function test_bank_transfer_pdf_renders_for_currencies_without_epc_qr(): void
    {
        $usdAccount = $this->account('Wise USD', 'USD', ['iban' => 'GB33BUKB20201555555555']);
        $invoice = $this->invoice('USD', ['bank_account_id' => $usdAccount->id], withLine: true);

        $pdf = app(GenerateQrInvoicePdfAction::class)->execute($invoice, $this->organization, 'en');

        $this->assertStringStartsWith('%PDF-', $pdf);
    }

    public function test_eur_bank_transfer_uses_the_regular_iban_when_the_account_also_has_a_qr_iban(): void
    {
        $account = $this->account('Sparkasse EUR', 'EUR', [
            'iban' => 'DE89370400440532013000',
            'qr_iban' => 'CH4431999123000889012',
            'bic' => 'COBADEFFXXX',
        ]);
        $invoice = $this->invoice('EUR', ['bank_account_id' => $account->id], withLine: true);
        $invoice->update($this->resolver()->attributesForIssue($invoice));

        $this->assertSame(InvoicePaymentSlip::BankTransfer, $this->resolver()->paymentSlip($invoice));
        $this->assertSame('DE89370400440532013000', $this->resolver()->paymentIban($invoice));

        $epcPayload = app(InvoicePdfRenderer::class)
            ->epcQrPayload($invoice, $this->organization, $this->resolver()->paymentIban($invoice), $account->bic);
        $this->assertNotNull($epcPayload);
        $this->assertSame('DE89370400440532013000', explode("\n", $epcPayload)[6]);
        $this->assertStringNotContainsString('CH4431999123000889012', $epcPayload);

        $text = $this->downloadPdfText($invoice);
        $this->assertStringContainsString('DE89 3704 0044 0532 0130 00', $text);
        $this->assertStringNotContainsString('CH44 3199 9123 0008 8901 2', $text);
    }

    public function test_an_installation_with_the_original_bank_selection_migration_can_finalize_after_upgrade(): void
    {
        $this->createLedgerAccounts();
        $this->customer->update(['default_bank_account_id' => $this->eurAccount->id]);
        $invoice = $this->invoice('EUR', ['status' => InvoiceStatus::Draft], withLine: true);

        $repair = '2026_12_14_212224_repair_missing_issued_payment_details_on_invoices';
        $this->assertDatabaseHas('migrations', ['migration' => '2026_11_30_090000_add_invoice_bank_account_selection']);
        DB::table('migrations')->where('migration', $repair)->delete();
        Schema::dropColumns('invoices', 'issued_payment_details');
        $this->assertFalse(Schema::hasColumn('invoices', 'issued_payment_details'));

        $this->artisan('migrate', ['--path' => "database/migrations/{$repair}.php", '--force' => true])
            ->assertSuccessful();
        $this->assertTrue(Schema::hasColumn('invoices', 'issued_payment_details'));
        $this->assertNull($invoice->refresh()->issued_payment_details);
        $this->actAsOrg()->post(route('invoices.finalize', $invoice))->assertSessionHasNoErrors();
        $this->assertSame(InvoiceStatus::Sent, $invoice->refresh()->status);
        $this->assertSame('LT123250012345678901', $invoice->issued_payment_details['iban']);

        $migration = require database_path("migrations/{$repair}.php");
        $migration->down();
        $migration->up();
        $this->assertSame('LT123250012345678901', $invoice->refresh()->issued_payment_details['iban']);
        $this->assertStringContainsString('LT12 3250 0123 4567 8901', $this->downloadPdfText($invoice));
    }

    public function test_issued_invoice_keeps_its_payment_details_after_the_customer_default_changes(): void
    {
        $this->createLedgerAccounts();
        $this->customer->update(['default_bank_account_id' => $this->eurAccount->id]);
        $invoice = $this->invoice('EUR', ['status' => InvoiceStatus::Draft], withLine: true);

        $this->actAsOrg()->post(route('invoices.finalize', $invoice))->assertSessionHasNoErrors();
        $invoice->refresh();
        $this->assertSame(InvoiceStatus::Sent, $invoice->status);
        $this->assertSame($this->eurAccount->id, $invoice->bank_account_id);
        $this->assertStringContainsString('LT12 3250 0123 4567 8901', $this->downloadPdfText($invoice));

        $otherEurAccount = $this->account('Wise EUR', 'EUR', ['iban' => 'BE68539007547034']);
        $this->customer->update(['default_bank_account_id' => $otherEurAccount->id]);
        $this->eurAccount->delete();

        $text = $this->downloadPdfText($invoice->fresh());
        $this->assertStringContainsString('LT12 3250 0123 4567 8901', $text);
        $this->assertStringNotContainsString('BE68 5390 0754 7034', $text);
    }

    public function test_issued_invoice_keeps_its_payment_details_after_the_organization_default_changes(): void
    {
        $this->createLedgerAccounts();
        $invoice = $this->invoice('CHF', ['status' => InvoiceStatus::Draft], withLine: true);

        $this->actAsOrg()->post(route('invoices.finalize', $invoice))->assertSessionHasNoErrors();
        $this->assertSame($this->chfAccount->id, $invoice->refresh()->bank_account_id);
        $this->assertStringContainsString('CH93 0076 2011 6238 5295 7', $this->downloadPdfText($invoice));

        $this->chfAccount->update(['is_default_for_invoicing' => false]);
        $this->account('PostFinance CHF', 'CHF', ['iban' => 'CH5604835012345678009', 'is_default_for_invoicing' => true]);

        $text = $this->downloadPdfText($invoice->fresh());
        $this->assertStringContainsString('CH93 0076 2011 6238 5295 7', $text);
        $this->assertStringNotContainsString('CH56 0483 5012 3456 7800 9', $text);
    }

    public function test_draft_invoice_follows_the_current_default(): void
    {
        $invoice = $this->invoice('CHF', ['status' => InvoiceStatus::Draft]);
        $this->chfAccount->update(['is_default_for_invoicing' => false]);
        $postFinance = $this->account('PostFinance CHF', 'CHF', ['iban' => 'CH5604835012345678009', 'is_default_for_invoicing' => true]);

        $this->assertNull($invoice->bank_account_id);
        $this->assertTrue($this->resolver()->resolve($invoice)->is($postFinance));
    }

    public function test_issued_transfer_details_survive_edits_to_the_linked_account(): void
    {
        $this->createLedgerAccounts();
        $invoice = $this->invoice('EUR', ['status' => InvoiceStatus::Draft, 'bank_account_id' => $this->eurAccount->id], withLine: true);

        $this->actAsOrg()->post(route('invoices.finalize', $invoice))->assertSessionHasNoErrors();
        $this->eurAccount->update(['iban' => 'CH5604835012345678009', 'bic' => 'POFICHBEXXX', 'bank_name' => 'Edited Bank']);

        $invoice->refresh();
        $this->assertSame(InvoicePaymentSlip::BankTransfer, $this->resolver()->paymentSlip($invoice));
        $props = $this->actAsOrg()->get(route('invoices.show', $invoice))->assertOk()->viewData('page')['props'];
        $this->assertSame('Revolut Bank UAB', $props['paymentAccount']['bank_name']);
        $this->assertSame('LT123250012345678901', $props['paymentIban']);
        $text = $this->downloadPdfText($invoice);
        foreach (['LT12 3250 0123 4567 8901', 'REVOLT21', 'Revolut Bank UAB'] as $originalDetail) {
            $this->assertStringContainsString($originalDetail, $text);
        }
        $this->assertStringNotContainsString('Edited Bank', $text);
    }

    public function test_letter_footer_uses_the_selected_qr_iban(): void
    {
        $this->organization->update(['invoice_pdf_template' => InvoicePdfTemplate::Letter]);
        $account = $this->account('Selected CHF', 'CHF', [
            'iban' => 'CH5604835012345678009',
            'qr_iban' => 'CH4431999123000889012',
        ]);
        $invoice = $this->invoice('CHF', ['bank_account_id' => $account->id], withLine: true);
        $invoice->update($this->resolver()->attributesForIssue($invoice));

        $text = $this->downloadPdfText($invoice);

        $this->assertStringContainsString('IBAN CH44 3199 9123 0008 8901 2', $text);
        $this->assertGreaterThanOrEqual(2, substr_count($text, 'CH44 3199 9123 0008 8901 2'));
        $this->assertStringNotContainsString('CH56 0483 5012 3456 7800 9', $text);
    }

    public function test_invoice_can_be_created_with_a_bank_account(): void
    {
        $this->actAsOrg()->post(route('invoices.store'), [
            'customer_id' => $this->customer->id,
            'issue_date' => '2026-11-30',
            'due_date' => '2026-12-30',
            'currency' => 'EUR',
            'bank_account_id' => (string) $this->eurAccount->id,
            'lines' => [['description' => 'Consulting', 'quantity' => 1, 'unit_price' => 100]],
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('invoices', [
            'organization_id' => $this->organization->id,
            'customer_id' => $this->customer->id,
            'bank_account_id' => $this->eurAccount->id,
        ]);
    }

    public function test_invoice_update_can_reset_the_bank_account_to_automatic(): void
    {
        $invoice = $this->invoice('EUR', ['bank_account_id' => $this->eurAccount->id, 'status' => InvoiceStatus::Draft], withLine: true);

        $this->actAsOrg()->put(route('invoices.update', $invoice), [
            'customer_id' => $this->customer->id,
            'number' => $invoice->number,
            'issue_date' => '2026-11-30',
            'due_date' => '2026-12-30',
            'currency' => 'EUR',
            'bank_account_id' => '',
            'lines' => [['description' => 'Consulting', 'quantity' => 1, 'unit_price' => 100]],
        ])->assertSessionHasNoErrors();

        $this->assertNull($invoice->fresh()->bank_account_id);
    }

    public function test_bank_account_of_another_organization_is_rejected(): void
    {
        $foreign = BankAccount::factory()->create(['iban' => 'DE89370400440532013000', 'currency' => 'EUR']);

        $this->actAsOrg()->post(route('invoices.store'), [
            'customer_id' => $this->customer->id,
            'issue_date' => '2026-11-30',
            'due_date' => '2026-12-30',
            'currency' => 'EUR',
            'bank_account_id' => $foreign->id,
            'lines' => [['description' => 'Consulting', 'quantity' => 1, 'unit_price' => 100]],
        ])->assertSessionHasErrors('bank_account_id');
    }

    public function test_contact_default_bank_account_can_be_set_and_cleared(): void
    {
        $payload = ['type' => 'organization', 'name' => 'Client GmbH', 'country' => 'DE', 'currency' => 'EUR'];

        $this->actAsOrg()->put("/contacts/{$this->customer->uuid}", [
            ...$payload,
            'default_bank_account_id' => (string) $this->eurAccount->id,
        ])->assertSessionHasNoErrors();
        $this->assertSame($this->eurAccount->id, $this->customer->fresh()->default_bank_account_id);

        $this->actAsOrg()->put("/contacts/{$this->customer->uuid}", [
            ...$payload,
            'default_bank_account_id' => '',
        ])->assertSessionHasNoErrors();
        $this->assertNull($this->customer->fresh()->default_bank_account_id);
    }

    public function test_contact_rejects_a_bank_account_of_another_organization(): void
    {
        $foreign = BankAccount::factory()->create(['iban' => 'DE89370400440532013000', 'currency' => 'EUR']);

        $this->actAsOrg()->put("/contacts/{$this->customer->uuid}", [
            'type' => 'organization',
            'name' => 'Client GmbH',
            'default_bank_account_id' => $foreign->id,
        ])->assertSessionHasErrors('default_bank_account_id');
    }

    public function test_legacy_reprint_reuses_verified_bytes_when_no_bank_is_available(): void
    {
        Storage::fake('local');
        $invoice = $this->invoice('CHF', withLine: true);
        $url = route('invoices.qr-pdf', $invoice);
        $original = app(GenerateQrInvoicePdfAction::class)->execute($invoice, $this->organization);
        $this->assertStringStartsWith('%PDF-', $original);
        BankAccount::where('organization_id', $this->organization->id)->delete();

        $props = $this->actAsOrg()->get(route('invoices.show', $invoice))->assertOk()->viewData('page')['props'];
        $this->assertTrue($props['historicalPreview']);
        $this->assertTrue($props['hasPreservedPdf']);
        $this->assertNull($props['paymentIban']);
        $this->assertSame($original, $this->actAsOrg()->get($url)->assertOk()->getContent());
        $this->assertSame(1, IssuedDocumentFile::count());
        $this->assertNull($invoice->refresh()->issued_payment_details);
    }

    public function test_legacy_reprint_rejects_missing_or_altered_files_and_stale_invoice_lines(): void
    {
        Storage::fake('local');
        $invoice = $this->invoice('CHF', withLine: true);
        $url = route('invoices.qr-pdf', $invoice);
        $original = app(GenerateQrInvoicePdfAction::class)->execute($invoice, $this->organization);
        $path = IssuedDocumentFile::sole()->storage_path;
        Storage::disk('local')->delete($path);
        $this->actAsOrg()->get($url)->assertRedirect()->assertSessionHas('error', __('app.invoice_pdf_review_required'));
        Storage::disk('local')->put($path, '%PDF-altered');
        $this->actAsOrg()->get($url)->assertRedirect()->assertSessionHas('error');
        Storage::disk('local')->put($path, $original);
        $this->travel(2)->minutes();
        $invoice->lines()->firstOrFail()->update(['description' => 'A different service']);
        $this->actAsOrg()->get($url)->assertRedirect()->assertSessionHas('error');
        $this->assertSame(1, IssuedDocumentFile::count());
        $this->assertSame($original, Storage::disk('local')->get($path));
    }

    public function test_history_of_a_preserved_document_prevents_replacement_when_its_record_is_lost(): void
    {
        Storage::fake('local');
        $invoice = $this->invoice('CHF', withLine: true);
        $url = route('invoices.qr-pdf', $invoice);
        app(ArchiveAccessLog::class)->record(
            $this->organization->id, null, 'document.version_preserved', null,
            ['document_type' => 'invoice_pdf', 'document_id' => $invoice->id],
        );

        $this->actAsOrg()->get($url)->assertRedirect()->assertSessionHas('error', __('app.invoice_pdf_review_required'));
        $this->assertSame(0, IssuedDocumentFile::count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_legacy_invoice_without_evidence_can_be_viewed_but_is_never_regenerated_or_sent(): void
    {
        Mail::fake();
        Storage::fake('local');
        $this->customer->update(['email' => 'billing@example.test']);
        $invoice = $this->invoice('CHF', ['customer_snapshot' => $this->customer->toInvoiceSnapshot()], withLine: true);
        $send = route('invoices.send', $invoice);
        $this->actAsOrg()->post($send)->assertRedirect()->assertSessionHas('error', __('app.invoice_pdf_review_required'));
        $this->assertSame(0, IssuedDocumentFile::count());

        $props = $this->actAsOrg()->get(route('invoices.show', $invoice))->assertOk()->viewData('page')['props'];
        $this->assertTrue($props['historicalPreview']);
        $this->assertFalse($props['hasPreservedPdf']);
        $this->assertNull($props['paymentIban']);
        $this->assertNull($props['paymentAccount']);
        $this->actAsOrg()->get(route('invoices.qr-pdf', $invoice))->assertRedirect()
            ->assertSessionHas('error', __('app.invoice_pdf_review_required'));
        Mail::assertNothingSent();
        $this->assertSame(0, IssuedDocumentFile::count());
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertNull($invoice->refresh()->qr_reference);
    }

    public function test_status_change_preserves_the_pdf_and_requires_manual_review(): void
    {
        Storage::fake('local');
        $invoice = $this->invoice('CHF', withLine: true);
        $original = app(GenerateQrInvoicePdfAction::class)->execute($invoice, $this->organization);
        $path = IssuedDocumentFile::sole()->storage_path;
        $this->travel(2)->minutes();
        $invoice->update(['status' => InvoiceStatus::Paid]);
        $this->actAsOrg()->get(route('invoices.qr-pdf', $invoice))->assertRedirect()
            ->assertSessionHas('error', __('app.invoice_pdf_review_required'));
        $this->assertSame($original, Storage::disk('local')->get($path));
        $this->assertSame(1, IssuedDocumentFile::count());
    }

    public function test_evidence_of_a_previous_reminder_blocks_reconstruction_when_the_pdf_is_missing(): void
    {
        Storage::fake('local');
        $invoice = $this->invoice('CHF', ['reminder_count' => 1], withLine: true);
        $this->actAsOrg()->get(route('invoices.qr-pdf', $invoice))->assertRedirect()
            ->assertSessionHas('error', __('app.invoice_pdf_review_required'));
        $this->assertSame(0, IssuedDocumentFile::count());
    }

    public function test_refresh_refuses_an_omitted_or_invalid_changed_recipient_on_issued_invoices(): void
    {
        $this->customer->update(['email' => 'original@example.test']);
        $legacy = $this->invoice('CHF', ['customer_snapshot' => $this->customer->toInvoiceSnapshot()]);
        $modern = $this->invoice('CHF', ['customer_snapshot' => $this->customer->toInvoiceSnapshot()]);
        $modern->update($this->resolver()->attributesForIssue($modern));
        $this->customer->update(['email' => 'different@example.test']);
        foreach ([$legacy, $modern] as $invoice) {
            $refresh = route('invoices.refreshCustomerSnapshot', $invoice);
            $this->actAsOrg()->post($refresh)
                ->assertRedirect()->assertSessionHas('error', __('app.invoice_recipient_review_required'));
            $this->actAsOrg()->post($refresh, ['expected_recipient' => ['different@example.test']])
                ->assertRedirect()->assertSessionHas('error');
            $this->actAsOrg()->post($refresh, ['expected_recipient' => null])
                ->assertRedirect()->assertSessionHas('error', __('app.invoice_recipient_review_required'));
            $this->assertSame('original@example.test', $invoice->fresh()->customer_snapshot['email']);
        }
    }

    public function test_new_recipient_requires_an_explicit_refresh_with_the_displayed_address(): void
    {
        Mail::fake();
        Storage::fake('local');
        $this->customer->update(['email' => 'first@example.test']);
        $invoice = $this->invoice('CHF', ['customer_snapshot' => $this->customer->toInvoiceSnapshot()], withLine: true);
        $invoice->update($this->resolver()->attributesForIssue($invoice));
        $invoice->load('customer');
        $this->customer->update(['email' => 'new@example.test']);
        $send = route('invoices.send', $invoice);
        $refresh = route('invoices.refreshCustomerSnapshot', $invoice);
        $this->actAsOrg()->post($send)->assertSessionHas('error', __('app.invoice_recipient_review_required'));

        $this->actAsOrg()->post($refresh, ['expected_recipient' => 'first@example.test'])
            ->assertSessionHas('error', __('app.invoice_recipient_review_required'));
        $this->assertSame('first@example.test', $invoice->fresh()->customer_snapshot['email']);
        Mail::assertNothingSent();
        $this->assertSame(0, IssuedDocumentFile::count());

        $this->actAsOrg()->post($refresh, ['expected_recipient' => 'new@example.test'])
            ->assertSessionHas('success', __('app.invoice_customer_snapshot_refreshed'));
        $this->actAsOrg()->post($send)->assertSessionHas('success', __('app.invoice_sent'));
        Mail::assertSent(InvoiceMail::class, fn (InvoiceMail $mail) => $mail->hasTo('new@example.test'));
        $this->assertSame(1, IssuedDocumentFile::count());
    }

    public function test_a_same_second_legacy_contact_refresh_cannot_authorize_the_original_pdf(): void
    {
        $this->freezeSecond();
        Mail::fake();
        Storage::fake('local');
        $this->customer->update(['email' => 'first@example.test']);
        $invoice = $this->invoice('CHF', ['customer_snapshot' => $this->customer->toInvoiceSnapshot()], withLine: true);
        $original = app(GenerateQrInvoicePdfAction::class)->execute($invoice, $this->organization);
        $path = IssuedDocumentFile::sole()->storage_path;
        $this->customer->update(['email' => 'new@example.test']);
        $this->actAsOrg()->post(route('invoices.refreshCustomerSnapshot', $invoice), ['expected_recipient' => 'new@example.test'])
            ->assertSessionHas('success', __('app.invoice_customer_snapshot_refreshed'));
        $this->actAsOrg()->post(route('invoices.send', $invoice))->assertSessionHas('error', __('app.invoice_pdf_review_required'));
        $this->actAsOrg()->get(route('invoices.qr-pdf', $invoice))->assertSessionHas('error', __('app.invoice_pdf_review_required'));
        $this->assertSame($original, Storage::disk('local')->get($path));
        Mail::assertNothingSent();
        $this->assertSame(1, IssuedDocumentFile::count());
    }

    public function test_first_delivery_after_finalization_preserves_the_issued_pdf(): void
    {
        Mail::fake();
        Storage::fake('local');
        $this->createLedgerAccounts();
        $this->customer->update(['email' => 'customer@example.test']);
        $invoice = $this->invoice('CHF', ['status' => InvoiceStatus::Draft, 'customer_snapshot' => $this->customer->toInvoiceSnapshot()], withLine: true);
        $this->actAsOrg()->post(route('invoices.finalize', $invoice))->assertSessionHasNoErrors();
        $invoice->refresh();
        $this->assertNotNull($invoice->issued_payment_details);
        $props = $this->actAsOrg()->get(route('invoices.show', $invoice))->assertOk()->viewData('page')['props'];
        $this->assertFalse($props['historicalPreview']);
        app(InvoiceMailerService::class)->sendInvoice($invoice);
        Mail::assertSent(InvoiceMail::class, fn (InvoiceMail $mail) => $mail->hasTo('customer@example.test'));
        $this->assertSame(1, IssuedDocumentFile::count());
    }

    public function test_reminder_requires_the_recorded_recipient_and_never_attaches_an_unverified_pdf(): void
    {
        Mail::fake();
        Storage::fake('local');
        $this->customer->update(['email' => 'current@example.test']);
        $invoice = $this->invoice('CHF', ['due_date' => now()->subDay()], withLine: true);
        $url = route('invoices.reminder', $invoice);
        $this->actAsOrg()->post($url)->assertRedirect()->assertSessionHas('error', __('app.invoice_recipient_review_required'));
        $invoice->update(['customer_snapshot' => ['email' => 'previous@example.test']]);
        $this->actAsOrg()->post($url)->assertRedirect()->assertSessionHas('error', __('app.invoice_recipient_review_required'));
        Mail::assertNothingSent();
        $this->assertSame(0, (int) $invoice->refresh()->reminder_count);
        $this->assertNull($invoice->last_reminded_at);

        $invoice->update(['customer_snapshot' => $this->customer->toInvoiceSnapshot()]);
        app(InvoiceMailerService::class)->sendReminder($invoice);
        Mail::assertSent(InvoiceReminderMail::class, fn (InvoiceReminderMail $mail) => $mail->hasTo('current@example.test'));
        $this->assertSame(1, $invoice->refresh()->reminder_count);
        $this->assertSame(0, IssuedDocumentFile::count());
    }

    public function test_verified_legacy_invoice_may_be_resent_only_to_its_snapshot_email(): void
    {
        Mail::fake();
        Storage::fake('local');
        $this->customer->update(['email' => 'original@example.test']);
        $invoice = $this->invoice('CHF', ['customer_snapshot' => $this->customer->toInvoiceSnapshot()], withLine: true);
        $this->actAsOrg();
        app(GenerateQrInvoicePdfAction::class)->execute($invoice, $this->organization);
        $this->chfAccount->delete();
        app(InvoiceMailerService::class)->sendInvoice($invoice->fresh());
        Mail::assertSent(InvoiceMail::class, fn (InvoiceMail $mail) => $mail->hasTo('original@example.test'));
        $this->assertSame(1, IssuedDocumentFile::count());
    }

    public function test_legacy_pdf_cannot_be_sent_to_a_changed_address(): void
    {
        Mail::fake();
        Storage::fake('local');
        $this->customer->update(['email' => 'first@example.test']);
        $invoice = $this->invoice('CHF', ['customer_snapshot' => $this->customer->toInvoiceSnapshot()], withLine: true);
        $this->actAsOrg();
        app(GenerateQrInvoicePdfAction::class)->execute($invoice, $this->organization);
        $this->customer->update(['email' => 'new@example.test']);

        try {
            app(InvoiceMailerService::class)->sendInvoice($invoice->fresh());
            $this->fail('A different recipient cannot receive a legacy invoice without review.');
        } catch (InvalidInvoiceStateException $error) {
            $this->assertSame(409, $error->getCode());
        }
        Mail::assertNothingSent();
        $this->assertSame(1, IssuedDocumentFile::count());
    }

    public function test_an_ambiguous_legacy_invoice_is_neither_regenerated_nor_sent(): void
    {
        Mail::fake();
        Storage::fake('local');
        $this->customer->update(['email' => 'invoice@example.test']);
        $invoice = $this->invoice('CHF', ['customer_snapshot' => $this->customer->toInvoiceSnapshot()], withLine: true);
        $url = route('invoices.qr-pdf', $invoice);
        app(GenerateQrInvoicePdfAction::class)->execute($invoice, $this->organization);
        app(IssuedDocumentPreservation::class)->store($invoice, 'invoice_pdf', '%PDF-second', '2026-11-30');
        $this->actAsOrg()->get($url)->assertRedirect()->assertSessionHas('error');
        try {
            app(InvoiceMailerService::class)->sendInvoice($invoice->fresh());
            $this->fail('An ambiguous invoice may not be sent.');
        } catch (InvalidInvoiceStateException $error) {
            $this->assertSame(409, $error->getCode());
        }
        $this->assertSame(2, IssuedDocumentFile::count());
        Mail::assertNothingSent();
    }

    /** Downloads the invoice PDF and returns the text drawn on its pages. */
    private function downloadPdfText(Invoice $invoice): string
    {
        $response = $this->actAsOrg()->get(route('invoices.qr-pdf', $invoice));
        $response->assertOk();
        $pdf = (string) $response->getContent();
        $this->assertStringStartsWith('%PDF-', $pdf);

        [, $objects] = (new Parser)->parse($pdf);
        $text = '';
        foreach ($objects as $object) {
            foreach ($object as $token) {
                if ($token[0] === 'stream' && preg_match_all('/\(([^()]*)\) Tj/', $token[3][0], $cells)) {
                    $text .= implode(' ', $cells[1]).' ';
                }
            }
        }

        return $text;
    }

    private function createLedgerAccounts(): void
    {
        foreach ([['1100', 'Accounts Receivable', AccountType::Asset], ['3000', 'Revenue', AccountType::Revenue]] as [$code, $name, $type]) {
            Account::create([
                'organization_id' => $this->organization->id,
                'code' => $code,
                'name' => $name,
                'type' => $type->value,
            ]);
        }

        ExchangeRate::create([
            'organization_id' => $this->organization->id,
            'currency_from' => 'EUR',
            'currency_to' => 'CHF',
            'rate' => '0.94000000',
            'date' => '2026-11-01',
            'source' => 'manual',
        ]);
    }

    private function resolver(): InvoiceBankAccountResolver
    {
        return app(InvoiceBankAccountResolver::class);
    }

    /** @param  array<string, mixed>  $attributes */
    private function account(string $name, string $currency, array $attributes = []): BankAccount
    {
        return BankAccount::create([
            'organization_id' => $this->organization->id,
            'name' => $name,
            'currency' => $currency,
            'is_active' => true,
            ...$attributes,
        ]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function invoice(string $currency, array $attributes = [], bool $withLine = false): Invoice
    {
        static $sequence = 1;

        $invoice = Invoice::create([
            'organization_id' => $this->organization->id,
            'customer_id' => $this->customer->id,
            'number' => 'INV-BANK-'.$sequence++,
            'status' => InvoiceStatus::Sent,
            'issue_date' => '2026-11-30',
            'due_date' => '2026-12-30',
            'currency' => $currency,
            'subtotal' => '100.00',
            'vat_amount' => '0.00',
            'total' => '100.00',
            ...$attributes,
        ]);

        if ($withLine) {
            InvoiceLine::create([
                'invoice_id' => $invoice->id,
                'description' => 'Consulting',
                'quantity' => '1.00',
                'unit_price' => '100.00',
                'amount' => '100.00',
                'sort_order' => 0,
            ]);
        }

        return $invoice;
    }
}
