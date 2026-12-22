import test from 'node:test'
import assert from 'node:assert/strict'
import { Mask } from 'maska'
import { MASKS } from '../../resources/js/lib/inputMasks.js'

for (const [name, raw, formatted] of [
  ['iban', 'CH9300762011623852957', 'CH93 0076 2011 6238 5295 7'],
  ['phone', '41791234567', '+41 79 123 45 67'],
  ['postal', '0123', '0123'],
]) {
  test(`${name} input preserves leading zeroes and submits the unformatted value`, () => {
    const mask = new Mask(MASKS[name])
    assert.equal(mask.masked(raw), formatted)
    assert.equal(mask.masked(formatted), formatted)
    assert.equal(mask.unmasked(formatted), raw)
    assert.equal(mask.unmasked(''), '')
  })
}
