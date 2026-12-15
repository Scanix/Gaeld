<script setup>
import { computed, ref, watch } from 'vue'
import Button from '@/Components/UI/Button.vue'
import FormInput from '@/Components/UI/FormInput.vue'
import FormTextarea from '@/Components/UI/FormTextarea.vue'
import FormSelect from '@/Components/UI/FormSelect.vue'
import SearchableSelect from '@/Components/UI/SearchableSelect.vue'
import { canAssignInvoiceCostCenter, costCenterOptions, duplicateInvoiceLine } from '@/lib/costCenters'
import { useTranslations } from '@/lib/useTranslations'
import { useFormatters } from '@/lib/useFormatters'
import { invoiceAmounts } from '@/lib/invoiceAmounts'
import { invoiceUnitOptions } from '@/lib/invoiceUnits'
import { Plus, Trash2, ArrowUp, ArrowDown, Copy } from 'lucide-vue-next'

const props = defineProps({
  costCenters: Array,
  originalLines: Array,
  modelValue: { type: Array, required: true },
  vatRates: { type: Array, default: () => [] },
  catalogItems: { type: Array, default: () => [] },
  errors: { type: Object, default: () => ({}) },
  currency: { type: String, default: 'CHF' },
  defaultVatRateId: { type: [String, Number], default: null },
  taxTreatment: { type: String, default: 'standard' },
})

const { t } = useTranslations()
const { formatCurrency } = useFormatters()

// The parent always passes a reactive array (e.g. Inertia's useForm data), so
// we mutate it in place rather than emitting update:modelValue for every change.
const lines = computed(() => props.modelValue)

watch(() => props.taxTreatment, (taxTreatment) => {
  if (taxTreatment !== 'reverse_charge') return
  lines.value.forEach(line => { line.vat_rate_id = '' })
}, { immediate: true })

function emptyLine(type = 'item') {
  return {
    type,
    discount_type: 'flat',
    description: '',
    quantity: 1,
    unit_price: 0,
    discount_percent: 0,
    unit: '',
    cost_center_id: '',
    vat_rate_id: type === 'item' && props.defaultVatRateId ? String(props.defaultVatRateId) : '',
  }
}

function addLine(type = 'item') {
  lines.value.push(emptyLine(type))
}

function removeLine(index) {
  if (lines.value.length > 1) {
    lines.value.splice(index, 1)
  }
}

function duplicateLine(index) {
  lines.value.splice(index + 1, 0, duplicateInvoiceLine(lines.value[index], props.costCenters))
}

function centerOptions(line) {
  const original = props.originalLines?.find(item => item.id === line.id)
  return costCenterOptions(props.costCenters, t, line.cost_center_id, original?.cost_center, t('invoice_customer_default'))
}

const selectedCatalogItemId = ref('')

const catalogOptions = computed(() =>
  props.catalogItems.map(c => ({ value: String(c.id), label: c.name }))
)

function addLineFromCatalog(catalogItemId) {
  const item = props.catalogItems.find(c => String(c.id) === String(catalogItemId))
  if (!item) return
  lines.value.push({
    type: 'item',
    discount_type: 'flat',
    description: item.name + (item.description ? ` \u2013 ${item.description}` : ''),
    quantity: 1,
    unit_price: item.default_unit_price ?? 0,
    discount_percent: 0,
    unit: '',
    cost_center_id: '',
    vat_rate_id: item.default_vat_rate_id ? String(item.default_vat_rate_id) : (props.defaultVatRateId ? String(props.defaultVatRateId) : ''),
  })
  // Reset so the same catalog item can be picked again for another line.
  selectedCatalogItemId.value = ''
}

watch(selectedCatalogItemId, (id) => {
  if (id) addLineFromCatalog(id)
})

function moveLine(index, direction) {
  const target = index + direction
  if (target < 0 || target >= lines.value.length) return
  const arr = lines.value
  const [moved] = arr.splice(index, 1)
  arr.splice(target, 0, moved)
}

const vatOptions = computed(() => [
  { value: '', label: t('no_vat') },
  ...(props.taxTreatment === 'reverse_charge'
    ? []
    : props.vatRates.map(v => ({ value: v.id, label: `${v.name} (${v.rate}%)` }))),
])

const lineTypeOptions = computed(() => [
  { value: 'item', label: t('line_type_item') },
  { value: 'discount', label: t('line_type_discount') },
  { value: 'text', label: t('line_type_text') },
])

function lineTypeLabel(type) {
  return lineTypeOptions.value.find(option => option.value === type)?.label ?? type
}

const unitOptions = computed(() => invoiceUnitOptions(t))

const discountTypeOptions = computed(() => [
  { value: 'flat', label: t('discount_flat') },
  { value: 'percentage', label: t('discount_percentage') },
])

