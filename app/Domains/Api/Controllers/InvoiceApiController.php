<?php

namespace App\Domains\Api\Controllers;

use App\Domains\Accounting\Models\VatRate;
use App\Domains\Api\Requests\RecordPaymentApiRequest;
use App\Domains\Api\Requests\StoreInvoiceApiRequest;
use App\Domains\Api\Requests\UpdateInvoiceApiRequest;
use App\Domains\Api\Resources\InvoiceResource;
use App\Domains\Api\Services\ExternalReferenceUpsert;
use App\Domains\Api\Support\ExternalReference;
use App\Domains\Contacts\Models\Contact;
use App\Domains\Invoicing\Actions\CancelInvoiceAction;
use App\Domains\Invoicing\Actions\CreateCreditNoteAction;
use App\Domains\Invoicing\Actions\CreateInvoiceAction;
use App\Domains\Invoicing\Actions\DeleteInvoiceAction;
use App\Domains\Invoicing\Actions\FinalizeInvoiceAction;
use App\Domains\Invoicing\Actions\RecordPaymentAction;
use App\Domains\Invoicing\Actions\UpdateInvoiceAction;
use App\Domains\Invoicing\DTOs\CreateInvoiceData;
use App\Domains\Invoicing\DTOs\InvoiceLineData;
use App\Domains\Invoicing\DTOs\RecordPaymentData;
use App\Domains\Invoicing\DTOs\UpdateInvoiceData;
use App\Domains\Invoicing\Exceptions\InvalidInvoiceStateException;
use App\Domains\Invoicing\Exceptions\InvalidPaymentException;
use App\Domains\Invoicing\Exceptions\UnverifiedInvoiceRecipientException;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Invoicing\Models\InvoiceLine;
use App\Domains\Invoicing\Queries\InvoiceQuery;
use App\Domains\Invoicing\Services\InvoiceMailerService;
use App\Domains\Invoicing\Services\InvoiceNumberGenerator;
use App\Domains\Invoicing\Support\InvoiceWriteGuard;
use App\Domains\Organizations\Services\CurrentOrganization;
use App\Http\Controllers\Controller;
use App\Support\Contracts\OrganizationQuotaResolver;
use App\Support\Money;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * @group Invoices
 *
 * CRUD operations on invoices. Invoices support line items, VAT rates, and payment tracking.
 */
class InvoiceApiController extends Controller
{
    /**
     * List invoices
     *
     * Returns a paginated list of invoices for the current organisation.
     *
     * @queryParam page integer Page number. Example: 1
     * @queryParam sort string Sort field. Allowed: `issue_date`, `due_date`, `total`, `number`, `status`. Prefix with `-` for descending. Example: -issue_date
     * @queryParam filter[status] string Filter by status (e.g. `draft`, `sent`, `paid`). Example: sent
     * @queryParam filter[type] string Filter by type (e.g. `invoice`, `credit_note`). Example: invoice
     * @queryParam search string Search by invoice number or customer name. Example: INV-2025
     *
     * @response 200 scenario="Success" {"data":[{"id":"9c8f...","number":"INV-2025-001","status":"sent","type":"invoice","related_invoice_id":null,"customer":{"id":"9c8f...","type":"company","name":"ACME GmbH"},"issue_date":"2025-01-15","due_date":"2025-02-14","subtotal":"1000.00","vat_amount":"81.00","total":"1081.00","currency":"CHF","notes":null,"payment_terms":"30 days net","amount_paid":"0.00","amount_due":"1081.00","lines":[],"payments":[],"created_at":"2025-01-15T10:00:00.000000Z","updated_at":"2025-01-15T10:00:00.000000Z","external_source":"shop","external_id":"invoice-937","customer_reference":"ACCOUNTS-7","purchase_order_reference":"PO-1032","delivery_reference":"DEL-88"}],"links":{"first":"...","last":"...","prev":null,"next":"..."},"meta":{"current_page":1,"from":1,"last_page":1,"per_page":20,"to":1,"total":1}}
     *
     * @queryParam external_source string External system name. Example: shopify
     * @queryParam external_id string Exact identifier from that system. Example: order-12345
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Invoice::class);

        $query = InvoiceQuery::filtered($request);
        ExternalReference::filter($query, $request);
        $invoices = $query->paginate(20)->withQueryString();

        return InvoiceResource::collection($invoices);
    }

    /**
     * Show invoice
     *
     * Returns a single invoice with its customer, line items, and payments.
     *
     * @urlParam invoice string required The UUID of the invoice. Example: 9c8f1a2b-3c4d-5e6f-7a8b-9c0d1e2f3a4b
     *
     * @response 200 scenario="Success" {"data":{"id":"9c8f...","number":"INV-2025-001","status":"sent","type":"invoice","related_invoice_id":null,"customer":{"id":"9c8f...","type":"company","name":"ACME GmbH","email":"info@acme.ch"},"issue_date":"2025-01-15","due_date":"2025-02-14","subtotal":"1000.00","vat_amount":"81.00","total":"1081.00","currency":"CHF","notes":null,"payment_terms":"30 days net","amount_paid":"0.00","amount_due":"1081.00","lines":[{"id":"uuid","description":"Consulting","quantity":"10.00","unit_price":"100.00","amount":"1000.00","vat_rate_id":"uuid","vat_amount":"81.00","sort_order":1}],"payments":[],"created_at":"2025-01-15T10:00:00.000000Z","updated_at":"2025-01-15T10:00:00.000000Z","external_source":"shop","external_id":"invoice-937","customer_reference":"ACCOUNTS-7","purchase_order_reference":"PO-1032","delivery_reference":"DEL-88"}}
     * @response 404 scenario="Not found" {"message":"No query results for model [Invoice]."}
     */
    public function show(Invoice $invoice): InvoiceResource
    {
        $this->authorize('view', $invoice);

        $invoice->load(['customer', 'lines.vatRate', 'payments', 'journalEntry']);

        return new InvoiceResource($invoice);
    }

