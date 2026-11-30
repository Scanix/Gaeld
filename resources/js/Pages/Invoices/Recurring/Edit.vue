<script setup>
import { computed } from 'vue'
import { useForm } from '@inertiajs/vue3'
import AppLayout from '@/Components/AppLayout.vue'
import Card from '@/Components/UI/Card.vue'
import CardHeader from '@/Components/UI/CardHeader.vue'
import CardTitle from '@/Components/UI/CardTitle.vue'
import CardContent from '@/Components/UI/CardContent.vue'
import Button from '@/Components/UI/Button.vue'
import FormInput from '@/Components/UI/FormInput.vue'
import FormTextarea from '@/Components/UI/FormTextarea.vue'
import FormSelect from '@/Components/UI/FormSelect.vue'
import SearchableSelect from '@/Components/UI/SearchableSelect.vue'
import Breadcrumb from '@/Components/UI/Breadcrumb.vue'
import { useTranslations } from '@/lib/useTranslations'
import { invoiceUnitOptions } from '@/lib/invoiceUnits'
import { currencyOptions } from '@/lib/contactOptions'
import { Plus, Trash2 } from 'lucide-vue-next'

const props = defineProps({
  recurringInvoice: { type: Object, required: true },
  customers: { type: Array, default: () => [] },
  vatRates: { type: Array, default: () => [] },
})

const { t } = useTranslations()
const unitOptions = computed(() => invoiceUnitOptions(t))

const form = useForm({
  customer_id: props.recurringInvoice.customer_id ?? '',
  frequency: props.recurringInvoice.frequency ?? 'monthly',
  start_date: props.recurringInvoice.next_issue_date ?? '',
  end_date: props.recurringInvoice.end_date ?? '',
  currency: props.recurringInvoice.template_data?.currency ?? 'CHF',
  notes: props.recurringInvoice.template_data?.notes ?? '',
  payment_terms: props.recurringInvoice.template_data?.payment_terms ?? '',
  lines: props.recurringInvoice.template_data?.lines?.length
    ? props.recurringInvoice.template_data.lines.map(l => ({
        description: l.description,
        quantity: l.quantity,
        unit_price: l.unit_price,
        discount_percent: l.discount_percent ?? 0,
        unit: l.unit ?? '',
        vat_rate_id: l.vat_rate_id ?? '',
      }))
    : [{ description: '', quantity: 1, unit_price: 0, discount_percent: 0, unit: '', vat_rate_id: '' }],
})

function addLine() {
  form.lines.push({ description: '', quantity: 1, unit_price: 0, discount_percent: 0, unit: '', vat_rate_id: '' })
}

function removeLine(index) {
  if (form.lines.length > 1) {
    form.lines.splice(index, 1)
  }
}

function submit() {
  form
    .transform((data) => ({
      customer_id: data.customer_id,
      frequency: data.frequency,
      next_issue_date: data.start_date,
      end_date: data.end_date || null,
      template_data: {
        lines: data.lines,
        notes: data.notes,
        currency: data.currency,
        payment_terms: data.payment_terms,
      },
    }))
    .put(`/invoices/recurring/${props.recurringInvoice.uuid}`)
}

const clientOptions = computed(() =>
  props.customers.map(c => ({ value: c.id, label: c.name }))
)

const frequencyOptions = computed(() => [
  { value: 'weekly', label: t('frequency_weekly') },
  { value: 'monthly', label: t('frequency_monthly') },
  { value: 'quarterly', label: t('frequency_quarterly') },
  { value: 'yearly', label: t('frequency_yearly') },
])

const vatOptions = computed(() => [
  { value: '', label: t('no_vat') },
  ...props.vatRates.map(v => ({ value: v.id, label: `${v.name} (${v.rate}%)` })),
])
</script>

