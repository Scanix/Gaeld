<script setup>
import Modal from '@/Components/UI/Modal.vue'
import { useTranslations } from '@/lib/useTranslations'
import { useFormatters } from '@/lib/useFormatters'
import { formatQuantityWithUnit } from '@/lib/invoiceUnits'
import { computed } from 'vue'
import { invoiceAmounts } from '@/lib/invoiceAmounts'

const props = defineProps({
  open: Boolean,
  form: Object,
  customers: { type: Array, default: () => [] },
  vatRates: { type: Array, default: () => [] },
})

const emit = defineEmits(['close'])
const { t } = useTranslations()
const { formatCurrency, formatDate } = useFormatters()

const customer = computed(() =>
  props.customers.find(c => String(c.id) === String(props.form.customer_id))
)

const amounts = computed(() => invoiceAmounts(props.form.lines, props.vatRates, props.form.tax_treatment))
const hasLineDiscounts = computed(() => amounts.value.lines.some(line => line.hasLineDiscount))
</script>

<template>
  <Modal :open="open" :title="t('invoice_preview')" @close="$emit('close')">
    <div class="space-y-4 text-sm">
      <!-- Header -->
      <div class="flex justify-between">
        <div>
          <p class="font-semibold">{{ t('invoice') }} {{ form.number || '—' }}</p>
          <p class="text-[hsl(var(--muted-foreground))]">
            {{ form.issue_date ? formatDate(form.issue_date) : '—' }}
          </p>
        </div>
        <div class="text-right">
          <p class="font-medium">{{ customer?.name || t('no_customer') }}</p>
          <p v-if="customer?.email" class="text-[hsl(var(--muted-foreground))]">{{ customer.email }}</p>
        </div>
      </div>

      <!-- Line items -->
      <div class="overflow-x-auto">
      <table class="min-w-[38rem] w-full text-left">
        <thead>
          <tr class="border-b border-[hsl(var(--border))] text-xs text-[hsl(var(--muted-foreground))]">
            <th class="min-w-[14rem] whitespace-nowrap pb-2 pr-3">{{ t('description') }}</th>
            <th class="whitespace-nowrap pb-2 px-3 text-right">{{ t('qty') }}</th>
            <th class="whitespace-nowrap pb-2 px-3 text-right">{{ t('unit_price') }}</th>
            <th v-if="hasLineDiscounts" class="whitespace-nowrap pb-2 px-3 text-right">{{ t('line_discount_percent') }}</th>
            <th class="whitespace-nowrap pb-2 px-3 text-right">{{ t('vat') }}</th>
            <th class="whitespace-nowrap pb-2 pl-3 text-right">{{ t('amount') }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="(line, i) in amounts.lines" :key="i" class="border-b border-[hsl(var(--border))]">
            <td class="py-2 pr-3">{{ line.description || '—' }}</td>
            <td class="whitespace-nowrap py-2 px-3 text-right tabular-nums">
              <template v-if="line.type === 'text' || (line.type === 'discount' && line.discount_type === 'percentage')">—</template>
              <template v-else>{{ formatQuantityWithUnit(t, line.quantity, line.type === 'item' ? line.unit : null) }}</template>
            </td>
            <td class="whitespace-nowrap py-2 px-3 text-right tabular-nums">
              <template v-if="line.type === 'text'">—</template>
              <template v-else-if="line.type === 'discount' && line.discount_type === 'percentage'">{{ line.unit_price }}%</template>
              <template v-else>{{ formatCurrency(line.unit_price, form.currency) }}</template>
            </td>
            <td v-if="hasLineDiscounts" class="whitespace-nowrap py-2 px-3 text-right tabular-nums">
              <template v-if="line.hasLineDiscount">{{ parseFloat(line.discount_percent) }}%</template>
            </td>
            <td class="whitespace-nowrap py-2 px-3 text-right">{{ line.vat ? `${Number(line.vat.rate)}%` : '—' }}</td>
            <td class="whitespace-nowrap py-2 pl-3 text-right tabular-nums">{{ line.amount === null ? '—' : formatCurrency(line.amount, form.currency) }}</td>
          </tr>
        </tbody>
      </table>
      </div>

      <!-- Totals -->
      <div class="space-y-1 border-t border-[hsl(var(--border))] pt-3">
        <div class="flex justify-between text-[hsl(var(--muted-foreground))]">
          <span>{{ t('subtotal') }}</span>
          <span class="tabular-nums">{{ formatCurrency(amounts.subtotal, form.currency) }}</span>
        </div>
        <div class="flex justify-between text-[hsl(var(--muted-foreground))]">
          <span>{{ t('vat_total') }}</span>
          <span class="tabular-nums">{{ formatCurrency(amounts.vatTotal, form.currency) }}</span>
        </div>
        <div class="flex justify-between font-semibold text-base">
          <span>{{ t('total') }}</span>
          <span class="tabular-nums">{{ formatCurrency(amounts.total, form.currency) }}</span>
        </div>
      </div>

      <!-- Notes & payment terms -->
      <div v-if="form.notes || form.payment_terms" class="space-y-2 border-t border-[hsl(var(--border))] pt-3">
        <div v-if="form.payment_terms">
          <span class="text-[hsl(var(--muted-foreground))]">{{ t('payment_terms_days') }}:</span>
          {{ form.payment_terms }} {{ t('days') }}
        </div>
        <div v-if="form.notes">
          <span class="text-[hsl(var(--muted-foreground))]">{{ t('notes') }}:</span>
          <p class="whitespace-pre-line">{{ form.notes }}</p>
        </div>
      </div>
    </div>
  </Modal>
</template>