    /**
     * Create invoice
     *
     * Creates a new invoice with line items. The invoice starts in `draft` status.
     *
     * @bodyParam customer_id string required UUID of an existing customer. Example: 9c8f1a2b-3c4d-5e6f-7a8b-9c0d1e2f3a4b
     * @bodyParam number string Optional invoice number (auto-generated if omitted). Example: INV-2025-042
     * @bodyParam issue_date string required Date in YYYY-MM-DD format. Example: 2025-01-15
     * @bodyParam due_date string Date in YYYY-MM-DD format, must be ≥ issue_date. Example: 2025-02-14
     * @bodyParam currency string ISO 4217 currency code. Example: CHF
     * @bodyParam customer_reference string Customer reference printed on the invoice (up to 120 characters).
     * @bodyParam purchase_order_reference string Purchase-order reference printed on the invoice (up to 120 characters).
     * @bodyParam delivery_reference string Delivery reference printed on the invoice (up to 120 characters).
     * @bodyParam notes string Notes displayed on the invoice.
     * @bodyParam payment_terms string Payment terms text. Example: 30 days net
     * @bodyParam lines object[] required At least one line item.
     * @bodyParam lines[].description string required Line description. Example: Consulting services
     * @bodyParam lines[].quantity number required Quantity (min 0.01). Example: 10
     * @bodyParam lines[].unit_price number required Unit price (min 0). Example: 100.00
     * @bodyParam lines[].discount_percent number Per-line discount in percent (0–100). Example: 10
     * @bodyParam lines[].unit string Unit of measure as UN/ECE Rec. 20 code: H87 (piece), HUR (hour), MIN, DAY, WEE, MON, ANN, LS (lump sum), KMT, MTR, MTK, KGM, LTR. Example: HUR
     * @bodyParam lines[].vat_rate_id string UUID of a VAT rate in your organisation.
     *
     * @response 201 scenario="Created" {"data":{"id":"9c8f...","number":"INV-2025-042","status":"draft","type":"invoice","total":"1081.00","currency":"CHF","created_at":"2025-01-15T10:00:00.000000Z","updated_at":"2025-01-15T10:00:00.000000Z","external_source":"shop","external_id":"invoice-937","customer_reference":"ACCOUNTS-7","purchase_order_reference":"PO-1032","delivery_reference":"DEL-88"}}
     * @response 422 scenario="Validation error" {"message":"The given data was invalid.","errors":{"customer_id":["The customer id field is required."]}}
     */
    public function store(
        StoreInvoiceApiRequest $request,
        CreateInvoiceAction $action,
        CurrentOrganization $currentOrg,
        InvoiceNumberGenerator $numberGenerator,
        OrganizationQuotaResolver $quotaResolver,
    ): JsonResponse {
        $this->authorize('create', Invoice::class);

        return DB::transaction(fn () => $this->createInvoice($request->validated(), $action, $currentOrg, $numberGenerator, $quotaResolver));
    }

