<script setup>
import { useForm, router, usePage } from '@inertiajs/vue3'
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
import ConfirmDialog from '@/Components/UI/ConfirmDialog.vue'
import DropdownMenu from '@/Components/UI/DropdownMenu.vue'
import FormInput from '@/Components/UI/FormInput.vue'
import FormSelect from '@/Components/UI/FormSelect.vue'
import { useFormatters } from '@/lib/useFormatters'
import { costCenterLabel } from '@/lib/costCenters'
import { useTranslations } from '@/lib/useTranslations'
import { formatQuantityWithUnit } from '@/lib/invoiceUnits'
import { ref, computed, watch } from 'vue'
import { Pencil, Trash2, Copy, Download, Paperclip, Ban, FileMinus, Bell, Mail, Eye, X, RotateCcw, RefreshCw, ExternalLink } from 'lucide-vue-next'
import Breadcrumb from '@/Components/UI/Breadcrumb.vue'
import HelpText from '@/Components/HelpText.vue'

const props = defineProps({
  invoice: Object,
  costCenters: Array,
  canForceDelete: { type: Boolean, default: false },
  canRecordPayment: { type: Boolean, default: false },
  canUpdatePayment: { type: Boolean, default: false },
  canSend: { type: Boolean, default: false },
  canSendReminder: { type: Boolean, default: false },
  canRevertToDraft: { type: Boolean, default: false },
  canRefreshCustomerSnapshot: { type: Boolean, default: false },
  justificatifUrl: { type: String, default: null },
  bankAccounts: { type: Array, default: () => [] },
  creditNotes: { type: Array, default: () => [] },
  relatedInvoice: { type: Object, default: null },
  reminderCount: { type: Number, default: 0 },
  lastRemindedAt: { type: String, default: null },
  historicalPreview: { type: Boolean, default: false },
  preservedPdfs: { type: Array, default: () => [] },
  hasPreservedPdf: { type: Boolean, default: false },
  hasQrIban: { type: Boolean, default: false },
  paymentAccount: { type: Object, default: null },
  paymentIban: { type: String, default: null },
  paymentSlip: { type: String, default: 'swiss_qr_bill' },
  canManageCompensation: { type: Boolean, default: false },
  canViewLedger: { type: Boolean, default: false },
  supportsCompensation: { type: Boolean, default: false },
  compensationCandidates: { type: Array, default: () => [] },
  compensationAccounts: { type: Array, default: () => [] },
})

const { t } = useTranslations()
const page = usePage()
const selectedVersion = ref(null)
const selectedCopy = computed(() => props.preservedPdfs.find(copy => copy.url === selectedVersion.value))
const copyLabel = copy => t('invoice_preserved_pdf_label', {
  version: copy.version,
  date: formatDate(copy.date),
})
const { formatCurrency, formatDate } = useFormatters()
const invoiceCurrency = computed(() => props.invoice?.currency || 'CHF')
const hasActiveOffset = computed(() => props.invoice?.payments?.some(payment => payment.payment_method === 'compensation'))
const canCancelInvoice = computed(() => ['draft', 'sent', 'overdue'].includes(props.invoice?.status)
  && !props.invoice?.archived_at && !hasActiveOffset.value)
const ledgerCurrency = computed(() => page.props.auth?.currentOrganization?.currency || 'CHF')
function invoiceMoney(amount) {
  return formatCurrency(amount, invoiceCurrency.value)
}
function ledgerMoney(amount) {
  return formatCurrency(amount, ledgerCurrency.value)
}

const showPaymentModal = ref(false)
const paymentToEdit = ref(null)
const compensationToCancel = ref(null)
const cancellingCompensation = ref(false)
const showDeleteDialog = ref(false)
const showReminderDialog = ref(false)
const showCancelDialog = ref(false)
const showRevertToDraftDialog = ref(false)
const showRefreshCustomerSnapshotDialog = ref(false)
const showPurgeDialog = ref(false)
const showJustificatifPreview = ref(false)
const deleting = ref(false)
const cancelling = ref(false)
const revertingToDraft = ref(false)
const purging = ref(false)

const creditNoteForm = useForm({})
const sendForm = useForm({})
const reminderForm = useForm({})
const refreshCustomerSnapshotForm = useForm({ expected_recipient: '' })

function requestCustomerSnapshotRefresh() {
  refreshCustomerSnapshotForm.clearErrors()
  refreshCustomerSnapshotForm.expected_recipient = props.invoice?.customer?.email ?? ''
  showRefreshCustomerSnapshotDialog.value = true
}

function refreshCustomerSnapshot() {
  refreshCustomerSnapshotForm.post(`/invoices/${props.invoice.id}/refresh-customer-snapshot`, {
    preserveScroll: true,
    onSuccess: () => {
      showRefreshCustomerSnapshotDialog.value = false
    },
  })
}

function createCreditNote() {
  creditNoteForm.post(`/invoices/${props.invoice.id}/credit-note`)
}

function sendInvoice() {
  sendForm.post(`/invoices/${props.invoice.id}/send`)
}

function sendReminder() {
  reminderForm.post(`/invoices/${props.invoice.id}/reminder`, {
    onSuccess: () => {
      showReminderDialog.value = false
    },
  })
}

function requestReminder() {
  showReminderDialog.value = true
}

const finalizeForm = useForm({})
const paymentForm = useForm({
  amount: '',
  payment_date: new Date().toISOString().slice(0, 10),
  payment_method: 'bank',
  reference: '',
  bank_account_code: '',
  compensation_mode: 'match',
  transaction_line_id: null,
  counter_account_id: '',
  description: '',
})

