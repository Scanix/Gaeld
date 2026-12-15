import test from 'node:test'
import assert from 'node:assert/strict'
import {
  analyticalFilters, contactCostCenterData, costCenterLabel,
  costCenterOptions, duplicateInvoiceLine, invoiceCostCenterData, journalEntryData, journalLine,
} from '../../resources/js/lib/costCenters.js'

const active = { id: 3, code: 'M', name: 'Members' }
const inactive = { id: 9, code: 'R', name: 'Retired' }
const t = key => ({ none: 'None', inactive: 'Inactive' })[key]

test('a draft keeps its original line identity and inactive assignment after an adjacent line is removed', () => {
  const line = journalLine({ id: 42, account_id: 7, credit: '68.00', cost_center_id: 9, cost_center: inactive })
  const data = { lines: [journalLine(), line] }
  data.lines.shift()
  data.lines.push(journalLine())
  assert.deepEqual(journalEntryData(data, [active]).lines, [
    { id: 42, account_id: '7', credit: '68.00', debit: '0.00', description: '', cost_center_id: '9' },
    { account_id: '', credit: '0.00', debit: '0.00', description: '', cost_center_id: null },
  ])
  assert.deepEqual(costCenterOptions([active], t, line.cost_center_id, inactive), [
    { value: '', label: 'None' },
    { value: '9', label: 'R — Retired (Inactive)', disabled: true },
    { value: '3', label: 'M — Members' },
  ])
})

test('active and empty choices are explicit, while disabled analytics omits the dimension but retains the line id', () => {
  const line = journalLine({ id: 12, account_id: 7, debit: '68.00', cost_center_id: 3 })
  const entry = { reference: 'N-1', lines: [line] }
  assert.equal(journalEntryData(entry, [active]).lines[0].cost_center_id, '3')
  assert.deepEqual(journalEntryData(entry, null), {
    reference: 'N-1',
    lines: [{ id: 12, account_id: '7', debit: '68.00', credit: '0.00', description: '' }],
  })
  assert.equal(line.cost_center_id, '3')
  line.cost_center_id = ''
  assert.equal(journalEntryData(entry, []).lines[0].cost_center_id, null)
})

test('a stale option is never inherited by a new line or confused with a different center', () => {
  assert.deepEqual(costCenterOptions([active], t, '', inactive).map(option => option.value), ['', '3'])
  assert.equal(costCenterOptions([active], t, '3', inactive).length, 2)
  assert.equal(costCenterOptions([], t, '8', inactive)[1].label, '#8 (Inactive)')
  assert.equal(costCenterLabel(null, 8), '#8')
  assert.equal(costCenterLabel(null), '—')
})

test('contact edits preserve an unchanged default without resubmitting it and allow explicit clearing', () => {
  const contact = { name: 'Lac', default_cost_center_id: '9' }
  assert.deepEqual(contactCostCenterData(contact, [active], 9), { name: 'Lac' })
  assert.deepEqual(contactCostCenterData(contact, undefined), { name: 'Lac' })
  assert.deepEqual(contactCostCenterData({ ...contact, default_cost_center_id: '' }, [], 9),
    { name: 'Lac', default_cost_center_id: null })
  const changed = { ...contact, default_cost_center_id: '3' }
  assert.deepEqual(contactCostCenterData(changed, [active], 9), changed)
  assert.deepEqual(contactCostCenterData(changed, [active]), changed)
})

test('the applied report and both export formats use the same dates and optional center', () => {
  const period = { from: '2026-01-01', to: '2026-12-31' }
  const selected = analyticalFilters({ ...period, cost_center_id: 3 })
  assert.deepEqual(selected, { ...period, cost_center_id: '3' })
  assert.equal(new URLSearchParams(selected).toString(), 'from=2026-01-01&to=2026-12-31&cost_center_id=3')
  for (const value of [null, '', undefined]) {
    assert.deepEqual(analyticalFilters({ ...period, cost_center_id: value }), period)
  }
})

test('invoice overrides apply only to revenue lines and null restores the customer default', () => {
  const data = {
    lines: [
      { id: 12, type: 'item', cost_center_id: '9' },
      { type: 'discount', cost_center_id: '3' },
      { type: 'item', cost_center_id: '' },
      { id: 13, type: 'text', cost_center_id: '3' },
      { type: 'subtotal', cost_center_id: '3' },
    ],
  }
  assert.deepEqual(invoiceCostCenterData(data, [active]).lines, [
    { id: 12, type: 'item', cost_center_id: '9' },
    { type: 'discount', cost_center_id: '3' },
    { type: 'item', cost_center_id: null },
    { id: 13, type: 'text' },
    { type: 'subtotal' },
  ])
  data.lines.reverse()
  const hidden = invoiceCostCenterData(data, undefined).lines
  assert.equal(hidden.some(line => 'cost_center_id' in line), false)
  assert.deepEqual(hidden.at(-1), { id: 12, type: 'item' })
})

test('duplicating a draft invoice line keeps an active override but never its id or inactive assignment', () => {
  const original = { id: 5, type: 'item', cost_center_id: '3' }
  assert.deepEqual(duplicateInvoiceLine(original, [active]), { type: 'item', cost_center_id: '3' })
  assert.deepEqual(duplicateInvoiceLine(original, []), { type: 'item', cost_center_id: '' })
  assert.deepEqual(original, { id: 5, type: 'item', cost_center_id: '3' })
})
