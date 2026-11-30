<?php

namespace Tests\Feature\Invoicing;

use App\Domains\Banking\Models\BankAccount;
use App\Domains\Contacts\Models\Contact;
use App\Domains\Invoicing\Actions\GenerateQrInvoicePdfAction;
use App\Domains\Invoicing\Enums\InvoicePaymentSlip;
use App\Domains\Invoicing\Enums\InvoiceStatus;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Invoicing\Models\InvoiceLine;
use App\Domains\Invoicing\Services\InvoiceBankAccountResolver;
use App\Domains\Invoicing\Services\InvoicePdfRenderer;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
        $invoice = $this->invoice('EUR');

        // Alphabetical among equally ranked EUR accounts.
        $this->assertTrue($this->resolver()->resolve($invoice)->is($this->swissEurAccount));
    }

    public function test_customer_default_account_wins_when_its_currency_matches(): void
    {
        $this->customer->update(['default_bank_account_id' => $this->eurAccount->id]);

        $eurInvoice = $this->invoice('EUR');
        $chfInvoice = $this->invoice('CHF');

        $this->assertTrue($this->resolver()->resolve($eurInvoice)->is($this->eurAccount));
        $this->assertTrue($this->resolver()->resolve($chfInvoice)->is($this->chfAccount));
    }

    public function test_inactive_customer_default_is_ignored(): void
    {
        $this->eurAccount->update(['is_active' => false]);
        $this->customer->update(['default_bank_account_id' => $this->eurAccount->id]);

        $this->assertTrue($this->resolver()->resolve($this->invoice('EUR'))->is($this->swissEurAccount));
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
