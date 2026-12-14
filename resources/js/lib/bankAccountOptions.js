/**
 * Helpers for choosing the bank account that receives an invoice payment.
 *
 * The automatic choice mirrors App\Domains\Invoicing\Services\InvoiceBankAccountResolver:
 * customer default (same currency) → account in the invoice currency → organization default.
 */

// Keep the suffix consistent with InvoiceBankAccountResolver::slipFor.
// Contacts preview the account's own currency. Invoices use the document currency.
function maskedIban(account, currency) {
  const regular = (account.iban || '').replace(/\s+/g, '')
  const qr = (account.qr_iban || '').replace(/\s+/g, '')
  const swiss = /^(CH|LI)/i
  const useQr = ['CHF', 'EUR'].includes((currency || account.currency || 'CHF').toUpperCase())
    && (!regular || swiss.test(regular)) && swiss.test(qr)
  const iban = useQr ? qr : regular
  return iban ? `…${iban.slice(-4)}` : ''
}

export function bankAccountLabel(account, currency) {
  return [account.name, account.currency, maskedIban(account, currency)].filter(Boolean).join(' · ')
}

export function bankAccountOptions(accounts, emptyLabel, currency) {
  return [
    { value: '', label: emptyLabel },
    ...accounts.map((account) => ({ value: String(account.id), label: bankAccountLabel(account, currency) })),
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