const isCompensation = computed(() => paymentForm.payment_method === 'compensation')
const selectedCandidate = computed(() =>
  props.compensationCandidates.find(c => c.transaction_line_id === paymentForm.transaction_line_id) ?? null,
)

function selectCompensationCandidate(candidate) {
  paymentForm.compensation_mode = 'match'
  paymentForm.transaction_line_id = candidate.transaction_line_id
  paymentForm.amount = candidate.suggested_amount
  paymentForm.payment_date = candidate.date
  paymentForm.clearErrors()
}

function selectNewCompensationEntry() {
  paymentForm.compensation_mode = 'create'
  paymentForm.transaction_line_id = null
  paymentForm.amount = amountDue.value.toFixed(2)
  paymentForm.payment_date = new Date().toISOString().slice(0, 10)
  paymentForm.clearErrors()
}

watch(() => paymentForm.payment_method, (method) => {
  if (method !== 'compensation') {
    paymentForm.compensation_mode = 'match'
    paymentForm.transaction_line_id = null
    return
  }
  paymentForm.bank_account_code = ''
  if (props.compensationCandidates.length) {
    selectCompensationCandidate(props.compensationCandidates[0])
  } else {
    selectNewCompensationEntry()
  }
})
const paymentDateForm = useForm({ payment_date: '' })

const amountDue = computed(() => {
  return Math.max(0, parseFloat(props.invoice?.total || 0) - amountPaid.value)
})

const amountPaid = computed(() =>
  (props.invoice?.payments ?? []).reduce((sum, payment) => sum + parseFloat(payment.amount || 0), 0),
)

const paymentProgress = computed(() => {
  const total = parseFloat(props.invoice?.total || 0)

  return total > 0 ? Math.min(100, Math.round((amountPaid.value / total) * 100)) : 0
})

const isOverdue = computed(() => {
  if (!props.invoice?.due_date) return false
  return ['sent', 'overdue'].includes(props.invoice.status)
    && new Date(props.invoice.due_date) < new Date()
})

function finalize() {
  finalizeForm.post(`/invoices/${props.invoice.id}/finalize`)
}

function recordPayment() {
  const amount = parseFloat(paymentForm.amount)

  if (!Number.isFinite(amount) || amount <= 0 || amount > amountDue.value) {
    paymentForm.setError('amount', `${t('amount_due')}: ${invoiceMoney(amountDue.value)}`)
    return
  }

  if (isCompensation.value && paymentForm.compensation_mode === 'match') {
    if (!selectedCandidate.value) {
      paymentForm.setError('transaction_line_id', t('compensation_select_entry'))
      return
    }
    if (amount > parseFloat(selectedCandidate.value.available_amount)) {
      paymentForm.setError('amount', `${t('compensation_available')}: ${invoiceMoney(selectedCandidate.value.available_amount)}`)
      return
    }
  }

  paymentForm.post(`/invoices/${props.invoice.id}/payment`, {
    onSuccess: () => {
      showPaymentModal.value = false
      paymentForm.reset()
    },
  })
}

function openPaymentModal() {
  paymentForm.amount = amountDue.value.toFixed(2)
  paymentForm.payment_date = new Date().toISOString().slice(0, 10)
  paymentForm.payment_method = 'bank'
  paymentForm.reference = ''
  paymentForm.bank_account_code = ''
  paymentForm.compensation_mode = 'match'
  paymentForm.transaction_line_id = null
  paymentForm.counter_account_id = ''
  paymentForm.description = ''
  paymentForm.clearErrors()
  showPaymentModal.value = true
}

function openPaymentDateModal(payment) {
  paymentToEdit.value = payment
  paymentDateForm.payment_date = payment.payment_date?.slice(0, 10) ?? ''
  paymentDateForm.clearErrors()
}

function updatePaymentDate() {
  if (!paymentToEdit.value) return

  paymentDateForm.patch(`/invoices/${props.invoice.id}/payments/${paymentToEdit.value.id}/date`, {
    preserveScroll: true,
    onSuccess: () => {
      paymentToEdit.value = null
    },
  })
}

function executeCancelCompensation() {
  if (!compensationToCancel.value) return

  cancellingCompensation.value = true
  router.post(`/invoices/${props.invoice.id}/payments/${compensationToCancel.value.id}/cancel-compensation`, {}, {
    preserveScroll: true,
    onFinish: () => {
      cancellingCompensation.value = false
      compensationToCancel.value = null
    },
  })
}

function duplicate() {
  router.post(`/invoices/${props.invoice.id}/duplicate`)
}

function removeJustificatif() {
  router.delete(`/invoices/${props.invoice.id}/justificatif`)
}

function executeDelete() {
  deleting.value = true
  router.delete(`/invoices/${props.invoice.id}`, {
    onFinish: () => { deleting.value = false },
  })
}

function executeCancel() {
  cancelling.value = true
  router.post(`/invoices/${props.invoice.id}/cancel`, {}, {
    onFinish: () => {
      cancelling.value = false
      showCancelDialog.value = false
    },
  })
}

function executeRevertToDraft() {
  revertingToDraft.value = true
  router.post(`/invoices/${props.invoice.id}/revert-to-draft`, {}, {
    onFinish: () => {
      revertingToDraft.value = false
      showRevertToDraftDialog.value = false
    },
  })
}

function executePurge() {
  purging.value = true
  router.delete(`/invoices/${props.invoice.id}/purge`, {
    onFinish: () => {
      purging.value = false
      showPurgeDialog.value = false
    },
  })
}

