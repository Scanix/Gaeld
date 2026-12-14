<?php

namespace App\Domains\Organizations\Controllers;

use App\Domains\Accounting\Enums\AccountType;
use App\Domains\Accounting\Queries\AccountQuery;
use App\Domains\Accounting\Queries\VatRateQuery;
use App\Domains\Expenses\Queries\ExpenseCategoryQuery;
use App\Domains\Invoicing\Actions\GenerateQrInvoicePdfAction;
use App\Domains\Invoicing\Enums\InvoicePdfTemplate;
use App\Domains\Invoicing\Enums\InvoiceType;
use App\Domains\Invoicing\Exceptions\QrBillValidationException;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Invoicing\Queries\InvoiceCatalogItemQuery;
use App\Domains\Invoicing\Support\QrBillValidationMessageFormatter;
use App\Domains\Organizations\Actions\ApplyFiscalYearChangeAction;
use App\Domains\Organizations\Actions\ApproveFiscalYearChangeAction;
use App\Domains\Organizations\Actions\RejectFiscalYearChangeAction;
use App\Domains\Organizations\Actions\RequestFiscalYearChangeAction;
use App\Domains\Organizations\Actions\UpdateOrganizationAction;
use App\Domains\Organizations\DTOs\UpdateCommunicationsData;
use App\Domains\Organizations\DTOs\UpdateInvoiceSettingsData;
use App\Domains\Organizations\DTOs\UpdateOrganizationData;
use App\Domains\Organizations\Enums\BusinessType;
use App\Domains\Organizations\Enums\OrganizationModule;
use App\Domains\Organizations\Jobs\ExportOrganizationDataJob;
use App\Domains\Organizations\Models\FiscalYearChangeRequest;
use App\Domains\Organizations\Requests\RequestFiscalYearChangeRequest;
use App\Domains\Organizations\Requests\UpdateCommunicationsRequest;
use App\Domains\Organizations\Requests\UpdateInvoiceSettingsRequest;
use App\Domains\Organizations\Requests\UpdateOrganizationSettingsRequest;
use App\Domains\Organizations\Requests\UploadLogoRequest;
use App\Domains\Organizations\Services\CurrentOrganization;
use App\Domains\Organizations\Services\OrganizationService;
use App\Http\Controllers\Controller;
use App\Support\Services\FileUploadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Organization settings page: general info, branding, and security policies.
 */
class OrganizationSettingsController extends Controller
{
    /** How many recent invoices the preview tries before giving up. */
    private const PREVIEW_CANDIDATES = 5;

    public function __construct(
        private FileUploadService $uploadService,
        private OrganizationService $organizationService,
    ) {}

    public function show(CurrentOrganization $currentOrg): Response
    {
        $organization = $currentOrg->get();

        $this->authorize('update', $organization);

        return Inertia::render('Organizations/Settings', [
            'organization' => $organization,
            'hasLogo' => $organization->logo_path && Storage::disk('local')->exists($organization->logo_path),
            'expenseCategories' => ExpenseCategoryQuery::all(),
            'expenseAccounts' => AccountQuery::forSelect(AccountType::Expense),
            'catalogItems' => InvoiceCatalogItemQuery::all(),
            'vatRates' => VatRateQuery::active(),
            'modules' => OrganizationModule::values(),
            'modulePresets' => OrganizationModule::presets(),
            'canPreviewInvoice' => Gate::allows('viewAny', Invoice::class),
            'invoicePdfTemplates' => InvoicePdfTemplate::options(),
            'pendingFiscalYearChange' => FiscalYearChangeRequest::query()
                ->whereIn('status', ['pending', 'approved'])
                ->latest()
                ->first(),
        ]);
    }

    public function requestFiscalYearChange(
        RequestFiscalYearChangeRequest $request,
        CurrentOrganization $currentOrg,
        RequestFiscalYearChangeAction $action,
    ): RedirectResponse {
        $organization = $currentOrg->get();

        $action->execute(
            $organization,
            $request->user(),
            $request->validated('requested_start'),
            $request->validated('reason'),
        );

        return redirect()->route('settings')
            ->with('success', __('app.fiscal_year_change_requested'));
    }