const amounts = computed(() => invoiceAmounts(lines.value, props.vatRates, props.taxTreatment))
const subtotal = computed(() => amounts.value.subtotal)
const vatTotal = computed(() => amounts.value.vatTotal)
const total = computed(() => amounts.value.total)

defineExpose({ subtotal, vatTotal, total })
</script>

<template>
  <div>
    <div class="mb-3 flex items-start justify-between gap-4">
      <div>
        <h3 class="text-sm font-medium">{{ t('line_items') }}</h3>
        <p class="mt-1 text-xs text-[hsl(var(--muted-foreground))]">{{ t('invoice_line_items_hint') }}</p>
      </div>
      <span class="shrink-0 text-xs tabular-nums text-[hsl(var(--muted-foreground))]">{{ lines.length }} {{ t('line_items') }}</span>
    </div>
    <div class="space-y-3">
      <div
        v-for="(line, i) in lines"
        :key="i"
        :class="[
          'rounded-lg border p-4 shadow-sm xl:p-5',
          line.type === 'discount' ? 'border-[hsl(var(--destructive)/0.35)] bg-[hsl(var(--destructive)/0.045)]' : line.type === 'text' ? 'border-[hsl(var(--border))] bg-[hsl(var(--muted)/0.3)]' : 'border-[hsl(var(--border))] bg-[hsl(var(--card))]',
        ]"
      >
        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-[hsl(var(--border))] pb-3">
          <div class="flex items-center gap-2">
            <span class="text-xs font-semibold uppercase tracking-[0.08em] text-[hsl(var(--muted-foreground))]">{{ t('line_items') }} {{ i + 1 }}</span>
            <span class="rounded-full bg-[hsl(var(--muted))] px-2 py-1 text-xs font-medium text-[hsl(var(--foreground))]">{{ lineTypeLabel(line.type) }}</span>
          </div>
          <div class="flex items-center gap-1">
            <Button type="button" variant="ghost" size="icon" :disabled="i === 0" :title="t('move_line_up')" @click="moveLine(i, -1)">
              <ArrowUp class="h-4 w-4" />
            </Button>
            <Button type="button" variant="ghost" size="icon" :disabled="i === lines.length - 1" :title="t('move_line_down')" @click="moveLine(i, 1)">
              <ArrowDown class="h-4 w-4" />
            </Button>
            <Button type="button" variant="ghost" size="icon" :title="t('duplicate_line')" @click="duplicateLine(i)">
              <Copy class="h-4 w-4" />
            </Button>
            <Button type="button" variant="ghost" size="icon" :disabled="lines.length <= 1" :title="t('delete')" @click="removeLine(i)">
              <Trash2 class="h-4 w-4" />
            </Button>
          </div>
        </div>

        <div class="mt-4 grid grid-cols-1 gap-4 lg:grid-cols-[minmax(10rem,0.8fr)_minmax(0,2fr)]">
          <div class="min-w-0">
            <FormSelect
              :id="`line-type-${i}`"
              v-model="line.type"
              :label="t('type')"
              :options="lineTypeOptions"
            />
            <FormSelect
              v-if="line.type === 'discount'"
              :id="`line-discount-type-${i}`"
              v-model="line.discount_type"
              :label="t('discount_mode')"
              :options="discountTypeOptions"
              class="mt-4"
            />
            <FormSelect
              v-if="costCenters && canAssignInvoiceCostCenter(line)"
              :id="`line-cost-center-${i}`"
              v-model="line.cost_center_id"
              :label="t('cost_center')"
              :options="centerOptions(line)"
              :error="errors[`lines.${i}.cost_center_id`]"
              class="mt-4"
            />
            <p v-if="errors[`lines.${i}.id`]" role="alert" class="mt-2 text-xs text-[hsl(var(--destructive))]">
              {{ errors[`lines.${i}.id`] }}
            </p>
          </div>
          <div>
          <FormTextarea
            :id="`line-desc-${i}`"
            v-model="line.description"
            :label="t('description')"
            :error="errors[`lines.${i}.description`]"
            :rows="3"
            required
          />
          </div>
        </div>

        <template v-if="line.type !== 'text'">
          <div
            :class="[
              'mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2',
              line.type === 'item'
                ? 'xl:grid-cols-[minmax(14rem,1.2fr)_minmax(10rem,1fr)_minmax(7rem,.6fr)_minmax(12rem,1.15fr)_minmax(10rem,.9fr)]'
                : 'xl:grid-cols-[minmax(7rem,.65fr)_minmax(11rem,1fr)_minmax(13rem,1.25fr)_minmax(10rem,.9fr)]',
            ]"
          >
            <div :class="line.type === 'item' ? 'grid grid-cols-[minmax(0,1fr)_minmax(0,1.15fr)] gap-2' : ''">
              <FormInput
                :id="`line-qty-${i}`"
                v-model="line.quantity"
                type="number"
                step="0.01"
                :label="t('qty')"
                :error="errors[`lines.${i}.quantity`]"
                :readonly="line.type === 'discount' && line.discount_type === 'percentage'"
                required
              />
              <FormSelect
                v-if="line.type === 'item'"
                :id="`line-unit-${i}`"
                v-model="line.unit"
                :label="t('line_unit')"
                :options="unitOptions"
                :error="errors[`lines.${i}.unit`]"
              />
            </div>
            <FormInput
              :id="`line-price-${i}`"
              v-model="line.unit_price"
              type="number"
              step="0.01"
              :label="line.type === 'discount' ? (line.discount_type === 'percentage' ? t('discount_percentage') : t('line_type_discount')) : t('unit_price')"
              :error="errors[`lines.${i}.unit_price`]"
              :hint="line.type === 'item' ? t('negative_price_hint') : undefined"
              required
            />
            <FormInput
              v-if="line.type === 'item'"
              :id="`line-discount-${i}`"
              v-model="line.discount_percent"
              type="number"
              step="0.01"
              placeholder="0"
              :label="t('line_discount_percent')"
              :error="errors[`lines.${i}.discount_percent`]"
            />
            <div>
              <FormSelect
                :id="`line-vat-${i}`"
                v-model="line.vat_rate_id"
                :label="t('vat')"
                :options="vatOptions"
              />
              <p class="mt-2 text-xs leading-4 text-[hsl(var(--muted-foreground))]">{{ t('tooltip_vat_rate') }}</p>
            </div>
            <div class="flex min-h-11 items-center justify-between rounded-md bg-[hsl(var(--muted)/0.45)] px-3 py-2 text-sm font-semibold tabular-nums sm:col-span-2 xl:col-span-1 xl:justify-end xl:gap-3">
              <span class="text-xs font-medium text-[hsl(var(--muted-foreground))]">{{ t('amount') }}</span>
              <span class="flex flex-col items-end leading-tight">
                <s v-if="amounts.lines[i].hasLineDiscount" class="text-xs font-normal text-[hsl(var(--muted-foreground))]">{{ formatCurrency(amounts.lines[i].gross, currency) }}</s>
                <span :class="line.type === 'discount' ? 'text-[hsl(var(--destructive))]' : 'text-[hsl(var(--foreground))]'">{{ formatCurrency(amounts.lines[i].amount, currency) }}</span>
              </span>
            </div>
          </div>
        </template>
        <div v-else class="mt-4 flex items-center justify-between rounded-md bg-[hsl(var(--muted)/0.45)] px-3 py-3 text-sm text-[hsl(var(--muted-foreground))]">
          <span class="text-xs font-medium">{{ t('amount') }}</span>
          <span>—</span>
        </div>
      </div>
    </div>

    <div class="mt-4 flex flex-wrap items-center gap-2">
      <Button type="button" variant="outline" size="sm" @click="addLine('item')">
        <Plus class="mr-1 h-4 w-4" />
        {{ t('add_line') }}
      </Button>
      <Button type="button" variant="outline" size="sm" @click="addLine('discount')">
        <Plus class="mr-1 h-4 w-4" />
        {{ t('add_discount_line') }}
      </Button>
      <Button type="button" variant="outline" size="sm" @click="addLine('text')">
        <Plus class="mr-1 h-4 w-4" />
        {{ t('add_text_line') }}
      </Button>
      <SearchableSelect
        v-if="catalogOptions.length > 0"
        id="add-from-catalog"
        v-model="selectedCatalogItemId"
        :options="catalogOptions"
        :placeholder="t('add_from_catalog')"
        force-searchable
        class="min-w-64 flex-1 sm:w-72 sm:flex-none"
      />
    </div>

    <p v-if="errors.lines" role="alert" class="mt-4 text-sm text-[hsl(var(--destructive))]">{{ errors.lines }}</p>

    <!-- Running totals -->
    <div class="mt-4 space-y-2 border-t bg-[hsl(var(--muted)/0.2)] px-4 py-4 text-sm sm:ml-auto sm:max-w-sm">
      <div class="flex justify-between text-[hsl(var(--muted-foreground))]">
        <span>{{ t('subtotal') }}</span>
        <span class="tabular-nums">{{ formatCurrency(subtotal, currency) }}</span>
      </div>
      <div class="flex justify-between text-[hsl(var(--muted-foreground))]">
        <span>{{ t('vat_total') }}</span>
        <span class="tabular-nums">{{ formatCurrency(vatTotal, currency) }}</span>
      </div>
      <div class="flex justify-between font-semibold">
        <span>{{ t('total') }}</span>
        <span class="tabular-nums">{{ formatCurrency(total, currency) }}</span>
      </div>
    </div>
  </div>
</template>
