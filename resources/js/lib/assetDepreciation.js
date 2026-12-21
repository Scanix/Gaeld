const methods = [
  { value: 'linear', key: 'straight_line' },
  { value: 'declining_balance', key: 'declining_balance' },
]

export function depreciationMethodOptions(t) {
  return methods.map(({ value, key }) => ({ value, label: t(key) }))
}

export function depreciationMethodValue(value) {
  // Older forms used the translation key as the option value.
  if (value === 'straight_line') return 'linear'
  return methods.some(method => method.value === value) ? value : ''
}

export function depreciationMethodLabel(value, t) {
  const canonical = depreciationMethodValue(value)
  const method = methods.find(option => option.value === canonical)
  return method ? t(method.key) : '—'
}
