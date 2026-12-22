import test from 'node:test'
import assert from 'node:assert/strict'
import {
  budgetProgress, hasMonthlyActivity, monthlyResult, recentEntriesForMonth, tooltipDetails,
} from '../../resources/js/lib/dashboardMetrics.js'

test('a negative posting or an unpaid forecast alone makes a month visible', () => {
  assert.equal(hasMonthlyActivity({ revenue: ['0.00', '-0.01'] }), true)
  assert.equal(hasMonthlyActivity({ expenses: [-20] }), true)
  assert.equal(hasMonthlyActivity({ forecast: ['125.00'] }), true)
  assert.equal(hasMonthlyActivity({ revenue: [0, '0.00'], expenses: ['-0.00'], forecast: [0] }), false)
  assert.equal(hasMonthlyActivity({}), false)
})

test('monthly results preserve losses and reversals without adding forecast receipts', () => {
  const breakdown = {
    revenue: ['12.45', '-9.10', '0.00', '0.29'],
    expenses: ['25.30', '-2.00', '-54.30', '0.28'],
    forecast: ['100.00', '200.00', '50.00', '0.00'],
  }
  assert.equal(monthlyResult(breakdown, 0), -12.85)
  assert.equal(monthlyResult(breakdown, 1), -7.10)
  assert.equal(monthlyResult(breakdown, 2), 54.30)
  assert.equal(monthlyResult(breakdown, 3), 0.01)
  assert.equal(monthlyResult({ forecast: ['145.00'] }, 0), 0)
})

test('recent journal entries use their calendar month and year without time-zone conversion', () => {
  const entries = [
    { date: '2026-02-01' }, { date: '2026-01-31' }, { date: '2026-01-01' }, { date: '2025-01-31' },
  ]
  assert.deepEqual(recentEntriesForMonth(entries, 2026, 1), entries.slice(1, 3))
  assert.deepEqual(recentEntriesForMonth(entries, 2026, 3), [])
  assert.equal(recentEntriesForMonth(entries, 2026, null), entries)
})

test('the tooltip keeps the signed amount and indicates omitted details', () => {
  const rows = tooltipDetails([
    '3000 Recettes de prestations de services -1’235.15', '3100 12.00', '3200 100.05', '3300 19.00', '3400 1.00',
  ])
  assert.match(rows[0], /^3000 .*….*-1’235\.15$/)
  assert.deepEqual(rows.slice(1), ['3100 12.00', '3200 100.05', '… (+2)'])
  assert.deepEqual(tooltipDetails(), [])
})

test('budget progress bars stay within bounds with negative or zero amounts', () => {
  assert.equal(budgetProgress('-42.90', '100.00'), 0)
  assert.equal(budgetProgress('50.00', '0.00'), 0)
  assert.equal(budgetProgress('50.00', '200.00'), 25)
  assert.equal(budgetProgress('500.00', '200.00'), 100)
})
