<?php

namespace App\Domains\Organizations\Enums;

/** Spatie permission names used for fine-grained authorization. */
enum Permission: string
{
    // Accounting
    case AccountingView = 'accounting.view';
    case AccountingCreate = 'accounting.create';
    case AccountingEdit = 'accounting.edit';
    case AccountingDelete = 'accounting.delete';
    case AccountingCloseYear = 'accounting.close-year';
    case AccountingReopenYear = 'accounting.reopen-year';

    // Banking
    case BankingView = 'banking.view';
    case BankingCreate = 'banking.create';
    case BankingEdit = 'banking.edit';
    case BankingDelete = 'banking.delete';
    case BankingImport = 'banking.import';
    case BankingReconcile = 'banking.reconcile';
    case BankingPreparePayments = 'banking.prepare-payments';

    // Contacts
    case ContactsView = 'contacts.view';
    case ContactsCreate = 'contacts.create';
    case ContactsEdit = 'contacts.edit';
    case ContactsDelete = 'contacts.delete';

    // Expenses
    case ExpensesView = 'expenses.view';
    case ExpensesViewOwn = 'expenses.view-own';
    case ExpensesCreate = 'expenses.create';
    case ExpensesEdit = 'expenses.edit';
    case ExpensesDelete = 'expenses.delete';
    case ExpensesApprove = 'expenses.approve';

    // Invoicing
    case InvoicingView = 'invoicing.view';
    case InvoicingCreate = 'invoicing.create';
    case InvoicingEdit = 'invoicing.edit';
    case InvoicingDelete = 'invoicing.delete';
    case InvoicingFinalize = 'invoicing.finalize';
    case InvoicingRecordPayment = 'invoicing.record-payment';
    case InvoicingSendReminder = 'invoicing.send-reminder';

    // Organization
    case OrganizationView = 'organization.view';
    case OrganizationEdit = 'organization.edit';
    case OrganizationManageUsers = 'organization.manage-users';
    case OrganizationDelete = 'organization.delete';
    case OrganizationViewAuditLog = 'organization.view-audit-log';

    // Reporting
    case ReportingView = 'reporting.view';

    // Payroll
    case PayrollView = 'payroll.view';
    case PayrollSalarySlipsViewOwn = 'payroll.salary-slips.view-own';
    case PayrollCreate = 'payroll.create';
    case PayrollEdit = 'payroll.edit';
    case PayrollDelete = 'payroll.delete';

    // Migration
    case MigrationImport = 'migration.import';

    /**
     * @return string[]
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
