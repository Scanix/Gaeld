import assert from 'node:assert/strict'
import test from 'node:test'
import { fileURLToPath } from 'node:url'
import vue from '@vitejs/plugin-vue'
import { createServer } from 'vite'
import { h } from 'vue'
import { renderToString } from 'vue/server-renderer'

test('invoice editor renders a new line and a discounted draft with VAT', async (t) => {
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
  const render = line => renderToString(h(Editor, {
    modelValue: [{ type: 'item', description: '', quantity: 1, unit_price: 0, ...line }],
    vatRates: [{ id: 2, name: 'VAT', rate: '10.00' }],
    currency: 'CHF',
  }))

  assert.match(await render({}), /CHF\s*0\.00/)
  const draft = await render({ quantity: 2, unit_price: '50.00', discount_percent: '12.50', vat_rate_id: '2' })
  assert.match(draft, /CHF\s*87\.50/)
  assert.match(draft, /CHF\s*8\.75/)
  assert.match(draft, /CHF\s*96\.25/)
})
