import assert from 'node:assert/strict'
import test from 'node:test'
import { fileURLToPath } from 'node:url'
import vue from '@vitejs/plugin-vue'
import { createServer } from 'vite'
import { h } from 'vue'
import { renderToString } from 'vue/server-renderer'

async function invoiceEditor(t) {
  const vite = await createServer({
    configFile: false,
    server: { middlewareMode: true, hmr: false, watch: null },
    optimizeDeps: { noDiscovery: true },
    resolve: {
      alias: {
        '@': fileURLToPath(new URL('../../resources/js', import.meta.url)),
        '@inertiajs/vue3': fileURLToPath(new URL('./fixtures/inertia-page.mjs', import.meta.url)),
      },
    },
    plugins: [vue()],
  })
  t.after(() => vite.close())
  const { default: Editor } = await vite.ssrLoadModule('/resources/js/Components/Invoices/InvoiceLineItems.vue')
  return (line, props = {}) => renderToString(h(Editor, {
    modelValue: [{ type: 'item', description: '', quantity: 1, unit_price: 0, ...line }],
    vatRates: [{ id: 2, name: 'VAT', rate: '10.00' }],
    currency: 'CHF',
    ...props,
  }))
}

test('invoice editor renders a new line and a discounted draft with VAT', async (t) => {
  const render = await invoiceEditor(t)

  assert.match(await render({}), /CHF\s*0\.00/)
  const draft = await render({ quantity: 2, unit_price: '50.00', discount_percent: '12.50', vat_rate_id: '2' })
  assert.match(draft, /CHF\s*87\.50/)
  assert.match(draft, /CHF\s*8\.75/)
  assert.match(draft, /CHF\s*96\.25/)
})

test('invoice editor gates cost centers by access and line type and shows the original inactive selection', async (t) => {
  const render = await invoiceEditor(t)
  const active = { id: 7, code: 'A', name: 'Admin' }
  const inactive = { id: 8, code: 'P', name: 'Project' }
  const line = { id: 45, cost_center_id: '8' }
  const props = { costCenters: [active], originalLines: [{ ...line, cost_center: inactive }] }

  assert.doesNotMatch(await render(line), /line-cost-center|P — Project/)
  assert.doesNotMatch(await render({ type: 'text' }, props), /line-cost-center/)
  const item = await render(line, { ...props, errors: { 'lines.0.cost_center_id': 'Unavailable' } })
  assert.match(item, /id="line-cost-center-0"/)
  assert.match(item, /disabled[^>]*>P — Project \(inactive\)/)
  assert.match(item, /Unavailable/)
  const discount = await render({ type: 'discount' }, props)
  assert.match(discount, /invoice_customer_default/)
  assert.match(discount, /A — Admin/)
  assert.doesNotMatch(discount, /P — Project/)
})
