# Feature Specification: Invoice Bank Account Selection

**Feature Branch**: `007-invoice-bank-account-selection`

**Created**: 2026-11-30

**Status**: Draft

**Input**: An organization with a CHF account (default for invoicing) and a
EUR account at a foreign bank creates an invoice in EUR. The invoice still
shows the CHF account and the invoice form offers no way to pick another
account. Owners also want to store a preferred account per customer.

## User Scenarios & Testing

### User Story 1 - Choose the receiving account on an invoice (Priority: P1)

As an owner, I want to choose which of my bank accounts receives the payment
for an invoice, so that customers pay into the right account and currency.

**Independent Test**: With a CHF and a EUR account, create a EUR invoice and
select the EUR account. The invoice detail page and the PDF show the EUR
account's IBAN.

**Acceptance Scenarios**:

1. **Given** several active accounts with an IBAN or QR-IBAN, **when** the
   owner creates or edits an invoice, **then** a "Bank account" field lists
   them, with "Automatic" as the default.
2. **Given** "Automatic", **when** the form is shown, **then** it states which
   account the automatic choice currently resolves to.
3. **Given** an account whose currency differs from the invoice currency,
   **when** it is selected, **then** the form warns about the mismatch without
   blocking the save.
4. **Given** an account of another organization, inactive, or deleted,
   **when** it is submitted, **then** validation rejects it.

### User Story 2 - Default account per customer (Priority: P1)

As an owner, I want to store a default receiving account on a customer, so
that invoices for that customer use it without manual selection.

**Acceptance Scenarios**:

1. **Given** a customer with a EUR default account, **when** a EUR invoice is
   created on "Automatic", **then** the customer's default account is used.
2. **Given** the same customer, **when** a CHF invoice is created, **then** the
   customer default is skipped because its currency does not match.
3. **Given** the default account is deactivated, **then** it is ignored.

### User Story 3 - Pick an account in the invoice currency (Priority: P1)

**Given** no selection and no matching customer default, **when** a EUR invoice
is created, **then** an active EUR account is used (the invoicing default
first), before falling back to the organization's default invoicing account.

### User Story 4 - Payment details for non-Swiss accounts (Priority: P1)

The Swiss QR-bill only accepts CH/LI IBANs in CHF or EUR. For any other
combination the PDF must still be generated.

**Acceptance Scenarios**:

1. **Given** a LT IBAN in EUR, **when** the PDF is generated, **then** it shows
   a bank transfer block (beneficiary, IBAN, BIC, bank, amount, reference) and
   an EPC QR code ("GiroCode"), and no Swiss QR payment part.
2. **Given** an account outside SEPA or a currency other than EUR, **then** the
   bank transfer block is shown without EPC QR code.
3. **Given** a CH/LI IBAN in CHF or EUR, **then** the Swiss QR-bill is
   unchanged.

## Requirements

- **FR-001**: Invoices store an optional `bank_account_id`; empty means automatic.
- **FR-002**: Contacts store an optional `default_bank_account_id`.
- **FR-003**: Resolution order: invoice selection → customer default in the
  invoice currency → active account in the invoice currency → organization
  default invoicing account.
- **FR-004**: An explicitly selected account overrides a legacy per-invoice
  `qr_iban`; without a selection the legacy value is kept.
- **FR-005**: The payment slip is a Swiss QR-bill only for CH/LI IBANs in CHF
  or EUR, otherwise bank transfer details.
- **FR-006**: The EPC QR payload follows EPC069-12 version 002 and is only
  printed for EUR amounts between 0.01 and 999 999 999.99 to SEPA IBANs.
- **FR-007**: Deleting a bank account sets the references to null (automatic).
- **FR-008**: A bank transfer always prints the account's regular IBAN, in the
  details and in the EPC QR code. A QR-IBAN is only used on a Swiss QR-bill;
  an account whose regular IBAN is outside CH/LI is paid by bank transfer even
  when it also stores a QR-IBAN.
- **FR-009**: When an invoice is issued, the resolved account is stored on the
  invoice. Later changes to the customer or organization default, or archiving
  the account, do not change the payment details of an issued invoice. Drafts
  keep following the automatic resolution.

## Out of Scope

- Changing the currency of existing accounts or converting amounts.
- Payment reconciliation by receiving account.
