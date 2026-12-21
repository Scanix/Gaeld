<script setup>
import { ref } from 'vue'
import { useForm, Link } from '@inertiajs/vue3'
import AppLayout from '@/Components/AppLayout.vue'
import Card from '@/Components/UI/Card.vue'
import CardHeader from '@/Components/UI/CardHeader.vue'
import CardTitle from '@/Components/UI/CardTitle.vue'
import CardDescription from '@/Components/UI/CardDescription.vue'
import CardContent from '@/Components/UI/CardContent.vue'
import Button from '@/Components/UI/Button.vue'
import Badge from '@/Components/UI/Badge.vue'
import DataTable from '@/Components/UI/DataTable.vue'
import Modal from '@/Components/UI/Modal.vue'
import FormInput from '@/Components/UI/FormInput.vue'
import FormSelect from '@/Components/UI/FormSelect.vue'
import SearchableSelect from '@/Components/UI/SearchableSelect.vue'
import Breadcrumb from '@/Components/UI/Breadcrumb.vue'
import { useTranslations } from '@/lib/useTranslations'
import { depreciationMethodLabel } from '@/lib/assetDepreciation'
import { useFormatters } from '@/lib/useFormatters'
import { useClosedFiscalYear } from '@/lib/useClosedFiscalYear'
import { buildAccountOptions } from '@/lib/accountOptions'
import { useDocsUrl } from '@/lib/useDocsUrl'
import ClosedYearBanner from '@/Components/UI/ClosedYearBanner.vue'
import EmptyState from '@/Components/UI/EmptyState.vue'
import { computed } from 'vue'

const { t } = useTranslations()
const { formatDate, formatCurrency } = useFormatters()
const { url: docsUrl } = useDocsUrl()
const chartHelpHref = docsUrl('chart-of-accounts')

const props = defineProps({
  asset: Object,
  depreciatedThisMonth: Boolean,
  depreciationHistory: { type: Array, default: () => [] },
  accounts: { type: Array, default: () => [] },
})

const showDisposeModal = ref(false)
const recordForm = useForm({})
const disposeForm = useForm({
  disposal_date: new Date().toISOString().slice(0, 10),
  disposal_amount: '',
  disposal_account_id: null,
})

const accountOptions = buildAccountOptions(props.accounts)

function recordDepreciation() {
  recordForm.post(`/assets/${props.asset.id}/depreciate`)
}

function submitDisposal() {
  disposeForm.post(`/assets/${props.asset.id}/dispose`, {
    onSuccess: () => { showDisposeModal.value = false },
  })
}

// For depreciation: current year; for disposal: disposal_date year
const { isClosed: isCurrentYearClosed, closedYear: currentClosedYear } = useClosedFiscalYear(() => new Date().getFullYear())
const { isClosed: isDisposalYearClosed, closedYear: disposalClosedYear } = useClosedFiscalYear(() => disposeForm.disposal_date)
const isAnyClosed = computed(() => isCurrentYearClosed.value || isDisposalYearClosed.value)
const displayClosedYear = computed(() => currentClosedYear.value ?? disposalClosedYear.value)



const depreciationProgress = computed(() => {
  const purchase = Number(props.asset.purchase_amount)
  if (!purchase) return 0
  const accumulated = purchase - Number(props.asset.net_book_value)
  return Math.min(100, Math.round((accumulated / purchase) * 100))
})

const historyColumns = computed(() => [
  { key: 'depreciation_date', label: t('date') },
  { key: 'amount', label: t('amount'), class: 'text-right' },
  { key: 'book_value_after', label: t('net_book_value'), class: 'text-right' },
  { key: 'journal_entry_id', label: t('journal_entry') },
])
</script>

