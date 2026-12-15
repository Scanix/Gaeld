export function costCenterLabel(center, id = null) {
  if (center) return `${center.code} — ${center.name}`
  return id == null ? '—' : `#${id}`
}

export function costCenterOptions(centers, t, selected, previous) {
  const options = centers.map(center => ({
    value: String(center.id),
    label: costCenterLabel(center),
  }))
  const value = String(selected ?? '')

  // Keep a historical assignment visible, without offering it on other lines.
  if (value && !options.some(option => option.value === value)) {
    const original = String(previous?.id) === value ? previous : null
    options.unshift({ value, label: `${costCenterLabel(original, value)} (${t('inactive')})`, disabled: true })
  }

  return [{ value: '', label: t('none') }, ...options]
}

export function contactCostCenterData(data, centers, originalId = null) {
  const { default_cost_center_id: selected, ...contact } = data
  if (!centers || String(selected ?? '') === String(originalId ?? '')) return contact
  return { ...contact, default_cost_center_id: selected || null }
}

export function journalLine(line = {}) {
  return {
    ...(line.id != null ? { id: line.id } : {}),
    account_id: String(line.account_id ?? ''),
    debit: String(line.debit || '0.00'),
    credit: String(line.credit || '0.00'),
    description: line.description || '',
    cost_center_id: String(line.cost_center_id ?? ''),
  }
}

export function journalEntryData(data, centers) {
  return {
    ...data,
    lines: data.lines.map(({ cost_center_id, ...line }) =>
      centers ? { ...line, cost_center_id: cost_center_id || null } : line
    ),
  }
}

export function analyticalFilters({ from, to, cost_center_id }) {
  const filters = { from, to }
  if (cost_center_id != null && cost_center_id !== '') filters.cost_center_id = String(cost_center_id)
  return filters
}
