import test from 'node:test'
import assert from 'node:assert/strict'
import { execFileSync } from 'node:child_process'
import { fileURLToPath } from 'node:url'
import { formatQuantityWithUnit, invoiceUnitOptions } from '../../resources/js/lib/invoiceUnits.js'

const root = fileURLToPath(new URL('../../', import.meta.url))
const contract = JSON.parse(execFileSync('php', ['-r', `
    require 'app/Domains/Invoicing/Enums/InvoiceLineUnit.php';
    foreach (['en', 'de', 'fr', 'it'] as $locale) {
        $labels[$locale] = array_filter(require "lang/$locale/app.php",
            static fn (string $key): bool => $key === 'line_unit_none' || str_starts_with($key, 'unit_'),
            ARRAY_FILTER_USE_KEY);
    }
    echo json_encode(['codes' => array_column(App\\Domains\\Invoicing\\Enums\\InvoiceLineUnit::cases(), 'value'), 'labels' => $labels]);
`], { cwd: root, encoding: 'utf8' }))

for (const [locale, labels] of Object.entries(contract.labels)) {
  test(`invoice unit choices and compact labels match the ${locale} catalogue and PHP enum`, () => {
    const t = key => {
      assert.ok(labels[key]?.trim(), `Missing ${locale} key ${key}`)
      return labels[key]
    }
    assert.deepEqual(invoiceUnitOptions(t), [
      { value: '', label: labels.line_unit_none },
      ...contract.codes.map(code => ({ value: code, label: labels[`unit_${code}`] })),
    ])
    for (const code of contract.codes) {
      assert.equal(formatQuantityWithUnit(t, '1.25', code), `1.25 ${labels[`unit_short_${code}`]}`)
    }
    assert.equal(formatQuantityWithUnit(t, '1.25', null), '1.25')
    assert.equal(formatQuantityWithUnit(t, '1.25', ''), '1.25')
  })
}
