<script setup>
import { useForm } from '@inertiajs/vue3'
import AppLayout from '@/Components/AppLayout.vue'
import Card from '@/Components/UI/Card.vue'
import CardHeader from '@/Components/UI/CardHeader.vue'
import CardTitle from '@/Components/UI/CardTitle.vue'
import CardContent from '@/Components/UI/CardContent.vue'
import DataTable from '@/Components/UI/DataTable.vue'
import FormInput from '@/Components/UI/FormInput.vue'
import FormSelect from '@/Components/UI/FormSelect.vue'
import Button from '@/Components/UI/Button.vue'
import ExportDropdown from '@/Components/UI/ExportDropdown.vue'
import SharePrintButton from '@/Components/UI/SharePrintButton.vue'
import { useFormatters } from '@/lib/useFormatters'
import { useTranslations } from '@/lib/useTranslations'
import { analyticalFilters, costCenterLabel } from '@/lib/costCenters'
import { computed } from 'vue'

const props = defineProps({
  report: Object,
  costCenters: Array,
  filters: Object,
})

const { t } = useTranslations()
const { formatCurrency, formatDate } = useFormatters()

const applied = computed(() => analyticalFilters(props.filters))
const form = useForm({
  from: applied.value.from,
  to: applied.value.to,
  cost_center_id: applied.value.cost_center_id ?? '',
})

const costCenterOptions = computed(() => [
  { value: '', label: t('all') },
  ...props.costCenters.map(center => ({
    value: String(center.id),
    label: center.is_active === false
      ? `${costCenterLabel(center)} (${t('inactive')})`
      : costCenterLabel(center),
  })),
])

const appliedCenter = computed(() => {
  const id = applied.value.cost_center_id ?? ''
  return costCenterOptions.value.find(option => option.value === id)?.label ?? `#${id}`
})

const pendingChanges = computed(() => form.from !== applied.value.from
  || form.to !== applied.value.to
  || form.cost_center_id !== (applied.value.cost_center_id ?? ''))

function applyFilter() {
  form.transform(analyticalFilters).get('/accounting/analytical-report', { preserveState: true })
}

const columns = [
  { key: 'code', label: t('code') },
  { key: 'name', label: t('account') },
  { key: 'balance', label: t('balance'), class: 'text-right', format: v => formatCurrency(v) },
]
</script>

<template>
  <AppLayout :title="t('analytical_report')">
    <p class="mb-4 text-sm text-[hsl(var(--muted-foreground))]">{{ t('analytical_report_desc') }}</p>

    <div class="mb-6 flex flex-wrap items-end justify-between gap-4 print:hidden">
      <form class="flex min-w-0 flex-wrap items-end gap-4" @submit.prevent="applyFilter">
        <FormInput id="from" v-model="form.from" type="date" :label="t('from')" :error="form.errors.from" required />
        <FormInput id="to" v-model="form.to" type="date" :label="t('to')" :error="form.errors.to" required />
        <FormSelect
          id="cost_center_id"
          v-model="form.cost_center_id"
          class="min-w-0 max-w-full"
          :label="t('cost_center')"
          :options="costCenterOptions"
          :error="form.errors.cost_center_id"
        />
        <Button type="submit" :disabled="form.processing">{{ t('apply') }}</Button>
      </form>
      <p v-if="pendingChanges" role="status" class="text-sm text-[hsl(var(--muted-foreground))]">
        {{ t('analytical_report_apply_filters') }}
      </p>
      <div v-else class="flex items-center gap-2">
        <SharePrintButton :title="t('analytical_report')" />
        <ExportDropdown base-url="/accounting/analytical-report/export" :params="applied" />
      </div>
    </div>
    <p class="mb-4 text-sm print:block" :class="{ hidden: !pendingChanges }">
      {{ formatDate(applied.from) }} – {{ formatDate(applied.to) }} · {{ t('cost_center') }} · {{ appliedCenter }}
    </p>

    <div class="space-y-6">
      <Card>
        <CardHeader><CardTitle>{{ t('revenue') }}</CardTitle></CardHeader>
        <CardContent>
          <DataTable v-if="report.revenue?.length" :columns="columns" :rows="report.revenue" />
          <p v-else class="text-sm text-[hsl(var(--muted-foreground))]">{{ t('no_data') }}</p>
          <div class="mt-4 flex justify-between border-t pt-3 text-sm font-semibold">
            <span>{{ t('total_revenue') }}</span>
            <span>{{ formatCurrency(report.total_revenue) }}</span>
          </div>
        </CardContent>
      </Card>

      <Card>
        <CardHeader><CardTitle>{{ t('expenses') }}</CardTitle></CardHeader>
        <CardContent>
          <DataTable v-if="report.expenses?.length" :columns="columns" :rows="report.expenses" />
          <p v-else class="text-sm text-[hsl(var(--muted-foreground))]">{{ t('no_data') }}</p>
          <div class="mt-4 flex justify-between border-t pt-3 text-sm font-semibold">
            <span>{{ t('total_expenses') }}</span>
            <span>{{ formatCurrency(report.total_expenses) }}</span>
          </div>
        </CardContent>
      </Card>

      <Card>
        <CardContent>
          <div class="flex justify-between text-lg font-bold">
            <span>{{ t('net_profit') }}</span>
            <span :class="report.net_profit >= 0 ? 'text-green-600' : 'text-red-600'">
              {{ formatCurrency(report.net_profit) }}
            </span>
          </div>
        </CardContent>
      </Card>
    </div>
  </AppLayout>
</template>