const hasLineDiscounts = computed(() =>
  (props.invoice.lines ?? []).some(l => l.type === 'item' && parseFloat(l.discount_percent) > 0)
)

const lineColumns = computed(() => [
  { key: 'description', label: t('description') },
  { key: 'quantity', label: t('qty'), class: 'text-right', format: (v, row) => row.type === 'discount' && row.discount_type === 'percentage' ? '—' : formatQuantityWithUnit(t, v, row.type === 'item' ? row.unit : null) },
  { key: 'unit_price', label: t('unit_price'), class: 'text-right', format: (v, row) => row.type === 'discount' && row.discount_type === 'percentage' ? `${v}%` : invoiceMoney(v) },
  ...(hasLineDiscounts.value
    ? [{ key: 'discount_percent', label: t('line_discount_percent'), class: 'text-right', format: (v, row) => row.type === 'item' && parseFloat(v) > 0 ? `${parseFloat(v)}%` : '' }]
    : []),
  { key: 'vat_rate_id', label: t('vat'), class: 'text-right', format: (v, row) => {
    const vr = row.vat_rate ?? row.vatRate
    if (!vr) return '—'
    const amount = row.vat_amount != null ? invoiceMoney(row.type === 'discount' ? -Number(row.vat_amount) : row.vat_amount) : null
    return amount ? `${vr.rate}% (${amount})` : `${vr.rate}%`
  } },
  { key: 'total', label: t('total'), class: 'text-right', format: (v, row) => {
    if (row.type === 'discount') return invoiceMoney(-Number(row.amount))
    return invoiceMoney(row.amount)
  }},
])

const paymentColumns = computed(() => [
  { key: 'payment_date', label: t('date'), format: (v) => formatDate(v) },
  { key: 'amount', label: t('amount'), class: 'text-right', format: (v) => invoiceMoney(v) },
  { key: 'payment_method', label: t('payment_method'), format: (v) => paymentMethodOptions.find(o => o.value === v)?.label || v },
  { key: 'reference', label: t('reference') },
  { key: 'actions', label: '', class: 'text-right w-auto' },
])

const statusVariant = {
  draft: 'secondary',
  sent: 'default',
  paid: 'success',
  overdue: 'destructive',
  cancelled: 'outline',
}

const paymentMethodOptions = [
  { value: 'bank', label: t('bank_transfer') },
  { value: 'cash', label: t('cash') },
  { value: 'card', label: t('card') },
  { value: 'compensation', label: t('payment_method_compensation') },
]

const recordablePaymentMethodOptions = computed(() =>
  paymentMethodOptions.filter(o => o.value !== 'compensation' || props.supportsCompensation),
)

const compensationAccountOptions = computed(() =>
  props.compensationAccounts.map(a => ({ value: a.id, label: `${a.code} ${a.name}` })),
)

const bankAccountOptions = computed(() =>
  props.bankAccounts
    .filter(ba => ba.ledger_account?.code)
    .map(ba => ({ value: ba.ledger_account.code, label: `${ba.name}${ba.iban ? ` (${ba.iban})` : ''}` }))
)
</script>