    /** @param  array<string, mixed>  $validated */
    private function createInvoice(
        array $validated,
        CreateInvoiceAction $action,
        CurrentOrganization $currentOrg,
        InvoiceNumberGenerator $numberGenerator,
        OrganizationQuotaResolver $quotaResolver,
    ): JsonResponse {
        $orgId = $currentOrg->id();
        InvoiceWriteGuard::authorize($orgId, 'create');
        $monthlyKey = 'invoices_monthly:'.$orgId.':'.now()->format('Y-m');
        $limit = $quotaResolver->maxInvoicesPerMonth($currentOrg->get());

        if ($limit !== -1) {
            Cache::add($monthlyKey, 0, now()->startOfMonth()->addMonth());
            $newCount = Cache::increment($monthlyKey);
            if ($newCount > $limit) {
                Cache::decrement($monthlyKey);

                return $this->apiError(__('app.invoice_monthly_limit_reached'), 'invoice_monthly_limit_reached', 429);
            }
        }

        $validated['organization_id'] = $orgId;

        $shouldAutoGenerateNumber = empty($validated['number']);
        $maxAttempts = $shouldAutoGenerateNumber ? 3 : 1;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $payload = $validated;

            if ($shouldAutoGenerateNumber) {
                $payload['number'] = $numberGenerator->next($currentOrg->id());
            }

            // Resolve customer UUID to internal integer FK
            if (isset($payload['customer_id'])) {
                $payload['customer_id'] = Contact::where('uuid', $payload['customer_id'])
                    ->where('organization_id', $currentOrg->id())
                    ->value('id');
            }

            // Resolve vat_rate_id UUIDs to internal integer FKs in lines
            if (isset($payload['lines'])) {
                $payload['lines'] = $this->resolveLineVatRateUuids($payload['lines'], $currentOrg->id());
            }

            try {
                $dto = CreateInvoiceData::fromArray($payload);
                $invoice = $action->execute($dto);

                return (new InvoiceResource($invoice->load(['customer', 'lines.vatRate'])))
                    ->response()
                    ->setStatusCode(201);
            } catch (QueryException $exception) {
                if (! $shouldAutoGenerateNumber || ! $this->isInvoiceNumberConflict($exception) || $attempt === $maxAttempts) {
                    if ($limit !== -1) {
                        Cache::decrement($monthlyKey);
                    }
                    throw $exception;
                }
            }
        }

        if ($limit !== -1) {
            Cache::decrement($monthlyKey);
        }

