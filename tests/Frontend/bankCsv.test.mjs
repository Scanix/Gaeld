import test from 'node:test'
import assert from 'node:assert/strict'
import { bankCsvHeaders, detectBankDelimiter } from '../../resources/js/lib/bankCsv.js'

test('the statement preview respects the UTF-8 signature, separators and quoted fields', () => {
  const csv = '\uFEFF"Devise";Date;"Nom; ""client""";Montant\r\nCHF;2026-04-02;Test;0,50'
  assert.equal(detectBankDelimiter(csv), ';')
  assert.equal(detectBankDelimiter('Date,"Client; ref; text; name",Amount'), ',')
  assert.deepEqual(bankCsvHeaders(csv, ';'), ['Devise', 'Date', 'Nom; "client"', 'Montant'])
  assert.equal(bankCsvHeaders(csv, ',').length, 1)
})

test('a new delimiter recalculates the header, keeping empty columns and embedded newlines', () => {
  for (const [choice, separator] of [[',', ','], ['tab', '\t'], ['|', '|']]) {
    const csv = ['Date', '', '"Text\nA"', 'Amount'].join(separator) + '\n2026-01-01,,A,1'
    assert.equal(detectBankDelimiter(csv), choice)
    assert.deepEqual(bankCsvHeaders(csv, choice), ['Date', '', 'Text\nA', 'Amount'])
  }
  assert.deepEqual(bankCsvHeaders('Date;"Amount', ';'), [])
})