<template>
  <AppLayout :title="`${t('invoice')} ${invoice?.number}`" help-page="invoices">
    <Breadcrumb :items="[
      { label: t('invoices'), href: '/invoices' },
      { label: invoice?.number },
    ]" />

    <HelpText v-if="invoice?.status !== 'paid' && invoice?.status !== 'cancelled'" :title="t('help_reminders_title')" class="mb-6">
      <p>{{ t('help_reminders_text') }}</p>
    </HelpText>

    <div class="max-w-5xl space-y-6">
      <!-- Header -->
      <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="flex items-center gap-3">
          <div>
            <Badge :variant="statusVariant[invoice?.status] ?? 'secondary'" class="mb-1">
              {{ t('invoice_status_' + invoice?.status) }}
            </Badge>
            <Badge v-if="invoice?.archived_at" variant="secondary" class="mb-1 ml-1">
              {{ t('archived') }}
            </Badge>
            <Badge v-if="invoice?.tax_treatment === 'reverse_charge'" variant="outline" class="mb-1 ml-1">
              {{ t('invoice_tax_treatment_reverse_charge') }}
            </Badge>
            <p class="text-sm text-[hsl(var(--muted-foreground))]">
              {{ invoice?.customer_snapshot?.name ?? invoice?.customer?.name }} &middot; {{ t('issued') }} {{ formatDate(invoice?.issue_date) }} &middot; {{ t('due') }} {{ formatDate(invoice?.due_date) }}
            </p>
          </div>
        </div>
        <div class="flex flex-wrap items-center gap-2">
          <Button
            v-if="invoice?.status === 'draft' && !invoice?.archived_at"
            as="a"
            :href="`/invoices/${invoice.id}/edit`"
            variant="outline"
            size="sm"
          >
            <Pencil class="h-4 w-4 sm:mr-1" />
            <span class="hidden sm:inline">{{ t('edit') }}</span>
          </Button>
          <Button
            v-if="invoice?.status === 'draft' && !invoice?.archived_at"
            variant="outline"
            size="sm"
            :disabled="finalizeForm.processing"
            @click="finalize"
          >
            {{ t('finalize') }}
          </Button>
          <Button
            v-if="canRecordPayment"
            size="sm"
            @click="openPaymentModal"
          >
            {{ t('record_payment') }}
          </Button>
          <Button
            v-if="(historicalPreview ? hasPreservedPdf : hasQrIban) && invoice?.status !== 'draft' && invoice?.status !== 'cancelled'"
            as="a"
            :href="`/invoices/${invoice.id}/qr-pdf`"
            variant="outline"
            size="sm"
          >
            <Download class="h-4 w-4 sm:mr-1" />
            <span class="hidden sm:inline">{{ !historicalPreview && paymentSlip === 'swiss_qr_bill' ? t('download_qr_invoice') : t('download_pdf') }}</span>
          </Button>
          <DropdownMenu>
            <template #default="{ close }">
              <button
                class="flex w-full items-center gap-2 rounded-md px-3 py-2 text-sm text-[hsl(var(--foreground))] hover:bg-[hsl(var(--accent))] hover:text-[hsl(var(--accent-foreground))]"
                @click="duplicate(); close()"
              >
                <Copy class="h-4 w-4 shrink-0" />
                {{ t('duplicate') }}
              </button>
              <button
                v-if="canRefreshCustomerSnapshot"
                class="flex w-full items-center gap-2 rounded-md px-3 py-2 text-sm text-[hsl(var(--foreground))] hover:bg-[hsl(var(--accent))] hover:text-[hsl(var(--accent-foreground))]"
                :disabled="refreshCustomerSnapshotForm.processing"
                @click="requestCustomerSnapshotRefresh(); close()"
              >
                <RefreshCw class="h-4 w-4 shrink-0" />
                {{ t('refresh_customer_snapshot') }}
              </button>
              <button
                v-if="canSend && (!historicalPreview || hasPreservedPdf)"
                class="flex w-full items-center gap-2 rounded-md px-3 py-2 text-sm text-[hsl(var(--foreground))] hover:bg-[hsl(var(--accent))] hover:text-[hsl(var(--accent-foreground))]"
                :disabled="sendForm.processing"
                @click="sendInvoice(); close()"
              >
                <Mail class="h-4 w-4 shrink-0" />
                {{ t('send_invoice_email') }}
              </button>
              <button
                v-if="canSendReminder"
                class="flex w-full items-center gap-2 rounded-md px-3 py-2 text-sm text-[hsl(var(--foreground))] hover:bg-[hsl(var(--accent))] hover:text-[hsl(var(--accent-foreground))]"
                :disabled="reminderForm.processing"
                @click="requestReminder(); close()"
              >
                <Bell class="h-4 w-4 shrink-0" />
                {{ t('send_reminder') }}
              </button>
              <button
                v-if="invoice?.type !== 'credit_note' && (invoice?.status === 'sent' || invoice?.status === 'paid') && !invoice?.archived_at"
                class="flex w-full items-center gap-2 rounded-md px-3 py-2 text-sm text-[hsl(var(--foreground))] hover:bg-[hsl(var(--accent))] hover:text-[hsl(var(--accent-foreground))]"
                :disabled="creditNoteForm.processing"
                @click="createCreditNote(); close()"
              >
                <FileMinus class="h-4 w-4 shrink-0" />
                {{ t('create_credit_note') }}
              </button>
              <button
                v-if="canRevertToDraft"
                class="flex w-full items-center gap-2 rounded-md px-3 py-2 text-sm text-[hsl(var(--foreground))] hover:bg-[hsl(var(--accent))] hover:text-[hsl(var(--accent-foreground))]"
                @click="showRevertToDraftDialog = true; close()"
              >
                <RotateCcw class="h-4 w-4 shrink-0" />
                {{ t('revert_to_draft') }}
              </button>
              <div
                v-if="canCancelInvoice"
                class="my-1 border-t border-[hsl(var(--border))]"
              />
              <button
                v-if="canCancelInvoice"
                class="flex w-full items-center gap-2 rounded-md px-3 py-2 text-sm text-[hsl(var(--destructive))] hover:bg-[hsl(var(--destructive))]/10"
                @click="showCancelDialog = true; close()"
              >
                <Ban class="h-4 w-4 shrink-0" />
                {{ t('cancel_invoice') }}
              </button>
              <button
                v-if="(invoice?.status === 'draft' || invoice?.status === 'cancelled') && !invoice?.archived_at"
                class="flex w-full items-center gap-2 rounded-md px-3 py-2 text-sm text-[hsl(var(--destructive))] hover:bg-[hsl(var(--destructive))]/10"
                @click="showDeleteDialog = true; close()"
              >
                <Trash2 class="h-4 w-4 shrink-0" />
                {{ t('delete') }}
              </button>
              <button
                v-if="canForceDelete"
                class="flex w-full items-center gap-2 rounded-md px-3 py-2 text-sm text-[hsl(var(--destructive))] hover:bg-[hsl(var(--destructive))]/10"
                @click="showPurgeDialog = true; close()"
              >
                <Trash2 class="h-4 w-4 shrink-0" />
                {{ t('purge_invoice') }}
              </button>
            </template>
          </DropdownMenu>
        </div>
      </div>

      <p v-if="historicalPreview" role="note" class="rounded-md border p-3 text-sm">
        {{ t('invoice_historical_preview') }}
      </p>

      <Card v-if="historicalPreview && preservedPdfs.length" class="print:hidden">
        <CardHeader>
          <CardTitle>{{ t('invoice_preserved_pdfs') }}</CardTitle>
          <CardDescription>{{ t('invoice_preserved_pdf_notice') }}</CardDescription>
          <CardDescription>{{ t('invoice_preserved_pdf_scope') }}</CardDescription>
        </CardHeader>
        <CardContent class="space-y-3">
          <div class="flex flex-wrap gap-2">
            <Button
              v-for="copy in preservedPdfs"
              :key="copy.url"
              type="button"
              size="sm"
              variant="outline"
              :aria-pressed="selectedVersion === copy.url"
              @click="selectedVersion = selectedVersion === copy.url ? null : copy.url"
            >
              <Eye class="mr-1.5 h-4 w-4" />
              {{ copyLabel(copy) }}
            </Button>
          </div>
          <div v-if="selectedCopy" class="space-y-2">
            <p class="text-sm font-medium">{{ copyLabel(selectedCopy) }} · {{ t('invoice_preserved_pdf_notice') }}</p>
            <iframe
              :key="selectedCopy.url"
              :title="copyLabel(selectedCopy)"
              :src="selectedCopy.url"
              referrerpolicy="no-referrer"
              class="h-[70dvh] w-full rounded border"
            />
          </div>
        </CardContent>
      </Card>

      <!-- Line Items -->
      <Card>
        <CardHeader>
          <CardTitle>{{ t('line_items') }}</CardTitle>
        </CardHeader>
        <CardContent>
          <DataTable :columns="lineColumns" :rows="invoice?.lines ?? []">
            <template #cell-description="{ value, row }">
              <span class="whitespace-pre-line break-words">{{ value }}</span>
              <span
                v-if="costCenters && row.cost_center_id != null"
                class="block break-words text-xs text-[hsl(var(--muted-foreground))] print:hidden"
              >
                {{ t('cost_center') }} · {{ costCenterLabel(row.cost_center, row.cost_center_id) }}
              </span>
            </template>
          </DataTable>
          <div class="mt-4 flex justify-end">
            <div class="w-full max-w-xs space-y-2 text-sm">
              <div v-if="Number(invoice?.vat_amount ?? 0) !== 0" class="flex justify-between text-[hsl(var(--muted-foreground))]">
                <span>{{ t('subtotal') }}</span>
                <span class="tabular-nums">{{ invoiceMoney(invoice?.subtotal) }}</span>
              </div>
              <div v-if="Number(invoice?.vat_amount ?? 0) !== 0" class="flex justify-between text-[hsl(var(--muted-foreground))]">
                <span>{{ t('vat_total') }}</span>
                <span class="tabular-nums">{{ invoiceMoney(invoice?.vat_amount) }}</span>
              </div>
              <div class="flex justify-between border-t pt-1 font-semibold">
                <span>{{ t('total') }}</span>
                <span class="text-xl tabular-nums">{{ invoiceMoney(invoice?.total) }}</span>
              </div>
              <div v-if="invoice?.payments?.length" class="space-y-2 border-t pt-2">
                <div class="flex justify-between text-[hsl(var(--muted-foreground))]">
                  <span>{{ t('amount') }}</span>
                  <span class="tabular-nums">{{ invoiceMoney(amountPaid) }}</span>
                </div>
                <div class="h-2 overflow-hidden rounded-full bg-[hsl(var(--muted))]" aria-hidden="true">
                  <div class="h-full rounded-full bg-[hsl(var(--primary))] transition-all" :style="{ width: `${paymentProgress}%` }" />
                </div>
                <p class="text-right text-[hsl(var(--muted-foreground))]">
                  {{ t('amount_due') }} {{ invoiceMoney(amountDue) }}
                </p>
              </div>
            </div>
          </div>
        </CardContent>
      </Card>

      <!-- Payment Details -->
      <Card v-if="paymentIban">
        <CardHeader>
          <CardTitle>{{ t('invoice_payment_details') }}</CardTitle>
          <CardDescription>
            {{ paymentSlip === 'swiss_qr_bill' ? t('invoice_payment_slip_swiss_qr_bill') : t('invoice_payment_slip_bank_transfer') }}
          </CardDescription>
        </CardHeader>
        <CardContent>
          <dl class="grid grid-cols-1 gap-3 text-sm sm:grid-cols-3">
            <div v-if="paymentAccount">
              <dt class="text-[hsl(var(--muted-foreground))]">{{ t('invoice_bank_account') }}</dt>
              <dd class="font-medium">{{ paymentAccount.name }}<span v-if="paymentAccount.currency"> · {{ paymentAccount.currency }}</span></dd>
            </div>
            <div>
              <dt class="text-[hsl(var(--muted-foreground))]">{{ t('pdf_iban') }}</dt>
              <dd class="font-mono">{{ paymentIban }}</dd>
            </div>
            <div v-if="paymentAccount?.bank_name">
              <dt class="text-[hsl(var(--muted-foreground))]">{{ t('pdf_bank') }}</dt>
              <dd>{{ paymentAccount.bank_name }}</dd>
            </div>
          </dl>
        </CardContent>
      </Card>

      <!-- Payment History -->
      <Card v-if="invoice?.payments?.length || amountDue > 0">
        <CardHeader>
          <CardTitle>{{ t('payment_history') }}</CardTitle>
          <CardDescription v-if="hasActiveOffset && ['sent', 'overdue'].includes(invoice?.status)">
            {{ t('compensation_cancel_before_invoice') }}
          </CardDescription>
          <CardDescription v-if="invoice?.payments?.length">{{ invoice.payments.length }} {{ t('payments_recorded') }}</CardDescription>
          <CardDescription v-else>{{ t('amount_due') }} {{ invoiceMoney(amountDue) }}</CardDescription>
        </CardHeader>
        <CardContent>
          <DataTable v-if="invoice?.payments?.length" :columns="paymentColumns" :rows="invoice.payments">
            <template #cell-reference="{ row }">
              <a
                v-if="canViewLedger && row.payment_method === 'compensation' && row.journal_entry_id"
                :href="`/accounting/journal-entries/${row.journal_entry_id}`"
                class="inline-flex items-center gap-1 text-[hsl(var(--primary))] hover:underline"
                :title="t('compensation_view_entry')"
              >
                {{ row.reference || row.journal_entry?.reference }}
                <ExternalLink class="h-3 w-3" />
              </a>
              <span v-else>{{ row.reference }}</span>
            </template>
            <template #cell-actions="{ row }">
              <Button
                v-if="canManageCompensation && row.payment_method === 'compensation'"
                variant="ghost"
                size="icon"
                :aria-label="t('compensation_cancel')"
                :title="t('compensation_cancel')"
                @click.stop="compensationToCancel = row"
              >
                <Ban class="h-4 w-4" />
              </Button>
              <Button
                v-else-if="canUpdatePayment && row.payment_method !== 'compensation'"
                variant="ghost"
                size="icon"
                :aria-label="t('edit_payment_date')"
                :title="t('edit_payment_date')"
                @click.stop="openPaymentDateModal(row)"
              >
                <Pencil class="h-4 w-4" />
              </Button>
            </template>
          </DataTable>
          <p v-else class="text-sm text-[hsl(var(--muted-foreground))]">{{ t('no_payments_recorded') }}</p>
        </CardContent>
      </Card>

      <!-- Journal Entry -->
      <Card v-if="invoice?.journal_entry">
        <CardHeader>
          <CardTitle>{{ t('ledger_entry') }}</CardTitle>
          <CardDescription>{{ t('ref') }} {{ invoice.journal_entry.reference }}</CardDescription>
        </CardHeader>
        <CardContent>
          <DataTable
            :columns="[
              { key: 'account', label: t('account'), format: (v) => v ? `${v.code} ${v.name}` : '—' },
              { key: 'debit', label: t('debit'), class: 'text-right', format: (v) => v ? ledgerMoney(v) : '' },
              { key: 'credit', label: t('credit'), class: 'text-right', format: (v) => v ? ledgerMoney(v) : '' },
            ]"
            :rows="invoice.journal_entry.lines ?? []"
          />
        </CardContent>
      </Card>

      <!-- Reminder Info -->
      <Card v-if="reminderCount > 0 || isOverdue">
        <CardHeader>
          <CardTitle class="flex items-center gap-2">
            <Bell class="h-4 w-4" />
            {{ t('reminders_sent') }}
          </CardTitle>
        </CardHeader>
        <CardContent class="space-y-1 text-sm">
          <p>{{ t('reminders_sent') }}: <span class="font-medium">{{ reminderCount }}</span></p>
          <p v-if="lastRemindedAt">{{ t('last_reminded') }}: <span class="font-medium">{{ formatDate(lastRemindedAt) }}</span></p>
        </CardContent>
      </Card>

      <!-- Original Invoice (when viewing a credit note) -->
      <Card v-if="relatedInvoice">
        <CardHeader>
          <CardTitle>{{ t('original_invoice') }}</CardTitle>
        </CardHeader>
        <CardContent>
          <a :href="`/invoices/${relatedInvoice.id}`" class="text-sm text-[hsl(var(--primary))] hover:underline">
            {{ relatedInvoice.number }}
          </a>
        </CardContent>
      </Card>

      <!-- Related Credit Notes -->
      <Card v-if="creditNotes?.length">
        <CardHeader>
          <CardTitle>{{ t('related_credit_notes') }}</CardTitle>
        </CardHeader>
        <CardContent>
          <div class="space-y-1">
            <div v-for="cn in creditNotes" :key="cn.id">
              <a :href="`/invoices/${cn.id}`" class="text-sm text-[hsl(var(--primary))] hover:underline">
                {{ cn.number }}
              </a>
              <span class="ml-2 text-sm text-[hsl(var(--muted-foreground))]">{{ invoiceMoney(cn.total) }}</span>
            </div>
          </div>
        </CardContent>
      </Card>

      <!-- Justificatif -->
      <Card v-if="justificatifUrl">
        <CardHeader>
          <div class="flex items-center justify-between">
            <CardTitle class="flex items-center gap-2">
              <Paperclip class="h-4 w-4" />
              {{ t('justificatif') }}
            </CardTitle>
            <Button
              variant="ghost"
              size="sm"
              @click="removeJustificatif"
            >
              <Trash2 class="mr-1 h-4 w-4" />
              {{ t('remove') }}
            </Button>
          </div>
        </CardHeader>
        <CardContent>
          <div class="flex flex-wrap items-center gap-3">
            <Button variant="outline" size="sm" @click="showJustificatifPreview = true">
              <Eye class="mr-1.5 h-4 w-4" />
              {{ t('view_justificatif') }}
            </Button>
            <a
              :href="justificatifUrl"
              class="inline-flex items-center gap-1.5 text-sm text-[hsl(var(--muted-foreground))] hover:text-[hsl(var(--foreground))] transition-colors"
            >
              <Download class="h-4 w-4" />
              {{ t('download') }}
            </a>
          </div>
        </CardContent>
      </Card>
    </div>

    <!-- Payment Modal -->
    <Modal :open="showPaymentModal" :title="t('record_payment')" @close="showPaymentModal = false">
      <form class="space-y-6" @submit.prevent="recordPayment">
        <FormInput
          id="payment-amount"
          v-model="paymentForm.amount"
          type="number"
          min="0.01"
          :max="amountDue"
          step="0.01"
          :label="`${t('amount')} (${t('due')}: ${invoiceMoney(amountDue)})`"
          :error="paymentForm.errors.amount"
          required
        />
        <FormInput
          id="payment-date"
          v-model="paymentForm.payment_date"
          type="date"
          :label="t('payment_date')"
          :error="paymentForm.errors.payment_date"
          required
        />
        <FormSelect
          id="payment-method"
          v-model="paymentForm.payment_method"
          :label="t('payment_method')"
          :options="recordablePaymentMethodOptions"
          :error="paymentForm.errors.payment_method"
          required
        />
        <div v-if="isCompensation" class="space-y-3">
          <div v-if="compensationCandidates.length" class="space-y-2">
            <p class="text-sm font-medium">{{ t('compensation_existing_entries') }}</p>
            <p class="text-xs text-[hsl(var(--muted-foreground))]">{{ t('compensation_existing_entries_hint') }}</p>
            <label
              v-for="candidate in compensationCandidates"
              :key="candidate.transaction_line_id"
              class="flex cursor-pointer items-start gap-3 rounded-md border p-3 text-sm transition-colors"
              :class="paymentForm.compensation_mode === 'match' && paymentForm.transaction_line_id === candidate.transaction_line_id
                ? 'border-[hsl(var(--primary))] bg-[hsl(var(--accent))]'
                : 'border-[hsl(var(--border))] hover:bg-[hsl(var(--accent))]'"
            >
              <input
                type="radio"
                name="compensation-entry"
                class="mt-1"
                :checked="paymentForm.compensation_mode === 'match' && paymentForm.transaction_line_id === candidate.transaction_line_id"
                @change="selectCompensationCandidate(candidate)"
              >
              <span class="min-w-0 flex-1 space-y-1">
                <span class="flex flex-wrap items-center justify-between gap-2">
                  <span class="font-medium">{{ candidate.reference }}</span>
                  <span class="tabular-nums">{{ t('compensation_available') }} {{ invoiceMoney(candidate.available_amount) }}</span>
                </span>
                <span class="block text-[hsl(var(--muted-foreground))]">{{ formatDate(candidate.date) }} &middot; {{ candidate.description }}</span>
                <span class="flex flex-wrap gap-1">
                  <Badge v-if="candidate.matches_reference" variant="secondary">{{ t('compensation_match_reference') }}</Badge>
                  <Badge v-if="candidate.matches_customer" variant="secondary">{{ t('compensation_match_customer') }}</Badge>
                  <Badge v-if="candidate.matches_amount" variant="secondary">{{ t('compensation_match_amount') }}</Badge>
                </span>
              </span>
            </label>
          </div>
          <p v-else class="text-sm text-[hsl(var(--muted-foreground))]">{{ t('compensation_no_candidates') }}</p>
          <label
            class="flex cursor-pointer items-start gap-3 rounded-md border p-3 text-sm transition-colors"
            :class="paymentForm.compensation_mode === 'create'
              ? 'border-[hsl(var(--primary))] bg-[hsl(var(--accent))]'
              : 'border-[hsl(var(--border))] hover:bg-[hsl(var(--accent))]'"
          >
            <input
              type="radio"
              name="compensation-entry"
              class="mt-1"
              :checked="paymentForm.compensation_mode === 'create'"
              @change="selectNewCompensationEntry"
            >
            <span class="space-y-1">
              <span class="block font-medium">{{ t('compensation_create_entry') }}</span>
              <span class="block text-xs text-[hsl(var(--muted-foreground))]">{{ t('compensation_create_entry_hint') }}</span>
            </span>
          </label>
          <p v-if="paymentForm.errors.transaction_line_id" class="text-sm text-[hsl(var(--destructive))]">{{ paymentForm.errors.transaction_line_id }}</p>
          <template v-if="paymentForm.compensation_mode === 'create'">
            <FormSelect
              id="compensation-counter-account"
              v-model="paymentForm.counter_account_id"
              :label="t('compensation_counter_account')"
              :options="compensationAccountOptions"
              :placeholder="t('compensation_select_counter_account')"
              :error="paymentForm.errors.counter_account_id"
              required
            />
            <FormInput
              id="compensation-description"
              v-model="paymentForm.description"
              :label="t('compensation_description')"
              :error="paymentForm.errors.description"
            />
          </template>
        </div>
        <FormInput
          v-if="!isCompensation || paymentForm.compensation_mode === 'create'"
          id="payment-reference"
          v-model="paymentForm.reference"
          :label="isCompensation ? t('compensation_document_reference') : t('reference_optional')"
          :error="paymentForm.errors.reference"
        />
        <FormSelect
          v-if="paymentForm.payment_method === 'bank' && bankAccountOptions.length"
          id="payment-bank-account"
          v-model="paymentForm.bank_account_code"
          :label="t('bank_account')"
          :options="bankAccountOptions"
          :placeholder="t('select_bank_account')"
          :error="paymentForm.errors.bank_account_code"
        />
        <div class="flex justify-end gap-3">
          <Button type="button" variant="outline" @click="showPaymentModal = false">{{ t('cancel') }}</Button>
          <Button type="submit" :disabled="paymentForm.processing">{{ t('record') }}</Button>
        </div>
      </form>
    </Modal>

    <Modal :open="!!paymentToEdit" :title="t('edit_payment_date')" @close="paymentToEdit = null">
      <form class="space-y-6" @submit.prevent="updatePaymentDate">
        <p class="text-sm text-[hsl(var(--muted-foreground))]">{{ t('edit_payment_date_hint') }}</p>
        <FormInput
          id="edit-payment-date"
          v-model="paymentDateForm.payment_date"
          type="date"
          :label="t('payment_date')"
          :error="paymentDateForm.errors.payment_date"
          required
        />
        <div class="flex justify-end gap-3">
          <Button type="button" variant="outline" @click="paymentToEdit = null">{{ t('cancel') }}</Button>
          <Button type="submit" :disabled="paymentDateForm.processing">{{ t('save_changes') }}</Button>
        </div>
      </form>
    </Modal>

    <ConfirmDialog
      :open="!!compensationToCancel"
      :title="t('compensation_cancel')"
      :message="t('compensation_cancel_confirm', { amount: invoiceMoney(compensationToCancel?.amount) })"
      :confirm-label="t('compensation_cancel')"
      :processing="cancellingCompensation"
      @confirm="executeCancelCompensation"
      @cancel="compensationToCancel = null"
    />

    <ConfirmDialog
      :open="showRefreshCustomerSnapshotDialog"
      :title="t('refresh_customer_snapshot')"
      :message="t(historicalPreview ? 'refresh_historical_snapshot_confirm' : 'refresh_customer_snapshot_confirm', {
        number: invoice?.number,
        email: refreshCustomerSnapshotForm.expected_recipient || '—',
      })"
      :confirm-label="t('refresh_customer_snapshot')"
      confirm-variant="default"
      :processing="refreshCustomerSnapshotForm.processing"
      :errors="refreshCustomerSnapshotForm.errors"
      @confirm="refreshCustomerSnapshot"
      @cancel="showRefreshCustomerSnapshotDialog = false"
    />

    <!-- Delete Confirmation -->
    <ConfirmDialog
      :open="showReminderDialog"
      :title="t('send_reminder')"
      :message="t('send_reminder_confirm', {
        name: invoice?.customer?.name,
        email: invoice?.customer?.email,
        organization: invoice?.organization?.name,
        number: invoice?.number,
        amount: invoiceMoney(amountDue),
        dueDate: formatDate(invoice?.due_date),
        days: Math.max(0, Math.floor((Date.now() - new Date(invoice?.due_date).getTime()) / 86400000)),
      })"
      :confirm-label="t('send_reminder')"
      :processing="reminderForm.processing"
      :errors="reminderForm.errors"
      @confirm="sendReminder"
      @cancel="showReminderDialog = false"
    />

    <ConfirmDialog
      :open="showDeleteDialog"
      :title="t('delete_invoice')"
      :message="t('delete_invoice_confirm', { number: invoice?.number })"
      :confirm-label="t('delete')"
      :processing="deleting"
      @confirm="executeDelete"
      @cancel="showDeleteDialog = false"
    />

    <!-- Cancel Confirmation -->
    <ConfirmDialog
      :open="showCancelDialog"
      :title="t('cancel_invoice')"
      :message="t('cancel_invoice_confirm', { number: invoice?.number })"
      :confirm-label="t('cancel_invoice')"
      :processing="cancelling"
      @confirm="executeCancel"
      @cancel="showCancelDialog = false"
    />

    <!-- Revert to Draft Confirmation -->
    <ConfirmDialog
      :open="showRevertToDraftDialog"
      :title="t('revert_to_draft')"
      :message="t('revert_to_draft_confirm', { number: invoice?.number })"
      :confirm-label="t('revert_to_draft')"
      :processing="revertingToDraft"
      @confirm="executeRevertToDraft"
      @cancel="showRevertToDraftDialog = false"
    />

    <!-- Purge Confirmation -->
    <ConfirmDialog
      :open="showPurgeDialog"
      :title="t('purge_invoice')"
      :message="t('purge_invoice_confirm', { number: invoice?.number })"
      :confirm-label="t('purge_invoice')"
      :processing="purging"
      @confirm="executePurge"
      @cancel="showPurgeDialog = false"
    />
  </AppLayout>

  <!-- Justificatif preview overlay -->
  <Teleport to="body">
    <Transition name="modal">
      <div v-if="showJustificatifPreview" class="fixed inset-0 z-50 flex items-center justify-center p-4">
        <div class="fixed inset-0 bg-black/60" @click="showJustificatifPreview = false" />
        <div class="relative z-50 flex w-full max-w-4xl flex-col rounded-xl border border-[hsl(var(--border))] bg-[hsl(var(--background))] shadow-xl" style="max-height: 90dvh;">
          <div class="flex shrink-0 items-center justify-between border-b border-[hsl(var(--border))] px-4 py-3">
            <h2 class="text-base font-semibold">{{ t('justificatif') }}</h2>
            <div class="flex items-center gap-2">
              <a
                :href="justificatifUrl"
                class="inline-flex items-center gap-1.5 text-sm text-[hsl(var(--muted-foreground))] hover:text-[hsl(var(--foreground))] transition-colors"
              >
                <Download class="h-4 w-4" />
                {{ t('download') }}
              </a>
              <Button variant="ghost" size="icon" :aria-label="t('close')" @click="showJustificatifPreview = false">
                <X class="h-4 w-4" />
              </Button>
            </div>
          </div>
          <div class="flex-1 overflow-hidden p-2">
            <iframe
              :src="`${justificatifUrl}?inline=1`"
              class="h-full w-full rounded border-0"
              style="min-height: 70dvh;"
              :title="t('justificatif')"
            />
          </div>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>
