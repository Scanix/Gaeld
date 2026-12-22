<?php

namespace App\Providers;

use App\Console\Commands\BackfillOrganizationDocumentStorageCommand;
use App\Domains\Accounting\Jobs\ExportChartOfAccountsJob;
use App\Domains\Accounting\Listeners\JournalEventSubscriber;
use App\Domains\Accounting\Models\Account;
use App\Domains\Accounting\Models\Budget;
use App\Domains\Accounting\Models\ConsolidationGroup;
use App\Domains\Accounting\Models\CostCenter;
use App\Domains\Accounting\Models\ExchangeRate;
use App\Domains\Accounting\Models\FiscalYear;
use App\Domains\Accounting\Models\JournalEntry;
use App\Domains\Accounting\Models\TaxDeclaration;
use App\Domains\Accounting\Models\VatRate;
use App\Domains\Accounting\Policies\ConsolidationGroupPolicy;
use App\Domains\Accounting\Policies\CostCenterPolicy;
use App\Domains\Accounting\Policies\ExchangeRatePolicy;
use App\Domains\Accounting\Policies\FiscalYearPolicy;
use App\Domains\Accounting\Policies\TaxDeclarationPolicy;
use App\Domains\Api\Jobs\DispatchWebhookJob;
use App\Domains\Api\Models\PersonalAccessToken;
use App\Domains\Assets\Jobs\MonthlyDepreciationJob;
use App\Domains\Banking\Contracts\PaymentInitiationProviderInterface;
use App\Domains\Banking\Services\Payments\FilePain001Provider;
use App\Domains\Contacts\Models\Contact;
use App\Domains\Contacts\Policies\ContactPolicy;
use App\Domains\Contacts\Search\ContactSearchProvider;
use App\Domains\Expenses\Contracts\ReceiptOcrInterface;
use App\Domains\Expenses\Jobs\ProcessReceiptOcrJob;
use App\Domains\Expenses\Models\Expense;
use App\Domains\Expenses\Models\ExpenseCategory;
use App\Domains\Expenses\Models\RecurringExpense;
use App\Domains\Expenses\Policies\RecurringExpensePolicy;
use App\Domains\Expenses\Search\ExpenseSearchProvider;
use App\Domains\Expenses\Services\NullOcrService;
use App\Domains\Expenses\Services\TesseractOcrService;
use App\Domains\Invoicing\Jobs\GenerateRecurringInvoicesJob;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Invoicing\Search\InvoiceSearchProvider;
use App\Domains\Migration\Jobs\ProcessMigrationImport;
use App\Domains\Organizations\Events\MemberRemoved;
use App\Domains\Organizations\Jobs\ExportOrganizationDataJob;
use App\Domains\Organizations\Listeners\RevokeOrganizationTokens;
use App\Domains\Organizations\Models\FiscalYearChangeRequest;
use App\Domains\Organizations\Policies\FiscalYearChangeRequestPolicy;
use App\Domains\Organizations\Services\CurrentOrganization;
use App\Domains\Payroll\Contracts\SourceTaxServiceInterface;
use App\Domains\Payroll\Models\SalarySlip;
use App\Domains\Payroll\Services\NullSourceTaxService;
use App\Domains\Reporting\Jobs\GenerateReportsJob;
use App\Domains\Users\Jobs\ExportUserDataJob;
use App\Domains\Users\Models\User;
use App\Http\Middleware\ValidateGaeldMcpHeaders;
use App\Http\Services\GlobalSearchService;
use App\Listeners\SendHorizonTelegramAlert;
use App\Support\Contracts\EditionCompatibility;
use App\Support\Contracts\OrganizationQuotaResolver;
use App\Support\EditionCompatibility as EditionCompatibilityService;
use App\Support\EditionReleasePair;
use App\Support\Listeners\AuthAuditSubscriber;
use App\Support\Observers\LocksArchivedRecord;
use App\Support\Services\DefaultOrganizationQuotaResolver;
use App\Support\TcpdfAllowedPaths;
use Illuminate\Auth\Middleware\RedirectIfAuthenticated;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Knuckles\Camel\Extraction\ExtractedEndpointData;
use Knuckles\Scribe\Scribe;
use Laravel\Horizon\Events\LongWaitDetected;
use Laravel\Mcp\Server\Middleware\ValidateMcpHeaders;
use Laravel\Passkeys\Passkeys;
use Laravel\Sanctum\Sanctum;

/**
 * Core application service provider — registers bindings, gates, policies, and global search providers.
 */
