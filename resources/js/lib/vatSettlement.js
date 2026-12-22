export function quarterDates(year, quarter) {
  const starts = ['01-01', '04-01', '07-01', '10-01']
  const ends = ['03-31', '06-30', '09-30', '12-31']
  return { from: `${year}-${starts[quarter - 1]}`, to: `${year}-${ends[quarter - 1]}` }
}

export function vatPeriodMode(period, year, quarter) {
  const dates = quarterDates(year, quarter)
  if (!period?.from || !period?.to) return 'quarter'
  return dates.from === period.from && dates.to === period.to ? 'quarter' : 'custom'
}

// A changed selection can still show the previous report while a request is
// pending. Never use its totals to authorize a different date range.
export function canPostVatPeriod(report, selection) {
  if (!report?.period?.from || !report?.period?.to || report.settlement_status !== 'open') return false
  if (report.period.from !== selection.from_date || report.period.to !== selection.to_date) return false
  return [report.total_output_vat, report.total_input_vat].some(amount => {
    const value = Number(amount)
    return Number.isFinite(value) && value !== 0
  })
}
