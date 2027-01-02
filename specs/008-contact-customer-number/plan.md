# Implementation Plan: Contact Customer Number

- `contacts.customer_number`: nullable `varchar(50)`, with a unique index on
  `(organization_id, lower(customer_number))` that includes deleted contacts.
- `ContactValidationRules::customerNumber()` is shared by the web form and the
  API. It excludes the edited contact, including on API upserts.
- `Contact::toInvoiceSnapshot()` carries the number, only when there is one, so
  existing copies still compare equal.
- `InvoicePdfRenderer::commercialReferences()` prints it in every template and
  follows the existing setting that hides references.
- `ArchiveSnapshotService` omits the column when unused, which keeps historical
  archive hashes stable.
- Installations using Meilisearch run the existing index setup command and
  re-import contacts to search by number.

## Alternatives Considered

- Reusing `external_source` / `external_id`: reserved for API synchronization.
- Reusing the invoice's customer reference: entered per invoice, and it is the
  customer's reference rather than the organization's.