        throw new \RuntimeException('Unable to create invoice after retrying invoice number generation.');
    }

    /**
     * Create or update a draft invoice by its external reference
     *
     * Supply the invoice creation payload and both reference fields.
     *
     * @bodyParam external_source string required External system name, up to 100 characters. Example: shopify
     * @bodyParam external_id string required External identifier, up to 255 characters. Example: order-12345
     *
     * @response 200 scenario="Updated" {"data":{"id":"9c8f1b2a-3d4e-4f67-8901-abcdef123456","external_source":"shopify","external_id":"order-12345"}}
     * @response 201 scenario="Created" {"data":{"id":"9c8f1b2a-3d4e-4f67-8901-abcdef123456","external_source":"shopify","external_id":"order-12345"}}
     * @response 409 scenario="Reserved reference" {"message":"This external reference is reserved.","code":"external_reference_conflict"}
     * @response 403 scenario="Insufficient permission" {"message":"This action is unauthorized."}
     */
    public function upsert(
        StoreInvoiceApiRequest $request,
        CurrentOrganization $organization,
        ExternalReferenceUpsert $upsert,
        CreateInvoiceAction $create,
        UpdateInvoiceAction $update,
        InvoiceNumberGenerator $numbers,
        OrganizationQuotaResolver $quota,
    ): JsonResponse {
        return $upsert->execute($request, $organization->id(), Invoice::withTrashed(), function (?Invoice $invoice) use ($request, $organization, $create, $update, $numbers, $quota): JsonResponse {
            $payload = $request->validated();
            if ($invoice === null) {
                return $this->createInvoice($payload, $create, $organization, $numbers, $quota);
            }

            return $this->updateInvoice($payload, $invoice, $update, $organization, preserveMatchingLines: true)->response();
        });
    }

    /**
     * Update invoice
     *
     * Updates an existing invoice. Only draft invoices can be modified.
     *
     * @urlParam invoice string required The UUID of the invoice. Example: 9c8f1a2b-3c4d-5e6f-7a8b-9c0d1e2f3a4b
     *
     * @bodyParam customer_id string UUID of an existing customer.
     * @bodyParam issue_date string Date in YYYY-MM-DD format.
     * @bodyParam due_date string Date in YYYY-MM-DD format.
     * @bodyParam currency string ISO 4217 currency code.
     * @bodyParam customer_reference string Customer reference printed on the invoice (up to 120 characters).
     * @bodyParam purchase_order_reference string Purchase-order reference printed on the invoice (up to 120 characters).
     * @bodyParam delivery_reference string Delivery reference printed on the invoice (up to 120 characters).
     * @bodyParam notes string Notes displayed on the invoice.
     * @bodyParam payment_terms string Payment terms text.
     * @bodyParam lines object[] Line items (replaces all existing lines).
     * @bodyParam lines[].description string required Line description.
     * @bodyParam lines[].quantity number required Quantity (min 0.01).
     * @bodyParam lines[].unit_price number required Unit price (min 0).
     * @bodyParam lines[].discount_percent number Per-line discount in percent (0–100).
     * @bodyParam lines[].unit string Unit of measure as UN/ECE Rec. 20 code (see store).
     * @bodyParam lines[].vat_rate_id string UUID of a VAT rate.
     *
     * @response 200 scenario="Updated" {"data":{"id":"9c8f...","number":"INV-2025-042","status":"draft","total":"2162.00","currency":"CHF","external_source":"shop","external_id":"invoice-937","customer_reference":"ACCOUNTS-7","purchase_order_reference":"PO-1032","delivery_reference":"DEL-88"}}
     */
    public function update(
        UpdateInvoiceApiRequest $request,
        Invoice $invoice,
        UpdateInvoiceAction $action,
        CurrentOrganization $currentOrg,
    ): InvoiceResource {
        $this->authorize('update', $invoice);

        return $this->updateInvoice($request->validated(), $invoice, $action, $currentOrg);
    }

    /** @param  array<string, mixed>  $validated */
    private function updateInvoice(array $validated, Invoice $invoice, UpdateInvoiceAction $action, CurrentOrganization $currentOrg, bool $preserveMatchingLines = false): InvoiceResource
    {
        $validated['organization_id'] = $currentOrg->id();

        // Resolve customer UUID to internal integer FK
        if (isset($validated['customer_id'])) {
            $validated['customer_id'] = Contact::where('uuid', $validated['customer_id'])
                ->where('organization_id', $currentOrg->id())
                ->value('id');
        }

        // Resolve vat_rate_id UUIDs to internal integer FKs in lines
        $hasLines = isset($validated['lines']);
        if ($hasLines) {
            $validated['lines'] = $this->resolveLineVatRateUuids($validated['lines'], $currentOrg->id());
        }

        $validated = $this->completeUpdatePayload($invoice, $validated);

        $dto = UpdateInvoiceData::fromArray($validated);
        $syncLines = $dto->taxTreatment !== $invoice->tax_treatment
            || ($hasLines && (! $preserveMatchingLines || ! $this->sameLines($invoice, $dto->lines)));
        DB::transaction(function () use ($invoice, $dto, $action, $syncLines) {
            InvoiceWriteGuard::authorize($invoice->organization_id, 'update', $invoice);

            return $action->execute($invoice, $dto, $syncLines);
        });

        return new InvoiceResource($invoice->fresh(['customer', 'lines.vatRate']));
    }

    /** @param  array<int, InvoiceLineData>  $lines */
    private function sameLines(Invoice $invoice, array $lines): bool
    {
        $stored = $invoice->lines->sortBy('sort_order')->values();
        if ($stored->count() !== count($lines)) {
            return false;
        }

        foreach ($lines as $index => $line) {
            $existing = $stored[$index];
            if ($existing->type !== $line->type || $existing->description !== $line->description
                || ($line->id !== null && $line->id !== $existing->id)
                || ($line->hasCostCenterId && $existing->cost_center_id !== ($line->costCenterId === null ? null : (int) $line->costCenterId))
                || $existing->discount_type !== $line->discountType
                || ($existing->vat_rate_id === null ? null : (string) $existing->vat_rate_id) !== $line->vatRateId
                || $existing->sort_order !== ($line->sortOrder ?? $index)
                || $existing->quantity !== Money::round($line->quantity) || $existing->unit_price !== Money::round($line->unitPrice)
                || $existing->discount_percent !== Money::round($line->discountPercent)
                || $existing->unit?->value !== $line->unit) {
                return false;
            }
        }

        return true;
    }

    /**
     * Delete invoice
     *
     * Permanently deletes an invoice. Only draft invoices can be deleted.
     *
     * @urlParam invoice string required The UUID of the invoice. Example: 9c8f1a2b-3c4d-5e6f-7a8b-9c0d1e2f3a4b
     *
     * @response 204 scenario="Deleted"
     * @response 404 scenario="Not found" {"message":"No query results for model [Invoice]."}
     */
    public function destroy(Invoice $invoice, DeleteInvoiceAction $action): JsonResponse
    {
        $this->authorize('delete', $invoice);

        $action->execute($invoice);

        return response()->json(null, 204);
    }

    /**
     * Finalize invoice
     *
     * Transitions a draft invoice to finalized status. Only draft invoices can be finalized.
     *
     * @urlParam invoice string required The UUID of the invoice. Example: 9c8f1a2b-3c4d-5e6f-7a8b-9c0d1e2f3a4b
     *
     * @response 200 scenario="Finalized" {"data":{"id":"9c8f...","number":"INV-2025-042","status":"finalized"}}
     * @response 422 scenario="Invalid state" {"message":"Invoice cannot be finalized in its current state."}
     */
    public function finalize(Invoice $invoice, FinalizeInvoiceAction $action): InvoiceResource|JsonResponse
    {
        $this->authorize('finalize', $invoice);

        try {
            $invoice->getConnection()->transaction(function () use ($invoice, $action): void {
                InvoiceWriteGuard::authorize($invoice->organization_id, 'finalize', $invoice);
                $action->execute($invoice);
            });
        } catch (InvalidInvoiceStateException $e) {
            return $this->apiError($e->getMessage(), 'invalid_invoice_state', 422);
        }

        return new InvoiceResource($invoice->fresh(['customer', 'lines.vatRate', 'payments', 'journalEntry']));
    }

    /**
     * Cancel invoice
     *
     * Cancels an invoice. Only finalized or sent invoices can be cancelled.
     *
     * @urlParam invoice string required The UUID of the invoice. Example: 9c8f1a2b-3c4d-5e6f-7a8b-9c0d1e2f3a4b
     *
     * @response 200 scenario="Cancelled" {"data":{"id":"9c8f...","number":"INV-2025-042","status":"cancelled"}}
     * @response 422 scenario="Invalid state" {"message":"Invoice cannot be cancelled in its current state."}
     */
    public function cancel(Invoice $invoice, CancelInvoiceAction $action): InvoiceResource|JsonResponse
    {
        $this->authorize('cancel', $invoice);

        try {
            $action->execute($invoice);
        } catch (InvalidInvoiceStateException $e) {
            return $this->apiError($e->getMessage(), 'invalid_invoice_state', 422);
        }

        return new InvoiceResource($invoice->fresh(['customer', 'lines.vatRate', 'payments', 'journalEntry']));
    }

    /**
     * Record payment
     *
     * Records a payment against an invoice.
     *
     * @urlParam invoice string required The UUID of the invoice. Example: 9c8f1a2b-3c4d-5e6f-7a8b-9c0d1e2f3a4b
     *
     * @bodyParam amount number required The payment amount. Example: 500.00
     * @bodyParam payment_date string required Date in YYYY-MM-DD format. Example: 2025-02-01
     * @bodyParam payment_method string required One of: bank_transfer, cash, card, other. Example: bank_transfer
     * @bodyParam reference string Optional payment reference. Example: TXN-12345
     * @bodyParam bank_account_code string Optional bank account code. Example: 1020
     *
     * @response 200 scenario="Recorded" {"data":{"id":"9c8f...","number":"INV-2025-042","status":"sent","amount_paid":"500.00","amount_due":"581.00"}}
     * @response 422 scenario="Invalid state" {"message":"Cannot record payment for this invoice."}
     */
    public function recordPayment(
        RecordPaymentApiRequest $request,
        Invoice $invoice,
        RecordPaymentAction $action,
    ): InvoiceResource|JsonResponse {
        $this->authorize('recordPayment', $invoice);

        $dto = RecordPaymentData::fromArray($request->validated());

        try {
            $action->execute($invoice, $dto);
        } catch (InvalidInvoiceStateException|InvalidPaymentException $e) {
            return $this->apiError($e->getMessage(), 'invalid_payment', 422);
        } catch (ModelNotFoundException) {
            return $this->apiError('Bank account not found.', 'bank_account_not_found', 404);
        }

        return new InvoiceResource($invoice->fresh(['customer', 'lines.vatRate', 'payments', 'journalEntry']));
    }

    /**
     * Send invoice
     *
     * Sends the invoice to the customer via email.
     *
     * @urlParam invoice string required The UUID of the invoice. Example: 9c8f1a2b-3c4d-5e6f-7a8b-9c0d1e2f3a4b
     *
     * @response 409 scenario="Unverified invoice recipient" {"code":"invoice_recipient_review_required","message":"Review the invoice recipient before sending."}
     * @response 409 scenario="Unverified historical invoice" {"code":"invoice_pdf_review_required","message":"Review the preserved invoice before sending."}
     * @response 200 scenario="Sent" {"data":{"id":"9c8f...","number":"INV-2025-042","status":"sent"}}
     * @response 422 scenario="Invalid state" {"message":"Invoice cannot be sent in its current state."}
     */
    public function send(Invoice $invoice, InvoiceMailerService $mailerService): InvoiceResource|JsonResponse
    {
        $this->authorize('send', $invoice);

        try {
            $mailerService->sendInvoice($invoice);
        } catch (UnverifiedInvoiceRecipientException $e) {
            return $this->apiError($e->getMessage(), 'invoice_recipient_review_required', 409);
        } catch (InvalidInvoiceStateException $e) {
            if ($e->getCode() === 409) {
                return $this->apiError($e->getMessage(), 'invoice_pdf_review_required', 409);
            }

            return $this->apiError($e->getMessage(), 'invalid_invoice_state', 422);
        }

        return new InvoiceResource($invoice->fresh(['customer', 'lines.vatRate', 'payments', 'journalEntry']));
    }

    /**
     * Send reminder
     *
     * Sends a payment reminder to the customer for an overdue invoice.
     *
     * @urlParam invoice string required The UUID of the invoice. Example: 9c8f1a2b-3c4d-5e6f-7a8b-9c0d1e2f3a4b
     *
     * @response 409 scenario="Unverified reminder recipient" {"code":"invoice_recipient_review_required","message":"Check the invoice recipient before sending a reminder."}
     * @response 200 scenario="Reminder sent" {"data":{"id":"9c8f...","number":"INV-2025-042","status":"sent"}}
     * @response 422 scenario="Invalid state" {"message":"Reminder cannot be sent for this invoice."}
     */
    public function reminder(Invoice $invoice, InvoiceMailerService $mailerService): InvoiceResource|JsonResponse
    {
        $this->authorize('sendReminder', $invoice);

        try {
            $mailerService->sendReminder($invoice);
        } catch (UnverifiedInvoiceRecipientException $e) {
            return $this->apiError($e->getMessage(), 'invoice_recipient_review_required', 409);
        } catch (InvalidInvoiceStateException $e) {
            return $this->apiError($e->getMessage(), 'invalid_invoice_state', 422);
        }

        return new InvoiceResource($invoice->fresh(['customer', 'lines.vatRate', 'payments', 'journalEntry']));
    }

    /**
     * Create credit note
     *
     * Creates a credit note from an existing invoice.
     *
     * @urlParam invoice string required The UUID of the invoice. Example: 9c8f1a2b-3c4d-5e6f-7a8b-9c0d1e2f3a4b
     *
     * @response 201 scenario="Created" {"data":{"id":"9c8f...","number":"CN-2025-001","status":"draft","type":"credit_note"}}
     * @response 422 scenario="Invalid state" {"message":"Credit note cannot be created for this invoice."}
     */
    public function creditNote(Invoice $invoice, CreateCreditNoteAction $action): InvoiceResource|JsonResponse
    {
        $this->authorize('view', $invoice);
        $this->authorize('creditNote', $invoice);

        try {
            $creditNote = DB::transaction(function () use ($invoice, $action): Invoice {
                InvoiceWriteGuard::authorize($invoice->organization_id, 'creditNote', $invoice);

                return $action->execute($invoice);
            });
        } catch (InvalidInvoiceStateException $e) {
            return $this->apiError($e->getMessage(), 'invalid_invoice_state', 422);
        }

        return (new InvoiceResource($creditNote->load(['customer', 'lines.vatRate'])))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     * @return array<int, array<string, mixed>>
     */
    private function resolveLineVatRateUuids(array $lines, string $orgId): array
    {
        foreach ($lines as &$line) {
            if (isset($line['vat_rate_id'])) {
                $line['vat_rate_id'] = VatRate::where('uuid', $line['vat_rate_id'])
                    ->where('organization_id', $orgId)
                    ->value('id');
            }
        }

        return $lines;
    }

    /**
     * The update DTO still expects a full invoice payload, so sparse API updates
     * need to be hydrated from the existing draft invoice before mapping.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function completeUpdatePayload(Invoice $invoice, array $validated): array
    {
        $invoice->loadMissing('lines');

        return [
            'external_source' => $validated['external_source'] ?? null,
            'external_id' => $validated['external_id'] ?? null,
            'organization_id' => $invoice->organization_id,
            'customer_id' => $validated['customer_id'] ?? $invoice->customer_id,
            'number' => $validated['number'] ?? $invoice->number,
            'issue_date' => $validated['issue_date'] ?? $invoice->issue_date->toDateString(),
            'due_date' => array_key_exists('due_date', $validated)
                ? $validated['due_date']
                : $invoice->due_date?->toDateString(),
            'currency' => $validated['currency'] ?? $invoice->currency,
            'notes' => array_key_exists('notes', $validated)
                ? $validated['notes']
                : $invoice->notes,
            ...Arr::only($validated, UpdateInvoiceData::COMMERCIAL_REFERENCE_FIELDS),
            'payment_terms' => array_key_exists('payment_terms', $validated)
                ? $validated['payment_terms']
                : $invoice->payment_terms,
            'tax_treatment' => $validated['tax_treatment'] ?? $invoice->tax_treatment->value,
            'lines' => $validated['lines'] ?? $this->serializeExistingLines($invoice),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function serializeExistingLines(Invoice $invoice): array
    {
        return $invoice->lines
            ->map(fn (InvoiceLine $line): array => [
                'id' => $line->id,
                'description' => $line->description,
                'quantity' => $line->quantity,
                'unit_price' => $line->unit_price,
                'discount_percent' => $line->discount_percent,
                'unit' => $line->unit?->value,
                'type' => $line->type->value,
                'discount_type' => $line->discount_type,
                'vat_rate_id' => $line->vat_rate_id,
                'sort_order' => $line->sort_order,
            ])
            ->all();
    }

    private function isInvoiceNumberConflict(QueryException $exception): bool
    {
        $sqlState = $exception->errorInfo[0] ?? (string) $exception->getCode();

        return $sqlState === '23505'
            && str_contains($exception->getMessage(), 'invoices_organization_id_number_unique');
    }

    private function apiError(string $message, string $code, int $status): JsonResponse
    {
        return response()->json([
            'message' => $message,
            'code' => $code,
        ], $status);
    }
}
