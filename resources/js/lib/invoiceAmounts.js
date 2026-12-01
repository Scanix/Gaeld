// Invoice quantities, prices, discounts and VAT rates are stored with two decimals.
const twoDecimals = new Intl.NumberFormat('en-US', {
  useGrouping: false, minimumFractionDigits: 2, maximumFractionDigits: 2,
})

function hundredths(value) {
  if (!Number.isFinite(Number(value))) return 0n
  return BigInt(twoDecimals.format(value || 0).replace('.', ''))
}

function roundHalfUp(numerator, denominator) {
  const half = denominator / 2n
  return (numerator + (numerator < 0n ? -half : half)) / denominator
}

function money(cents) {
  return Number(cents) / 100
}

export function invoiceAmounts(lines, vatRates, taxTreatment = 'standard') {
  const rates = new Map(vatRates.map(rate => [String(rate.id), rate]))
  const amounts = lines.map(line => {
    const type = line.type ?? 'item'
    const gross = hundredths(line.quantity) * hundredths(line.unit_price)
    const discount = type === 'item' ? hundredths(Math.min(Number(line.discount_percent) || 0, 100)) : 0n
    // Undiscounted amounts retain the server's legacy truncation at two decimals.
    const cents = discount > 0n
      ? roundHalfUp(gross * (10000n - discount), 1000000n)
      : gross / 100n
    return { type, gross: money(gross / 100n), cents, hasLineDiscount: discount > 0n }
  })

  const itemSubtotal = amounts.reduce((sum, line) => sum + (line.type === 'item' ? line.cents : 0n), 0n)
  let subtotal = 0n
  let vatTotal = 0n
  const details = lines.map((line, index) => {
    const { type, gross, cents, hasLineDiscount } = amounts[index]
    if (type === 'text') return { ...line, type, gross, hasLineDiscount, amount: null, vat: null }

    let amount = cents
    if (type === 'discount') {
      amount = line.discount_type === 'percentage'
        ? -roundHalfUp(itemSubtotal * hundredths(line.unit_price), 10000n)
        : -cents
    }

    const vat = taxTreatment === 'reverse_charge' ? null : rates.get(String(line.vat_rate_id))
    subtotal += amount
    if (vat) vatTotal += roundHalfUp(amount * hundredths(vat.rate), 10000n)

    return { ...line, type, gross, hasLineDiscount, amount: money(amount), vat }
  })

  return { lines: details, subtotal: money(subtotal), vatTotal: money(vatTotal), total: money(subtotal + vatTotal) }
}
