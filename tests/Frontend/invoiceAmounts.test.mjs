import test from 'node:test'
import assert from 'node:assert/strict'
import { invoiceAmounts } from '../../resources/js/lib/invoiceAmounts.js'

const vat = [{ id: 2, rate: '10.00' }]
const item = (price, discount = 0, quantity = 1) => ({
  type: 'item', quantity, unit_price: price, discount_percent: discount, vat_rate_id: '2',
})
const discountLine = (mode, value) => ({ ...item(value), type: 'discount', discount_type: mode })

test('rounds each discounted line and its VAT before summing', () => {
  const amounts = invoiceAmounts([item('0.05', '10.00'), item('0.05', '10.00')], vat)
  assert.deepEqual(amounts.lines.map(line => line.amount), [0.05, 0.05])
  assert.equal(amounts.subtotal, 0.10)
  assert.equal(amounts.vatTotal, 0.02)
  assert.equal(amounts.total, 0.12)
})

test('percentage discount uses all rounded item amounts, independent of line order', () => {
  const amounts = invoiceAmounts([
    discountLine('percentage', '50.00'),
    { ...item(999), type: 'text' },
    item('0.05', 10),
    discountLine('flat', '0.01'),
    item('0.05', 10),
  ], vat)
  assert.deepEqual(amounts.lines.map(line => line.amount), [-0.05, null, 0.05, -0.01, 0.05])
  assert.equal(amounts.subtotal, 0.04)
  assert.equal(amounts.vatTotal, 0.01)
  assert.equal(amounts.total, 0.05)
})

test('preserves legacy truncation and uses the exact unrounded product for a discounted item', () => {
  const amounts = invoiceAmounts([item(0.37, 0, 0.5), item(0.37, '25.00', 0.5)], [])
  assert.deepEqual(amounts.lines.map(line => line.gross), [0.18, 0.18])
  assert.deepEqual(amounts.lines.map(line => line.amount), [0.18, 0.14])
})

test('rounds negative half cents away from zero and omits VAT under reverse charge', () => {
  const lines = [item('-0.05', '10.00')]
  assert.equal(invoiceAmounts(lines, vat).total, -0.06)
  const reversed = invoiceAmounts(lines, vat, 'reverse_charge')
  assert.equal(reversed.lines[0].vat, null)
  assert.equal(reversed.vatTotal, 0)
  assert.equal(reversed.total, -0.05)
})

test('fully discounted items give a zero total with no VAT', () => {
  const amounts = invoiceAmounts([item('99.95', '100.00')], vat)
  assert.equal(amounts.lines[0].gross, 99.95)
  assert.equal(amounts.lines[0].amount, 0)
  assert.equal(amounts.vatTotal, 0)
  assert.equal(amounts.total, 0)
})
