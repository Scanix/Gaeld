export function asNumber(value) {
  const parsed = Number(value)
  return Number.isFinite(parsed) ? parsed : 0
}

export function hasMonthlyActivity(breakdown) {
  return [breakdown.revenue, breakdown.expenses, breakdown.forecast]
    .some(series => Array.isArray(series) && series.some(value => asNumber(value) !== 0))
}

// Only posted amounts contribute to the result. An open invoice can already
// have generated revenue even though its payment is still forecast.
export function monthlyResult(breakdown, index) {
  const revenue = Math.round(asNumber(breakdown.revenue?.[index]) * 100)
  const expenses = Math.round(asNumber(breakdown.expenses?.[index]) * 100)
  return (revenue - expenses) / 100
}

export function budgetProgress(actual, budget) {
  const target = asNumber(budget)
  return target > 0 ? Math.max(0, Math.min(100, asNumber(actual) / target * 100)) : 0
}

export function recentEntriesForMonth(entries, year, month) {
  if (!month) return entries
  // These are accounting dates, independent of the viewer's time zone.
  const prefix = `${year}-${String(month).padStart(2, '0')}-`
  return entries.filter(entry => typeof entry.date === 'string' && entry.date.startsWith(prefix))
}

// Chart.js renders its tooltip inside the canvas. Keep the signed amounts
// visible on small screens, even with many accounts or long labels.
export function tooltipDetails(items = []) {
  const details = items.slice(0, 3).map(item =>
    item.length > 36 ? `${item.slice(0, 14)}…${item.slice(-20)}` : item
  )
  if (items.length > details.length) details.push(`… (+${items.length - details.length})`)
  return details
}
