/**
 * Helpers for choosing the bank account that receives an invoice payment.
 *
 * The automatic choice mirrors App\Domains\Invoicing\Services\InvoiceBankAccountResolver:
 * customer default (same currency) → account in the invoice currency → organization default.
 */

function maskedIban(account) {
  const iban = (account.qr_iban || account.iban || '').replace(/\s+/g, '')
  return iban ? `…${iban.slice(-4)}` : ''
}

export function bankAccountLabel(account) {
  return [account.name, account.currency, maskedIban(account)].filter(Boolean).join(' · ')
}

export function bankAccountOptions(accounts, emptyLabel) {
  return [
    { value: '', label: emptyLabel },
    ...accounts.map((account) => ({ value: String(account.id), label: bankAccountLabel(account) })),
  ]
}

export function automaticBankAccount(accounts, currency, customerDefaultId) {
  const code = (currency || 'CHF').toUpperCase()
  const customerDefault = accounts.find((account) => String(account.id) === String(customerDefaultId ?? ''))
  if (customerDefault && customerDefault.currency?.toUpperCase() === code) return customerDefault

  return accounts.find((account) => account.currency?.toUpperCase() === code)
    ?? accounts.find((account) => account.is_default_for_invoicing)
    ?? accounts[0]
    ?? null
}