    public function approveFiscalYearChange(
        Request $request,
        FiscalYearChangeRequest $fiscalYearChangeRequest,
        ApproveFiscalYearChangeAction $action,
    ): RedirectResponse {
        $this->authorize('approve', $fiscalYearChangeRequest);

        $action->execute($fiscalYearChangeRequest, $request->user());

        return redirect()->route('settings')
            ->with('success', __('app.fiscal_year_change_approved'));
    }

    public function rejectFiscalYearChange(
        Request $request,
        FiscalYearChangeRequest $fiscalYearChangeRequest,
        RejectFiscalYearChangeAction $action,
    ): RedirectResponse {
        $this->authorize('reject', $fiscalYearChangeRequest);

        $action->execute($fiscalYearChangeRequest, $request->user());

        return redirect()->route('settings')
            ->with('success', __('app.fiscal_year_change_rejected'));
    }

    public function applyFiscalYearChange(
        FiscalYearChangeRequest $fiscalYearChangeRequest,
        CurrentOrganization $currentOrg,
        ApplyFiscalYearChangeAction $action,
    ): RedirectResponse {
        $this->authorize('apply', $fiscalYearChangeRequest);

        $action->execute($fiscalYearChangeRequest, $currentOrg->get());

        return redirect()->route('settings')
            ->with('success', __('app.fiscal_year_change_applied'));
    }

    public function updateGeneral(UpdateOrganizationSettingsRequest $request, CurrentOrganization $currentOrg, UpdateOrganizationAction $action): RedirectResponse
    {
        $organization = $currentOrg->get();

        $action->execute($organization, UpdateOrganizationData::fromArray($request->validated()));

        return redirect()->route('settings')
            ->with('success', __('app.organization_updated'));
    }

    public function updateInvoice(UpdateInvoiceSettingsRequest $request, CurrentOrganization $currentOrg): RedirectResponse
    {
        $organization = $currentOrg->get();
        $this->authorize('update', $organization);

        $this->organizationService->updateInvoiceSettings($organization, UpdateInvoiceSettingsData::fromArray($request->validated()));

        return redirect()->route('settings')
            ->with('success', __('app.invoice_settings_updated'));
    }

    /**
     * Render a recent invoice with the unsaved settings from the form, so the
     * layout can be checked before saving.
     *
     * Only invoices with a positive total are used: credit notes cannot carry
     * a QR payment slip. The most recent ones are tried in turn until one
     * renders, so one document with incomplete QR data does not block the
     * preview.
     *
     * Nothing is written: the settings are only filled in memory, a missing QR
     * reference is generated in memory, and the PDF is not archived. Header
     * elements that overlap are listed in the `X-Invoice-Layout-Overlaps`
     * header as JSON pairs of element names, e.g. [["logo","title"]].
     *
     * Returns 404 when no invoice can be used, and 422 with a readable message
     * when none of the candidates has valid QR-bill data.
     */
    public function previewInvoice(UpdateInvoiceSettingsRequest $request, CurrentOrganization $currentOrg, GenerateQrInvoicePdfAction $action, QrBillValidationMessageFormatter $formatter): HttpResponse|JsonResponse
    {
        $this->authorize('viewAny', Invoice::class);

        $organization = $currentOrg->get();
        $candidates = Invoice::query()
            ->where('organization_id', $organization->id)
            ->where('type', InvoiceType::Invoice)
            ->where('total', '>', 0)
            ->latest()
            ->limit(self::PREVIEW_CANDIDATES)
            ->get();
        abort_if($candidates->isEmpty(), 404);

        $organization->fill(UpdateInvoiceSettingsData::fromArray($request->validated())->toArray());
        $language = $organization->locale ?? 'en';

        $firstFailure = null;
        foreach ($candidates as $invoice) {
            try {
                $preview = $action->preview($invoice, $organization, $language);
            } catch (QrBillValidationException $exception) {
                $firstFailure ??= $exception;

                continue;
            }

            return response($preview->pdf, 200, [
                'Content-Type' => 'application/pdf',
                'Cache-Control' => 'no-store',
                'X-Invoice-Layout-Overlaps' => json_encode($preview->overlaps, JSON_THROW_ON_ERROR),
            ]);
        }

        return response()->json(['message' => $formatter->format($firstFailure->violations)], 422);
    }