<template>
  <AppLayout :title="t('edit_recurring_invoice')">
    <Breadcrumb :items="[
      { label: t('invoices'), href: '/invoices' },
      { label: t('recurring'), href: '/invoices/recurring' },
      { label: t('edit') },
    ]" class="mb-4" />

    <Card class="max-w-5xl">
      <CardHeader>
        <CardTitle>{{ t('edit_recurring_invoice') }}</CardTitle>
      </CardHeader>
      <CardContent>
        <form class="space-y-6" @submit.prevent="submit">
          <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <SearchableSelect
              id="customer_id"
              v-model="form.customer_id"
              :label="t('client')"
              :options="clientOptions"
              :placeholder="t('select_client')"
              :error="form.errors.customer_id"
              required
            />
            <FormSelect
              id="frequency"
              v-model="form.frequency"
              :label="t('frequency')"
              :options="frequencyOptions"
              :error="form.errors.frequency"
              required
            />
            <FormInput
              id="start_date"
              v-model="form.start_date"
              type="date"
              :label="t('start_date')"
              :error="form.errors.next_issue_date"
              required
            />
            <FormInput
              id="end_date"
              v-model="form.end_date"
              type="date"
              :label="t('end_date')"
              :error="form.errors.end_date"
            />
            <FormSelect
              id="currency"
              v-model="form.currency"
              :label="t('currency')"
              :options="currencyOptions(t)"
              :error="form.errors.currency"
            />
          </div>

          <!-- Line items -->
          <div>
            <h3 class="mb-3 text-sm font-medium">{{ t('line_items') }}</h3>
            <div class="space-y-3">
              <div
                v-for="(line, i) in form.lines"
                :key="i"
                class="grid grid-cols-1 gap-4 rounded-lg border border-[hsl(var(--border))] p-4 sm:grid-cols-2 sm:items-end sm:gap-3 xl:grid-cols-[minmax(0,2fr)_minmax(6rem,.7fr)_minmax(8rem,.8fr)_minmax(9rem,1fr)_minmax(6rem,.6fr)_minmax(9rem,1fr)_auto]"
              >
                <div class="min-w-0 sm:col-span-2 xl:col-span-1">
                  <FormInput
                    :id="`line-desc-${i}`"
                    v-model="line.description"
                    :label="t('description')"
                    label-class="xl:sr-only"
                    :error="form.errors[`template_data.lines.${i}.description`]"
                    required
                  />
                </div>
                <div class="min-w-0 sm:col-span-1 xl:col-span-1">
                    <FormInput
                      :id="`line-qty-${i}`"
                      v-model="line.quantity"
                      type="number"
                      step="0.01"
                      :label="t('qty')"
                      label-class="xl:sr-only"
                      :error="form.errors[`template_data.lines.${i}.quantity`]"
                      required
                    />
                </div>
                <div class="min-w-0 sm:col-span-1 xl:col-span-1">
                    <FormSelect
                      :id="`line-unit-${i}`"
                      v-model="line.unit"
                      :label="t('line_unit')"
                      label-class="xl:sr-only"
                      :options="unitOptions"
                      :error="form.errors[`lines.${i}.unit`]"
                    />
                </div>
                <div class="min-w-0 sm:col-span-1 xl:col-span-1">
                    <FormInput
                      :id="`line-price-${i}`"
                      v-model="line.unit_price"
                      type="number"
                      step="0.01"
                      :label="t('unit_price')"
                      label-class="xl:sr-only"
                      :error="form.errors[`template_data.lines.${i}.unit_price`]"
                      required
                    />
                </div>
                <div class="min-w-0 sm:col-span-1 xl:col-span-1">
                    <FormInput
                      :id="`line-discount-${i}`"
                      v-model="line.discount_percent"
                      type="number"
                      step="0.01"
                      placeholder="0"
                      :label="t('line_discount_percent')"
                      label-class="xl:sr-only"
                      :error="form.errors[`template_data.lines.${i}.discount_percent`]"
                    />
                </div>
                <div class="min-w-0 sm:col-span-1 xl:col-span-1">
                    <FormSelect
                      :id="`line-vat-${i}`"
                      v-model="line.vat_rate_id"
                      :label="t('vat')"
                      label-class="xl:sr-only"
                      :options="vatOptions"
                    />
                </div>
                <div class="flex items-end justify-end sm:col-span-1 xl:col-span-1">
                    <Button
                      type="button"
                      variant="ghost"
                      size="icon"
                      :disabled="form.lines.length <= 1"
                      @click="removeLine(i)"
                    >
                      <Trash2 class="h-4 w-4" />
                    </Button>
                </div>
              </div>
            </div>

            <Button type="button" variant="outline" size="sm" class="mt-3" @click="addLine">
              <Plus class="mr-1 h-4 w-4" />
              {{ t('add_line') }}
            </Button>
          </div>

          <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <FormTextarea
              id="notes"
              v-model="form.notes"
              :label="t('notes')"
            />
            <FormInput
              id="payment_terms"
              v-model="form.payment_terms"
              :label="t('payment_terms')"
              :placeholder="t('payment_terms_example')"
            />
          </div>

          <div class="flex flex-wrap justify-end gap-3">
            <Button as="a" href="/invoices/recurring" variant="outline">{{ t('cancel') }}</Button>
            <Button type="submit" :disabled="form.processing" :loading="form.processing">{{ t('save_changes') }}</Button>
          </div>
        </form>
      </CardContent>
    </Card>
  </AppLayout>
</template>
