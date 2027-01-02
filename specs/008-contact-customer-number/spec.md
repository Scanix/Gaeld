# Feature Specification: Contact Customer Number

**Feature Branch**: `feature/contact-customer-number`

**Created**: 2027-01-02

**Status**: Draft

**Input**: A business keeps a physical card index of its customers, each card
carrying a number. Gäld has no field for that number, so going from a contact
to its card, or from a card to the contact, relies on the name.

## User Scenarios & Testing

### User Story 1 - Record the number (Priority: P1)

As an owner, I want to store my own customer number on a contact.

**Acceptance Scenarios**:

1. **Given** the contact form, **when** the owner enters `0042`, **then** it is
   stored as entered, including leading zeros. The field is optional.
2. **Given** a contact numbered `B-117`, **when** another contact of the same
   organization gets `B-117` or `b-117`, **then** validation rejects it.
3. **Given** a deleted contact, **then** its number stays reserved and the
   error says that it belongs to a deleted contact.
4. **Given** another organization, **then** it can use the same number.

### User Story 2 - Find the contact from the number (Priority: P1)

The contact list shows the number, sorts by it and finds it. Global search and
the contact API search find it too.

### User Story 3 - Print it on invoices (Priority: P2)

1. **Given** a numbered customer, **when** an invoice is created, **then** the
   PDF prints the number with the references, in the invoice language.
2. **Given** an existing invoice, **when** the contact's number changes,
   **then** the invoice keeps its saved number until its customer details are
   explicitly refreshed.
3. **Given** a customer without a number, or a layout that hides references,
   **then** nothing is printed.

## Out of Scope

Automatic numbering, CSV import and numeric sorting (`10` sorts before `9`).
