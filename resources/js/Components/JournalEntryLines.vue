<script setup>
import { computed } from 'vue'
import { Trash2 } from 'lucide-vue-next'
import FormSelect from '@/Components/UI/FormSelect.vue'
import FormInput from '@/Components/UI/FormInput.vue'
import Button from '@/Components/UI/Button.vue'
import { costCenterOptions } from '@/lib/costCenters'
import { useTranslations } from '@/lib/useTranslations'

const props = defineProps({
  accounts: { type: Array, required: true },
  costCenters: Array,
  originalLines: Array,
  requireAmounts: Boolean,
  errors: { type: Object, required: true },
})

const lines = defineModel({ type: Array, required: true })
const emit = defineEmits(['remove'])
const { t } = useTranslations()

const accountOptions = computed(() => [
  { value: '', label: t('select_placeholder') },
  ...props.accounts.map(a => ({ value: String(a.id), label: `${a.code} — ${a.name}` })),
])

function centerOptions(line) {
  const original = props.originalLines?.find(item => item.id === line.id)
  return costCenterOptions(props.costCenters, t, line.cost_center_id, original?.cost_center)
}

function lineError(index, field) {
  return props.errors[`lines.${index}.${field}`]
}
</script>

<template>
  <div class="space-y-3">
    <div
      v-for="(line, index) in lines"
      :key="line.id ?? `new-${index}`"
      class="grid grid-cols-12 items-start gap-2 border-b border-[hsl(var(--border))] pb-3 last:border-0 last:pb-0"
    >
      <FormSelect
        :id="`account_${index}`"
        v-model="line.account_id"
        class="col-span-12 min-w-0"
        :class="costCenters ? 'sm:col-span-6' : 'sm:col-span-5'"
        :label="t('account')"
        :options="accountOptions"
        :error="lineError(index, 'account_id')"
        required
      />
      <FormSelect
        v-if="costCenters"
        :id="`cost_center_id_${index}`"
        v-model="line.cost_center_id"
        class="col-span-12 min-w-0 sm:col-span-6"
        :label="t('cost_center')"
        :options="centerOptions(line)"
        :error="lineError(index, 'cost_center_id')"
      />
      <FormInput
        v-for="side in ['debit', 'credit']"
        :id="`${side}_${index}`"
        :key="side"
        v-model="line[side]"
        class="col-span-6 min-w-0"
        :class="costCenters ? 'sm:col-span-3' : 'sm:col-span-2'"
        type="number"
        step="0.01"
        min="0"
        :label="t(side)"
        :required="requireAmounts"
        :error="lineError(index, side)"
      />
      <FormInput
        :id="`line_desc_${index}`"
        v-model="line.description"
        class="col-span-10 min-w-0"
        :class="costCenters ? 'sm:col-span-5' : 'sm:col-span-2'"
        :label="t('description')"
        :error="lineError(index, 'description')"
      />
      <div class="col-span-2 flex justify-end pt-8 sm:col-span-1">
        <Button
          type="button"
          variant="ghost"
          size="icon"
          :aria-label="t('remove')"
          :disabled="lines.length <= 2"
          @click="emit('remove', index)"
        >
          <Trash2 class="h-4 w-4" />
        </Button>
      </div>
      <p v-if="lineError(index, 'id')" role="alert" class="col-span-12 text-xs text-[hsl(var(--destructive))]">
        {{ lineError(index, 'id') }}
      </p>
    </div>
  </div>
</template>
