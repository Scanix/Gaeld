/**
 * Units of measure for invoice item lines (UN/ECE Rec. 20 codes).
 * Keep in sync with app/Domains/Invoicing/Enums/InvoiceLineUnit.php.
 */
export const INVOICE_LINE_UNITS = ['H87', 'HUR', 'MIN', 'DAY', 'WEE', 'MON', 'ANN', 'LS', 'KMT', 'MTR', 'MTK', 'KGM', 'LTR']

/** Select options incl. an empty "no unit" entry. */
export function invoiceUnitOptions(t) {
  return [
    { value: '', label: t('line_unit_none') },
    ...INVOICE_LINE_UNITS.map(code => ({ value: code, label: t(`unit_${code}`) })),
  ]
}

/** "3.00" + "HUR" → "3.00 Std." (unit-less quantities are returned unchanged). */
export function formatQuantityWithUnit(t, quantity, unit) {
  return unit ? `${quantity} ${t(`unit_short_${unit}`)}` : `${quantity}`
}
