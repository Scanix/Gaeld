<?php

namespace App\Domains\Invoicing\Policies;

use App\Domains\Invoicing\Enums\InvoiceStatus;
use App\Domains\Invoicing\Enums\InvoiceType;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Organizations\Enums\Permission;
use App\Domains\Users\Models\User;
use App\Support\Policies\BasePolicy;

/**
 * Authorization policy for invoice lifecycle operations including status transitions.
 */
class InvoicePolicy extends BasePolicy
{
    public function viewAny(User $user): bool
    {
        return $this->hasCurrentOrganization($user)
            && $user->hasPermissionTo(Permission::InvoicingView);
    }

    public function view(User $user, Invoice $invoice): bool
    {
        return $this->belongsToOrganization($user, $invoice)
            && $user->hasPermissionTo(Permission::InvoicingView);
    }

    public function create(User $user): bool
    {
        return $this->hasCurrentOrganization($user)
            && $user->hasPermissionTo(Permission::InvoicingCreate);
    }

    public function update(User $user, Invoice $invoice): bool
    {
        return $this->editExternalReference($user, $invoice)
            && $invoice->archived_at === null && $invoice->status->isEditable();
    }

    public function editExternalReference(User $user, Invoice $invoice): bool
    {
        return $this->belongsToOrganization($user, $invoice)
            && $user->hasPermissionTo(Permission::InvoicingEdit);
    }

    public function delete(User $user, Invoice $invoice): bool
    {
        if ($invoice->archived_at !== null) {
            return false;
        }

        return $this->belongsToOrganization($user, $invoice)
            && $user->hasPermissionTo(Permission::InvoicingDelete)
            && $invoice->status->isDeletable();
    }

    public function refreshCustomerSnapshot(User $user, Invoice $invoice): bool
    {
        return $invoice->archived_at === null
            && $this->belongsToOrganization($user, $invoice)
            && $user->hasPermissionTo(Permission::InvoicingEdit)
            && $invoice->customer()
                ->where('organization_id', $invoice->organization_id)
                ->exists();
    }

    public function finalize(User $user, Invoice $invoice): bool
    {
        return $this->belongsToOrganization($user, $invoice)
            && $user->hasPermissionTo(Permission::InvoicingFinalize);
    }

    public function revertToDraft(User $user, Invoice $invoice): bool
    {
        if ($invoice->archived_at !== null) {
            return false;
        }

        return $this->belongsToOrganization($user, $invoice)
            && $user->hasPermissionTo(Permission::InvoicingEdit)
            && $invoice->status->canTransitionTo(InvoiceStatus::Draft)
            && $invoice->payments()->count() === 0;
    }

    public function duplicate(User $user, Invoice $invoice): bool
    {
        return $this->belongsToOrganization($user, $invoice)
            && $user->hasPermissionTo(Permission::InvoicingCreate);
    }

    public function creditNote(User $user, Invoice $invoice): bool
    {
        return $this->belongsToOrganization($user, $invoice)
            && $user->hasPermissionTo(Permission::InvoicingCreate);
    }

    public function recordPayment(User $user, Invoice $invoice): bool
    {
        if ($invoice->archived_at !== null) {
            return false;
        }

        return $this->belongsToOrganization($user, $invoice)
            && $user->hasPermissionTo(Permission::InvoicingRecordPayment)
            && in_array($invoice->status, [InvoiceStatus::Sent, InvoiceStatus::Overdue], true);
    }

    public function manageCompensation(User $user, Invoice $invoice): bool
    {
        // Offsets can expose ledger lines, post new entries and reverse them.
        return $this->updatePayment($user, $invoice)
            && $user->hasPermissionTo(Permission::InvoicingView)
            && $user->hasPermissionTo(Permission::AccountingView)
            && $user->hasPermissionTo(Permission::AccountingCreate)
            && $user->hasPermissionTo(Permission::AccountingEdit);
    }

    public function updatePayment(User $user, Invoice $invoice): bool
    {
        return $invoice->archived_at === null
            && $this->belongsToOrganization($user, $invoice)
            && $user->hasPermissionTo(Permission::InvoicingRecordPayment)
            && in_array($invoice->status, [InvoiceStatus::Sent, InvoiceStatus::Overdue, InvoiceStatus::Paid], true);
    }

    public function send(User $user, Invoice $invoice): bool
    {
        if ($invoice->archived_at !== null) {
            return false;
        }

        return $this->belongsToOrganization($user, $invoice)
            && $user->hasPermissionTo(Permission::InvoicingEdit)
            && in_array($invoice->status, [InvoiceStatus::Sent, InvoiceStatus::Overdue], true);
    }

    public function sendReminder(User $user, Invoice $invoice): bool
    {
        if ($invoice->archived_at !== null) {
            return false;
        }

        return $this->belongsToOrganization($user, $invoice)
            && $user->hasPermissionTo(Permission::InvoicingSendReminder)
            && $invoice->type === InvoiceType::Invoice
            && $invoice->isOverdue()
            && filled($invoice->customer?->email)
            && ! $invoice->isFullyPaid();
    }

    public function cancel(User $user, Invoice $invoice): bool
    {
        return $this->belongsToOrganization($user, $invoice)
            && $user->hasPermissionTo(Permission::InvoicingEdit)
            && $invoice->status->canTransitionTo(InvoiceStatus::Cancelled);
    }

    public function forceDelete(User $user, Invoice $invoice): bool
    {
        return $this->belongsToOrganization($user, $invoice)
            && $user->hasPermissionTo(Permission::InvoicingDelete)
            && $user->hasRole('owner')
            && ($invoice->trashed() || $invoice->status === InvoiceStatus::Cancelled);
    }
}
