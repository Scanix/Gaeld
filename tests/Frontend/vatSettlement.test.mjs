import assert from 'node:assert/strict'
import test from 'node:test'
import { canPostVatPeriod, vatPeriodMode } from '../../resources/js/lib/vatSettlement.js'

const period = { from: '2026-02-01', to: '2026-02-28' }
const report = { period, total_input_vat: '8.10', settlement_status: 'open' }
const selection = { from_date: period.from, to_date: period.to }

test('a monthly or shifted VAT period is not expanded to the calendar quarter on load', () => {
  assert.equal(vatPeriodMode(period, 2026, 1), 'custom')
  assert.equal(vatPeriodMode({ ...period, to: '2026-03-31' }, 2026, 1), 'custom')
  assert.equal(vatPeriodMode({ from: '2026-01-01', to: '2026-03-31' }, 2026, 1), 'quarter')
})

test('only the open and displayed VAT period can be posted', () => {
  assert.equal(canPostVatPeriod(report, selection), true)
  for (const settlement_status of [undefined, 'settled', 'review', 'partial', 'unknown']) {
    assert.equal(canPostVatPeriod({ ...report, settlement_status }, selection), false)
  }
  assert.equal(canPostVatPeriod(report, { ...selection, from_date: '2026-01-01' }), false)
  assert.equal(canPostVatPeriod(report, { ...selection, to_date: '2026-03-31' }), false)
  assert.equal(canPostVatPeriod({ ...report, total_input_vat: '0.00' }, selection), false)
  assert.equal(canPostVatPeriod(null, selection), false)
})