    public function uploadLogo(UploadLogoRequest $request, CurrentOrganization $currentOrg): RedirectResponse
    {
        $organization = $currentOrg->get();
        $this->authorize('update', $organization);

        // Delete old logo if it exists
        $this->uploadService->delete($organization->logo_path);

        $path = $this->uploadService->store($request->file('logo'), "logos/{$organization->id}");

        $organization->update(['logo_path' => $path]);

        return redirect()->route('settings')
            ->with('success', __('app.logo_uploaded'));
    }

    public function deleteLogo(CurrentOrganization $currentOrg): RedirectResponse
    {
        $organization = $currentOrg->get();
        $this->authorize('update', $organization);

        $this->uploadService->delete($organization->logo_path);

        $organization->update(['logo_path' => null]);

        return redirect()->route('settings')
            ->with('success', __('app.logo_removed'));
    }

    public function serveLogo(CurrentOrganization $currentOrg): StreamedResponse
    {
        $organization = $currentOrg->get();
        $this->authorize('view', $organization);

        if (! $organization->logo_path || ! Storage::disk('local')->exists($organization->logo_path)) {
            abort(404);
        }

        return Storage::disk('local')->download($organization->logo_path);
    }

    public function updateCommunications(UpdateCommunicationsRequest $request, CurrentOrganization $currentOrg): RedirectResponse
    {
        $organization = $currentOrg->get();
        $this->authorize('update', $organization);

        $this->organizationService->updateCommunications($organization, UpdateCommunicationsData::fromArray($request->validated()));

        return redirect()->route('settings')
            ->with('success', __('app.communication_settings_updated'));
    }

    public function updateModules(Request $request, CurrentOrganization $currentOrg): RedirectResponse
    {
        $organization = $currentOrg->get();
        $this->authorize('update', $organization);

        $allowed = OrganizationModule::values();
        $modules = collect((array) $request->input('modules', []))
            ->only($allowed)
            ->map(fn ($value) => (bool) $value)
            ->all();

        $data = ['enabled_modules' => $modules];

        $businessType = $request->input('business_type');
        if (in_array($businessType, BusinessType::values(), true)) {
            $data['business_type'] = $businessType;
        }

        $organization->update($data);

        return redirect()->route('settings')
            ->with('success', __('app.modules_updated'));
    }

    public function exportData(CurrentOrganization $currentOrg): RedirectResponse
    {
        $organization = $currentOrg->get();
        $this->authorize('update', $organization);

        ExportOrganizationDataJob::dispatch(
            $organization->id,
            (string) request()->user()->id,
        );

        return redirect()->route('settings')
            ->with('success', __('app.export_dispatched'));
    }

    public function downloadExport(Request $request): BinaryFileResponse
    {
        abort_unless($request->hasValidSignature(), 403);

        $path = $request->query('path', '');
        $filename = basename($path);

        // Defense-in-depth: ensure org-scoped exports match the current organization.
        // The signed URL is the primary security mechanism; this prevents misuse if
        // a signed URL leaks to a user in a different organization.
        $currentOrg = app(CurrentOrganization::class);
        if (str_starts_with($filename, 'org-export-') && ! str_contains($filename, $currentOrg->id())) {
            abort(403, 'Export does not belong to this organization.');
        }

        $absolutePath = Storage::disk('local')->path('exports/'.$filename);

        abort_unless(file_exists($absolutePath), 404);

        return response()->download($absolutePath);
    }
}
