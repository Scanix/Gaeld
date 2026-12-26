<script setup>
import { ref, computed, watch } from 'vue'
import { bankCsvHeaders, detectBankDelimiter } from '@/lib/bankCsv'
import Modal from '@/Components/UI/Modal.vue'
import Button from '@/Components/UI/Button.vue'
import FormSelect from '@/Components/UI/FormSelect.vue'
import { useTranslations } from '@/lib/useTranslations'

const props = defineProps({
  open: Boolean,
  preview: { type: String, default: '' },
})

const emit = defineEmits(['close', 'confirm'])
const { t } = useTranslations()

const dateCol = ref('')
const amountCol = ref('')
const descriptionCol = ref('')
const referenceCol = ref('')
const currencyCol = ref('')
const delimiter = ref(',')
const headers = computed(() => bankCsvHeaders(props.preview, delimiter.value))

function resetMapping() {
  dateCol.value = ''
  amountCol.value = ''
  descriptionCol.value = ''
  referenceCol.value = ''
  currencyCol.value = ''
}

watch(() => props.open, (open) => {
  if (open) {
    delimiter.value = detectBankDelimiter(props.preview)
    resetMapping()
  }
})
watch(delimiter, resetMapping)

const columnOptions = computed(() => [
  { value: '', label: '—' },
  ...headers.value.map((h, i) => ({ value: String(i), label: h || `#${i + 1}` })),
])

const delimiterOptions = [
  { value: ',', label: t('delimiter_comma') },
  { value: ';', label: t('delimiter_semicolon') },
  { value: 'tab', label: t('delimiter_tab') },
  { value: '|', label: '|' },
]

const currencyOptions = computed(() => [
  { value: '', label: t('csv_currency_auto') },
  ...columnOptions.value.slice(1),
])

const canConfirm = computed(() => dateCol.value !== '' && amountCol.value !== ''
  && dateCol.value !== amountCol.value && ![dateCol.value, amountCol.value].includes(currencyCol.value))

function confirm() {
  if (!canConfirm.value) return
  emit('confirm', {
    mapping: {
      date: parseInt(dateCol.value),
      amount: parseInt(amountCol.value),
      currency: currencyCol.value !== '' ? parseInt(currencyCol.value) : null,
      description: descriptionCol.value !== '' ? parseInt(descriptionCol.value) : null,
      reference: referenceCol.value !== '' ? parseInt(referenceCol.value) : null,
    },
    delimiter: delimiter.value,
  })
}
</script>

<template>
  <Modal :open="open" :title="t('csv_column_mapping')" @close="$emit('close')">
    <div class="space-y-4">
      <p class="text-sm text-[hsl(var(--muted-foreground))]">{{ t('csv_mapping_desc') }}</p>

      <FormSelect
        id="delimiter"
        v-model="delimiter"
        :label="t('csv_delimiter')"
        :options="delimiterOptions"
      />

      <FormSelect
        id="date_col"
        v-model="dateCol"
        :label="t('csv_date_column')"
        :options="columnOptions"
        required
      />

      <FormSelect
        id="amount_col"
        v-model="amountCol"
        :label="t('csv_amount_column')"
        :options="columnOptions"
        required
      />

      <FormSelect
        id="currency_col"
        v-model="currencyCol"
        :label="t('currency')"
        :options="currencyOptions"
      />

      <FormSelect
        id="description_col"
        v-model="descriptionCol"
        :label="t('csv_description_column')"
        :options="columnOptions"
      />

      <FormSelect
        id="reference_col"
        v-model="referenceCol"
        :label="t('csv_reference_column')"
        :options="columnOptions"
      />

      <div class="flex justify-end gap-3">
        <Button variant="outline" @click="$emit('close')">{{ t('cancel') }}</Button>
        <Button :disabled="!canConfirm" @click="confirm">{{ t('start_import') }}</Button>
      </div>
    </div>
  </Modal>
</template>
