import assert from 'node:assert/strict'
import test from 'node:test'
import {
  depreciationMethodLabel,
  depreciationMethodOptions,
  depreciationMethodValue,
} from '../../resources/js/lib/assetDepreciation.js'

const t = key => ({ straight_line: 'Linéaire', declining_balance: 'Dégressif' })[key]

test('asset labels and edit selections agree with the stored depreciation method', () => {
  const options = depreciationMethodOptions(t)
  assert.deepEqual(options, [
    { value: 'linear', label: 'Linéaire' },
    { value: 'declining_balance', label: 'Dégressif' },
  ])
  for (const { value, label } of options) {
    assert.equal(depreciationMethodValue(value), value)
    assert.equal(depreciationMethodLabel(value, t), label)
  }
})

test('the old straight-line option maps to the value accepted by the server', () => {
  assert.equal(depreciationMethodValue('straight_line'), 'linear')
  assert.equal(depreciationMethodLabel('straight_line', t), 'Linéaire')
})

test('unknown or absent methods do not silently select declining balance', () => {
  for (const value of [null, undefined, '', 'unsupported']) {
    assert.equal(depreciationMethodValue(value), '')
    assert.equal(depreciationMethodLabel(value, t), '—')
  }
})