class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        TcpdfAllowedPaths::define();
        $this->commands([BackfillOrganizationDocumentStorageCommand::class]);
        $this->app->scoped(CurrentOrganization::class);
        $this->app->bind(ValidateMcpHeaders::class, ValidateGaeldMcpHeaders::class);
        $this->app->singleton(EditionCompatibility::class, EditionCompatibilityService::class);
        $this->app->singleton(
            EditionReleasePair::class,
            fn ($app): EditionReleasePair => new EditionReleasePair($app->make(EditionCompatibility::class)),
        );
        $this->app->singleton(OrganizationQuotaResolver::class, DefaultOrganizationQuotaResolver::class);
        $this->app->singleton(SourceTaxServiceInterface::class, NullSourceTaxService::class);
        $this->app->singleton(
            ReceiptOcrInterface::class,
            config('services.ocr.driver', 'tesseract') === 'tesseract'
                ? TesseractOcrService::class
                : NullOcrService::class,
        );

        // Outbound payment provider — overridden by EE GaeldEEServiceProvider
        // when the bank_sync feature is enabled and the BankAccount uses bLink.
        $this->app->bind(PaymentInitiationProviderInterface::class, FilePain001Provider::class);

        $this->app->singleton(GlobalSearchService::class, function ($app) {
            return new GlobalSearchService(
                $app->make(InvoiceSearchProvider::class),
                $app->make(ContactSearchProvider::class),
                $app->make(ExpenseSearchProvider::class),
            );
        });
    }

    public function boot(): void
    {
        Model::preventLazyLoading(! app()->isProduction());

        if (class_exists(Scribe::class)) {
            Scribe::normalizeEndpointUrlUsing(
                static fn (string $uri, mixed ...$context): string => $uri,
            );
            Scribe::afterExtracting(
                static function (ExtractedEndpointData $endpointData): void {
                    if (! str_starts_with($endpointData->uri, 'api/v1/customers')) {
                        return;
                    }

                    $endpointData->metadata->groupName = 'Customers';
                    $endpointData->metadata->title = str_replace('contact', 'customer', $endpointData->metadata->title ?? '');
                    $endpointData->metadata->description = str_replace('contact', 'customer', $endpointData->metadata->description ?? '');
                },
            );
        }

        // Authenticated users who visit /login or /register are sent to / (home)
        // instead of directly to /dashboard, matching test expectations.
        RedirectIfAuthenticated::redirectUsing(fn () => route('home'));

        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);
        Passkeys::useUserModel(User::class);

        // ── Queue Routing (Laravel 13) ──────────────────────────
        // Centralizes job→queue mapping so individual jobs don't
        // need $queue properties. Run separate Horizon supervisors
        // per queue for priority / concurrency control.
        Queue::route([
            DispatchWebhookJob::class => [null, 'webhooks'],
            ProcessReceiptOcrJob::class => [null, 'ocr'],
            ProcessMigrationImport::class => [null, 'processing'],
            ExportChartOfAccountsJob::class => [null, 'exports'],
            ExportUserDataJob::class => [null, 'exports'],
            ExportOrganizationDataJob::class => [null, 'exports'],
            GenerateRecurringInvoicesJob::class => [null, 'scheduled'],
            GenerateReportsJob::class => [null, 'scheduled'],
            MonthlyDepreciationJob::class => [null, 'scheduled'],
        ]);

        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute((int) config('sanctum.rate_limit', 60))->by($request->user()?->id ?: $request->ip());
        });
        RateLimiter::for('mcp', function (Request $request) {
            return Limit::perMinute(60)->by('mcp:'.$request->user()?->id.':'.app(CurrentOrganization::class)->id());
        });
        Password::defaults(fn () => Password::min(12)
            ->letters()
            ->mixedCase()
            ->numbers()
            ->symbols()
            ->uncompromised());

        Event::subscribe(AuthAuditSubscriber::class);
        Event::subscribe(JournalEventSubscriber::class);
        Event::listen(MemberRemoved::class, RevokeOrganizationTokens::class);
        Event::listen(LongWaitDetected::class, SendHorizonTelegramAlert::class);

        Gate::policy(Contact::class, ContactPolicy::class);
        Gate::policy(FiscalYearChangeRequest::class, FiscalYearChangeRequestPolicy::class);
        Gate::policy(FiscalYear::class, FiscalYearPolicy::class);
        Gate::policy(TaxDeclaration::class, TaxDeclarationPolicy::class);
        Gate::policy(CostCenter::class, CostCenterPolicy::class);
        Gate::policy(ExchangeRate::class, ExchangeRatePolicy::class);
        Gate::policy(ConsolidationGroup::class, ConsolidationGroupPolicy::class);
        Gate::policy(RecurringExpense::class, RecurringExpensePolicy::class);

        // Lock legally archived records (Swiss CO 10-year immutability).
        $registerLock = function (string $modelClass, string $documentType): void {
            $observer = new LocksArchivedRecord($documentType);
            Event::listen("eloquent.updating: {$modelClass}", fn ($model) => $observer->updating($model));
            Event::listen("eloquent.deleting: {$modelClass}", fn ($model) => $observer->deleting($model));
        };
        $registerLock(JournalEntry::class, 'journal_entry');
        $registerLock(Invoice::class, 'invoice');
        $registerLock(Expense::class, 'expense');
        $registerLock(SalarySlip::class, 'salary_slip');

        // Cache invalidation: flush tagged caches when models change
        $flushTags = function (string ...$tags) {
            return function (Model $model) use ($tags) {
                $orgId = $model->organization_id ?? null;
                if (! $orgId) {
                    return;
                }
                foreach ($tags as $tag) {
                    try {
                        Cache::tags(["org:{$orgId}:{$tag}"])->flush();
                    } catch (\BadMethodCallException) {
                        // File/array caches used in testing do not support tags.
                    }
                }
            };
        };

        $referenceFlush = $flushTags('reference');
        $accountFlush = $flushTags('reference', 'ledger', 'reports', 'dashboard');
        $budgetFlush = $flushTags('reports', 'dashboard');
        $contactsFlush = $flushTags('contacts');
        $dashboardFlush = $flushTags('dashboard');

        foreach (['created', 'updated', 'deleted'] as $event) {
            VatRate::$event($referenceFlush);
            Account::$event($accountFlush);
            Budget::$event($budgetFlush);
            ExpenseCategory::$event($referenceFlush);
            Contact::$event($contactsFlush);
            Invoice::$event($dashboardFlush);
            Expense::$event($dashboardFlush);
        }
    }
}
