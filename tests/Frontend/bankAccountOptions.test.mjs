import test from 'node:test'
import assert from 'node:assert/strict'
import { bankAccountLabel, bankAccountOptions } from '../../resources/js/lib/bankAccountOptions.js'

const foreign = { id: 1, name: 'SEPA', currency: 'EUR', iban: 'DE89 3704 0044 0532 0130 00', qr_iban: 'CH44 3199 9123 0008 8901 2' }
const swiss = { ...foreign, id: 2, name: 'Swiss', currency: 'CHF', iban: 'ch93 0076 2011 6238 5295 7' }

test('a foreign transfer shows the regular IBAN suffix even with a QR-IBAN on file', () => {
  assert.equal(bankAccountLabel(foreign), 'SEPA · EUR · …3000')
  assert.deepEqual(bankAccountOptions([foreign], 'Automatic', 'CHF'), [
    { value: '', label: 'Automatic' },
    { value: '1', label: 'SEPA · EUR · …3000' },
  ])
})

test('the invoice currency determines whether to display a Swiss QR-IBAN', () => {
  assert.equal(bankAccountLabel(swiss), 'Swiss · CHF · …9012')
  assert.equal(bankAccountLabel(swiss, 'eur'), 'Swiss · CHF · …9012')
  assert.equal(bankAccountOptions([swiss], '', 'USD')[1].label, 'Swiss · CHF · …2957')
  assert.equal(bankAccountLabel({ ...swiss, qr_iban: null }), 'Swiss · CHF · …2957')
})

test('a QR-only account shows no misleading suffix when a transfer is required', () => {
  const account = { ...swiss, iban: null }
  assert.equal(bankAccountLabel(account, 'CHF'), 'Swiss · CHF · …9012')
  assert.equal(bankAccountLabel(account, 'USD'), 'Swiss · CHF')
})