<template>
  <AppLayout :title="asset.name" help-page="fixed-assets">
    <Breadcrumb :items="[{ label: t('assets'), href: '/assets' }, { label: asset.name }]" class="mb-4" />

    <ClosedYearBanner v-if="isAnyClosed" :year="displayClosedYear" />

    <!-- Asset card -->
    <div class="mb-6 grid grid-cols-1 gap-6 lg:grid-cols-3">
      <Card class="lg:col-span-2">
        <CardHeader>
          <div class="flex items-start justify-between">
            <div>
              <CardTitle>{{ asset.name }}</CardTitle>
              <CardDescription v-if="asset.description">{{ asset.description }}</CardDescription>
            </div>
            <Badge :variant="asset.status === 'active' ? 'default' : asset.status === 'disposed' ? 'destructive' : 'secondary'">
              {{ t('asset_status_' + asset.status) }}
            </Badge>
          </div>
        </CardHeader>
        <CardContent class="space-y-4">
          <div class="grid grid-cols-1 gap-4 text-sm sm:grid-cols-2">
            <div>
              <p class="text-[hsl(var(--muted-foreground))]">{{ t('purchase_date') }}</p>
              <p class="font-medium">{{ formatDate(asset.purchase_date) }}</p>
            </div>
            <div>
              <p class="text-[hsl(var(--muted-foreground))]">{{ t('purchase_amount') }}</p>
              <p class="font-medium font-mono">{{ formatCurrency(asset.purchase_amount) }}</p>
            </div>
            <div>
              <p class="text-[hsl(var(--muted-foreground))]">{{ t('depreciation_method') }}</p>
              <p class="font-medium">{{ depreciationMethodLabel(asset.depreciation_method, t) }}</p>
            </div>
            <div>
              <p class="text-[hsl(var(--muted-foreground))]">{{ t('useful_life') }}</p>
              <p class="font-medium">{{ asset.useful_life_years }} {{ t('years') }}</p>
            </div>
            <div>
              <p class="text-[hsl(var(--muted-foreground))]">{{ t('salvage_value') }}</p>
              <p class="font-medium font-mono">{{ formatCurrency(asset.salvage_value) }}</p>
            </div>
            <div>
              <p class="text-[hsl(var(--muted-foreground))]">{{ t('net_book_value') }}</p>
              <p class="font-medium font-mono text-[hsl(var(--primary))]">{{ formatCurrency(asset.net_book_value) }}</p>
            </div>
          </div>

          <!-- Depreciation progress -->
          <div>
            <div class="mb-1 flex items-center justify-between text-sm">
              <span class="text-[hsl(var(--muted-foreground))]">{{ t('depreciation_progress') }}</span>
              <span class="font-medium">{{ depreciationProgress }}%</span>
            </div>
            <div class="h-2 w-full overflow-hidden rounded-full bg-[hsl(var(--muted))]">
              <div
                class="h-full rounded-full bg-[hsl(var(--primary))] transition-all"
                :style="{ width: depreciationProgress + '%' }"
              />
            </div>
          </div>
        </CardContent>
      </Card>

      <!-- Actions card -->
      <Card>
        <CardHeader>
          <CardTitle>{{ t('actions') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-3">
          <Button
            v-if="asset.status === 'active'"
            :disabled="recordForm.processing || isCurrentYearClosed || depreciatedThisMonth"
            :title="isCurrentYearClosed ? t('fiscal_year_closed_action_disabled') : undefined"
            class="w-full"
            @click="recordDepreciation"
          >
            {{ t('record_depreciation') }}
          </Button>
          <p v-if="depreciatedThisMonth" class="text-sm text-[hsl(var(--muted-foreground))]">
            {{ t('depreciation_already_recorded') }}
          </p>
          <Button
            v-if="asset.status === 'active'"
            variant="destructive"
            :disabled="isCurrentYearClosed"
            :title="isCurrentYearClosed ? t('fiscal_year_closed_action_disabled') : undefined"
            class="w-full"
            @click="showDisposeModal = true"
          >
            {{ t('dispose_asset') }}
          </Button>
          <p v-if="asset.status === 'disposed'" class="text-sm text-[hsl(var(--muted-foreground))]">
            {{ t('asset_disposed_on') }} {{ formatDate(asset.disposed_at) }}
          </p>
        </CardContent>
      </Card>
    </div>

    <!-- Depreciation history -->
    <Card>
      <CardHeader>
        <CardTitle>{{ t('depreciation_history') }}</CardTitle>
      </CardHeader>
      <CardContent>
        <DataTable
          :columns="historyColumns"
          :rows="depreciationHistory"
          :pagination="null"
        >
          <template #cell-depreciation_date="{ row }">
            {{ formatDate(row.depreciation_date) }}
          </template>
          <template #cell-amount="{ row }">
            <span class="font-mono text-red-600 dark:text-red-400">{{ formatCurrency(-row.amount) }}</span>
          </template>
          <template #cell-book_value_after="{ row }">
            <span class="font-mono">{{ formatCurrency(row.book_value_after) }}</span>
          </template>
          <template #cell-journal_entry_id="{ row }">
            <Link
              v-if="row.journal_entry_id"
              :href="`/accounting/journal-entries/${row.journal_entry_id}`"
              class="text-[hsl(var(--primary))] hover:underline text-sm"
            >
              #{{ row.journal_entry_id }}
            </Link>
            <span v-else class="text-[hsl(var(--muted-foreground))]">—</span>
          </template>
        </DataTable>
        <EmptyState v-if="!depreciationHistory.length" :title="t('no_depreciation_history')" />
      </CardContent>
    </Card>

    <!-- Dispose Modal -->
    <Modal :open="showDisposeModal" :title="t('dispose_asset')" @close="showDisposeModal = false">
      <form class="space-y-6" @submit.prevent="submitDisposal">
        <FormInput
          id="disposal_date"
          v-model="disposeForm.disposal_date"
          type="date"
          :label="t('disposal_date')"
          :error="disposeForm.errors.disposal_date"
          required
        />
        <FormInput
          id="disposal_amount"
          v-model="disposeForm.disposal_amount"
          type="number"
          step="0.01"
          min="0"
          :label="t('disposal_amount') + ' (CHF)'"
          :error="disposeForm.errors.disposal_amount"
        />
        <div>
          <SearchableSelect
            id="disposal_account_id"
            v-model="disposeForm.disposal_account_id"
            :label="t('disposal_account')"
            :options="accountOptions"
            group-key="group"
            :placeholder="t('select_account')"
            :error="disposeForm.errors.disposal_account_id"
            :help-href="chartHelpHref"
            :help-label="t('chart_of_accounts')"
          />
        </div>
        <div class="flex justify-end gap-3 pt-2">
          <Button type="button" variant="outline" @click="showDisposeModal = false">{{ t('cancel') }}</Button>
          <Button type="submit" variant="destructive" :disabled="disposeForm.processing" :loading="disposeForm.processing">{{ t('confirm_disposal') }}</Button>
        </div>
      </form>
    </Modal>
  </AppLayout>
</template>
