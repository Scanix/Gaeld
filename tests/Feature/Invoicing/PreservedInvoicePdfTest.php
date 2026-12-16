<?php

namespace Tests\Feature\Invoicing;

use App\Domains\Accounting\Models\ArchiveAccessEvent;
use App\Domains\Accounting\Models\FiscalYear;
use App\Domains\Accounting\Models\IssuedDocumentFile;
use App\Domains\Accounting\Services\ArchivePackageService;
use App\Domains\Accounting\Services\IssuedDocumentPreservation;
use App\Domains\Contacts\Models\Contact;
use App\Domains\Invoicing\Enums\InvoiceStatus;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Organizations\Enums\Permission;
use App\Domains\Organizations\Models\Organization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Traits\WithAuthenticatedOrganization;

class PreservedInvoicePdfTest extends TestCase
{
    use RefreshDatabase, WithAuthenticatedOrganization;

    private Invoice $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrganization();
        Storage::fake('local');
        Mail::fake();
        $contact = Contact::factory()->for($this->org)->create(['email' => 'initial@example.test']);
        $this->invoice = Invoice::factory()->for($this->org)->for($contact, 'customer')->sent()->create([
            'issue_date' => '2026-04-21', 'due_date' => '2026-05-21',
            'customer_snapshot' => $contact->toInvoiceSnapshot(),
        ]);
    }

    private function preserve(string $pdf): IssuedDocumentFile
    {
        return app(IssuedDocumentPreservation::class)->store(
            $this->invoice, 'invoice_pdf', $pdf, $this->invoice->issue_date->toDateString(),
        );
    }

    private function url(IssuedDocumentFile $file): string
    {
        return route('invoices.preserved-pdfs.show', [$this->invoice, $file->id], false);
    }

    public function test_each_version_is_independently_readable_after_a_contact_change_without_reissuing_it(): void
    {
        $first = $this->preserve('%PDF-first');
        $second = $this->preserve('%PDF-second');
        $this->invoice->customer->update(['email' => 'updated@example.test']);
        $this->actAsOrg()->post(route('invoices.refreshCustomerSnapshot', $this->invoice), ['expected_recipient' => 'updated@example.test'])
            ->assertSessionHas('success');
        $this->assertNull($first->fiscal_year_id);
        $this->assertNull($second->fiscal_year_id);
        $this->assertDatabaseCount('fiscal_years', 0);
        $this->assertDatabaseCount('archive_packages', 0);
        $before = $this->invoice->refresh()->getRawOriginal();

        $props = $this->actAsOrg()->get(route('invoices.show', $this->invoice))->assertOk()->viewData('page')['props'];
        $this->assertSame([2, 1], array_column($props['preservedPdfs'], 'version'));
        $this->assertSame([$this->url($second), $this->url($first)], array_column($props['preservedPdfs'], 'url'));
        $this->assertSame($first->created_at->toIso8601String(), $props['preservedPdfs'][1]['date']);
        $this->assertSame(['version', 'date', 'url'], array_keys($props['preservedPdfs'][1]));
        $this->assertDatabaseMissing('archive_access_events', ['action' => 'document.version_viewed']);

        foreach ([[$first, '%PDF-first'], [$second, '%PDF-second']] as [$record, $bytes]) {
            $response = $this->actAsOrg()->get($this->url($record))->assertOk()
                ->assertHeader('Content-Type', 'application/pdf')
                ->assertHeader('X-Content-Type-Options', 'nosniff')
                ->assertHeader('Content-Disposition', 'inline; filename="preserved-copy-v'.$record->version.'.pdf"');
            $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
            $this->assertSame($bytes, $response->getContent());
            $event = ArchiveAccessEvent::where('organization_id', $this->org->id)->where('action', 'document.version_viewed')
                ->where('metadata->evidence_id', $record->id)->sole();
            $this->assertSame($this->user->id, $event->actor_id);
            $this->assertEquals([
                'snapshot_scope' => 'invoice', 'document_type' => 'invoice_pdf', 'document_id' => $this->invoice->id,
                'evidence_id' => $record->id, 'version' => $record->version,
            ], $event->metadata);
            $this->assertSame($bytes, Storage::disk('local')->get($record->storage_path));
        }

        $this->actAsOrg()->post(route('invoices.send', $this->invoice))->assertSessionHas('error', __('app.invoice_pdf_review_required'));
        $this->actAsOrg()->get(route('invoices.qr-pdf', $this->invoice))->assertSessionHas('error', __('app.invoice_pdf_review_required'));
        $this->assertSame(2, IssuedDocumentFile::count());
        $this->assertDatabaseCount('fiscal_years', 0);
        $this->assertDatabaseCount('archive_packages', 0);
        $this->assertDatabaseCount('archive_outbox', 0);
        $this->assertSame($before, $this->invoice->refresh()->getRawOriginal());
        Mail::assertNothingSent();
    }

    public function test_access_refusal_and_snapshot_refresh_only_affect_the_invoice_fiscal_period(): void
    {
        $prior = FiscalYear::factory()->for($this->org)->expired()->create([
            'name' => 'Prior', 'start_date' => '2024-07-01', 'end_date' => '2025-06-30',
        ]);
        $current = FiscalYear::factory()->for($this->org)->create([
            'name' => 'Current', 'start_date' => '2025-07-01', 'end_date' => '2026-06-30',
        ]);
        $file = $this->preserve('%PDF-readable');
        $ambiguous = $this->preserve('%PDF-ambiguous');
        ArchiveAccessEvent::where('metadata->evidence_id', $ambiguous->id)->sole()->replicate()->save();
        $this->invoice->customer->update(['email' => 'updated@example.test']);
        $legacy = ArchiveAccessEvent::create([
            'organization_id' => $this->org->id, 'action' => 'document.legacy_snapshot_refreshed', 'occurred_at' => now(),
            'metadata' => ['document_type' => 'invoice_pdf', 'document_id' => $this->invoice->id],
        ]);
        $service = app(ArchivePackageService::class);
        $other = $service->request($this->org, $prior);
        $initial = $service->request($this->org, $current);
        $this->assertContains($legacy->id, array_column($other->snapshot['archive_access_events'], 'id'));
        $this->assertContains($legacy->id, array_column($initial->snapshot['archive_access_events'], 'id'));

        $this->actAsOrg()->get($this->url($file))->assertOk();
        $this->actAsOrg()->get($this->url($ambiguous))->assertConflict();
        $this->actAsOrg()->post(route('invoices.refreshCustomerSnapshot', $this->invoice), ['expected_recipient' => 'updated@example.test'])
            ->assertSessionHas('success');
        $unaffected = $service->request($this->org, $prior);
        $this->assertSame($other->id, $unaffected->id);
        $this->assertSame($other->snapshot_sha256, $unaffected->snapshot_sha256);
        $updated = $service->request($this->org, $current);
        $this->assertSame($initial->version + 1, $updated->version);
        $this->assertSame($updated->id, $service->request($this->org, $current)->id);
        $this->assertEquals($initial->snapshot, $initial->fresh()->snapshot);
        $actions = collect($updated->snapshot['archive_access_events'])->where('metadata.snapshot_scope', 'invoice');
        $this->assertEqualsCanonicalizing([
            'document.version_viewed', 'document.version_blocked', 'document.legacy_snapshot_refreshed',
        ], $actions->pluck('action')->all());
        foreach ($actions as $event) {
            $this->assertSame($this->invoice->id, $event['metadata']['document_id']);
            $this->assertSame((string) $this->user->id, $event['actor_id']);
            $this->assertArrayNotHasKey('actor_identity', $event['metadata']);
        }
    }

    public function test_invoice_access_alone_cannot_list_or_open_copies(): void
    {
        $file = $this->preserve('%PDF-example');
        $this->user->syncRoles([]);
        $this->user->givePermissionTo(Permission::InvoicingView);
        $this->assertFalse($this->user->can('view', $file));
        $props = $this->actAsOrg()->get(route('invoices.show', $this->invoice))->assertOk()->viewData('page')['props'];
        $this->assertSame([], $props['preservedPdfs']);
        $this->actAsOrg()->get($this->url($file))->assertForbidden();
        $this->assertDatabaseMissing('archive_access_events', ['action' => 'document.version_viewed']);
    }

    public function test_accounting_access_alone_cannot_open_an_invoice_copy(): void
    {
        $file = $this->preserve('%PDF-example');
        $this->user->syncRoles([]);
        $this->user->givePermissionTo(Permission::AccountingView);
        $this->assertTrue($this->user->can('view', $file));
        $this->actAsOrg()->get($this->url($file))->assertForbidden();
        $this->assertDatabaseMissing('archive_access_events', ['action' => 'document.version_viewed']);
    }

    public function test_wrong_invoice_organization_document_type_and_unrecognized_ids_are_not_disclosed(): void
    {
        $file = $this->preserve('%PDF-example');
        $other = Invoice::factory()->for($this->org)->for($this->invoice->customer, 'customer')->sent()->create();
        $foreignOrg = Organization::factory()->create();
        $foreign = Invoice::factory()->for($foreignOrg)->for(Contact::factory()->for($foreignOrg), 'customer')->sent()->create();
        $this->actAsOrg()->get(route('invoices.preserved-pdfs.show', [$other, $file->id]))->assertNotFound();
        $this->actAsOrg()->get(route('invoices.preserved-pdfs.show', [$foreign, $file->id]))->assertNotFound();
        $this->actAsOrg()->get(route('invoices.preserved-pdfs.show', [$this->invoice, 'invalid']))->assertNotFound();
        foreach ([[$foreignOrg->id, 'invoice_pdf'], [$this->org->id, 'salary_slip_pdf']] as [$org, $type]) {
            $invalid = IssuedDocumentFile::withoutGlobalScopes()->create([
                ...$file->getAttributes(), 'id' => (string) Str::uuid(), 'organization_id' => $org, 'document_type' => $type,
                'fiscal_year_id' => null,
            ]);
            $this->actAsOrg()->get($this->url($invalid))->assertNotFound();
        }
        $this->assertDatabaseMissing('archive_access_events', ['action' => 'document.version_viewed']);
    }

    public function test_duplicate_receipt_blocks_only_the_ambiguous_copy(): void
    {
        $first = $this->preserve('%PDF-one');
        $second = $this->preserve('%PDF-two');
        $receipt = ArchiveAccessEvent::where('metadata->evidence_id', $first->id)->sole();
        $receipt->replicate()->save();
        $this->actAsOrg()->get($this->url($first))->assertConflict();
        $this->actAsOrg()->get($this->url($second))->assertOk()->assertContent('%PDF-two');
        $this->assertSame(1, ArchiveAccessEvent::where('action', 'document.version_blocked')->count());
    }

    public static function invalidEvidence(): array
    {
        return array_map(fn (string $name) => [$name], ['missing', 'other-document', 'other-type', 'wrong-hash', 'path', 'altered', 'broken', 'symlink', 'invalid-header']);
    }

    #[DataProvider('invalidEvidence')]
    public function test_missing_ambiguous_or_altered_material_fails_closed(string $reason): void
    {
        $disk = Storage::disk('local');
        $id = (string) Str::uuid();
        $path = 'archives/issued/'.$this->org->id.'/invoice_pdf/'.$this->invoice->id.'/'.$id.'.pdf';
        $bytes = $reason === 'invalid-header' ? 'untrusted' : '%PDF-one';
        $sha = hash('sha256', $bytes);
        $file = IssuedDocumentFile::create([
            'organization_id' => $this->org->id, 'document_id' => $this->invoice->id, 'id' => $id,
            'version' => 1, 'created_at' => now(), 'document_type' => 'invoice_pdf',
            'storage_path' => $reason === 'path' ? 'other.pdf' : $path, 'checksum_sha256' => $sha,
        ]);
        $disk->put('other.pdf', $bytes);
        if ($reason === 'symlink') {
            $disk->makeDirectory(dirname($path));
            symlink($disk->path('other.pdf'), $disk->path($path));
        } elseif ($reason !== 'broken') {
            $disk->put($path, $reason === 'altered' ? '%PDF-other' : $bytes);
        }
        if ($reason !== 'missing') {
            ArchiveAccessEvent::create([
                'organization_id' => $this->org->id, 'action' => 'document.version_preserved', 'occurred_at' => now(),
                'metadata' => [
                    'evidence_id' => $id,
                    'document_type' => $reason === 'other-type' ? 'salary_slip_pdf' : 'invoice_pdf',
                    'document_id' => $reason === 'other-document' ? 'different' : $this->invoice->id,
                    'sha256' => $reason === 'wrong-hash' ? str_repeat('a', 64) : $sha,
                ],
            ]);
        }
        $this->actAsOrg()->get($this->url($file))->assertConflict()
            ->assertContent(__('app.invoice_preserved_pdf_unverified'));
        $this->assertDatabaseMissing('archive_access_events', ['action' => 'document.version_viewed']);
        $this->assertDatabaseHas('archive_access_events', ['action' => 'document.version_blocked']);
        $this->assertSame(1, IssuedDocumentFile::count());
        Mail::assertNothingSent();
    }

    public function test_drafts_and_invoices_with_frozen_payment_details_keep_the_regular_delivery_flow(): void
    {
        $file = $this->preserve('%PDF-example');
        foreach ([InvoiceStatus::Sent, InvoiceStatus::Draft] as $status) {
            $this->invoice->update(['status' => $status, 'issued_payment_details' => $status === InvoiceStatus::Draft ? null : [
                'slip' => 'swiss_qr_bill', 'iban' => 'CH9300762011623852957', 'bic' => null, 'bank_name' => null,
            ]]);
            $props = $this->actAsOrg()->get(route('invoices.show', $this->invoice))->assertOk()->viewData('page')['props'];
            $this->assertSame([], $props['preservedPdfs']);
            $this->actAsOrg()->get($this->url($file))->assertNotFound();
        }
        $this->assertDatabaseMissing('archive_access_events', ['action' => 'document.version_viewed']);
        Mail::assertNothingSent();
    }
}
