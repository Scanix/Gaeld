<script setup>
import { ref, watch, nextTick, computed, onMounted, onBeforeUnmount } from 'vue'
import { useForm, usePage, router, Link } from '@inertiajs/vue3'
import AppLayout from '@/Components/AppLayout.vue'
import Card from '@/Components/UI/Card.vue'
import CardHeader from '@/Components/UI/CardHeader.vue'
import CardTitle from '@/Components/UI/CardTitle.vue'
import CardDescription from '@/Components/UI/CardDescription.vue'
import CardContent from '@/Components/UI/CardContent.vue'
import Alert from '@/Components/UI/Alert.vue'
import Button from '@/Components/UI/Button.vue'
import FormInput from '@/Components/UI/FormInput.vue'
import FormTextarea from '@/Components/UI/FormTextarea.vue'
import FormSelect from '@/Components/UI/FormSelect.vue'
import FileUpload from '@/Components/UI/FileUpload.vue'
import ConfirmDialog from '@/Components/UI/ConfirmDialog.vue'
import { useTranslations } from '@/lib/useTranslations'
import { currencyOptions, countryOptions } from '@/lib/contactOptions'
import IbanHint from '@/Components/IbanHint.vue'
import { Upload, Trash2, Plus } from 'lucide-vue-next'

const props = defineProps({
  organization: Object,
  hasLogo: Boolean,
  canPreviewInvoice: Boolean,
  expenseCategories: { type: Array, default: () => [] },
  expenseAccounts: { type: Array, default: () => [] },
  catalogItems: { type: Array, default: () => [] },
  vatRates: { type: Array, default: () => [] },
  modules: { type: Array, default: () => [] },
  modulePresets: { type: Object, default: () => ({}) },
  pendingFiscalYearChange: { type: Object, default: null },
  invoicePdfTemplates: { type: Array, default: () => [] },
})

const { t, expenseCategoryLabel } = useTranslations()
const page = usePage()

// --- Tabs ---
const activeTab = ref('general')
const tabs = [
  { key: 'general', label: 'settings_general' },
  { key: 'invoice', label: 'settings_invoice' },
  { key: 'communications', label: 'settings_communications' },
  { key: 'expenses', label: 'settings_expenses' },
  { key: 'modules', label: 'settings_modules' },
]
const tabButtons = ref([])

onMounted(() => {
  const requestedTab = new URLSearchParams(window.location.search).get('tab')
  if (tabs.some(tab => tab.key === requestedTab)) {
    activeTab.value = requestedTab
  }
})

function setTabRef(element, index) {
  if (element) tabButtons.value[index] = element
}

function focusTab(index) {
  activeTab.value = tabs[index].key
  nextTick(() => tabButtons.value[index]?.focus())
}

function handleTabKey(event, index) {
  if (event.key === 'ArrowRight' || event.key === 'ArrowDown') {
    event.preventDefault()
    focusTab((index + 1) % tabs.length)
  } else if (event.key === 'ArrowLeft' || event.key === 'ArrowUp') {
    event.preventDefault()
    focusTab((index - 1 + tabs.length) % tabs.length)
  } else if (event.key === 'Home') {
    event.preventDefault()
    focusTab(0)
  } else if (event.key === 'End') {
    event.preventDefault()
    focusTab(tabs.length - 1)
  }
}

// --- General form ---
const initialName = props.organization.name || ''
const initialFiscalYearStart = props.organization.fiscal_year_start || '01-01'
const generalForm = useForm({
  name: props.organization.name || '',
  legal_name: props.organization.legal_name || '',
  address: props.organization.address || '',
  city: props.organization.city || '',
  postal_code: props.organization.postal_code || '',
  canton: props.organization.canton || '',
  country: props.organization.country || 'CH',
  business_type: props.organization.business_type || '',
  fiscal_year_start: props.organization.fiscal_year_start || '01-01',
  vat_number: props.organization.vat_number || '',
  currency: props.organization.currency || 'CHF',
  locale: props.organization.locale || 'en',
  require_two_factor: props.organization.require_two_factor || false,
  default_payment_terms_days: props.organization.default_payment_terms_days ?? 30,
})

const fiscalYearRequestForm = useForm({
  requested_start: initialFiscalYearStart,
  reason: '',
})
const pendingFiscalYearChangeState = ref(props.pendingFiscalYearChange)
const fiscalYearReviewing = ref(false)
const fiscalYearStartChanged = computed(() => generalForm.fiscal_year_start !== initialFiscalYearStart)

// Auto-sync legal_name when name changes, if legal_name still matches the original name
watch(() => generalForm.name, (newName) => {
  if (generalForm.legal_name === initialName || generalForm.legal_name === '') {
    generalForm.legal_name = newName
  }
})

function submitGeneral() {
  generalForm.put('/settings/general', { preserveScroll: true })
}

function requestFiscalYearChange() {
  const requestedStart = generalForm.fiscal_year_start
  fiscalYearRequestForm.requested_start = requestedStart
  fiscalYearRequestForm.post('/settings/fiscal-year-change-request', {
    preserveScroll: true,
    onSuccess: (pageResponse) => {
      pendingFiscalYearChangeState.value = pageResponse.props.pendingFiscalYearChange
      fiscalYearRequestForm.reason = ''
      generalForm.fiscal_year_start = initialFiscalYearStart
    },
  })
}

function reviewFiscalYearChange(action) {
  if (!pendingFiscalYearChangeState.value?.id) return

  fiscalYearReviewing.value = true
  router.post(`/settings/fiscal-year-change-requests/${pendingFiscalYearChangeState.value.id}/${action}`, {}, {
    preserveScroll: true,
    onSuccess: (pageResponse) => {
      pendingFiscalYearChangeState.value = pageResponse.props.pendingFiscalYearChange
    },
    onFinish: () => {
      fiscalYearReviewing.value = false
    },
  })
}

// --- Invoice form ---
const invoiceForm = useForm({
  invoice_header_text: props.organization.invoice_header_text || '',
  invoice_footer_text: props.organization.invoice_footer_text || '',
  default_invoice_notes: props.organization.default_invoice_notes || '',
  invoice_show_branding: props.organization.invoice_show_branding ?? true,
  invoice_pdf_template: props.organization.invoice_pdf_template || 'classic',
  invoice_pdf_layout: { ...defaultPdfLayout(), ...(props.organization.invoice_pdf_layout || {}) },
  phone: props.organization.phone || '',
  website: props.organization.website || '',
})

/**
 * Default PDF layout. Values mirror InvoicePdfStyle on the server; `null`
 * means "template default" (e.g. the sender follows the logo height).
 */
function defaultPdfLayout() {
  return {
    show_logo: true,
    show_sender_name: true,
    show_contact: true,
    show_references: true,
    show_header: true,
    show_footer: true,
    title_size: 16,
    address_size: null,
    text_size: 8,
    logo_x: 15,
    logo_y: 15,
    logo_width: null,
    sender_x: 15,
    sender_y: null,
    recipient_x: 120,
    recipient_y: 50,
  }
}

const pdfVisibilityFields = ['show_logo', 'show_sender_name', 'show_contact', 'show_references', 'show_header', 'show_footer']

/** Numeric layout fields: sizes in pt, positions in mm. Bounds match UpdateInvoiceSettingsRequest. */
const pdfNumberFields = [
  { key: 'title_size', min: 12, max: 22 },
  { key: 'address_size', min: 7, max: 12, optional: true },
  { key: 'text_size', min: 7, max: 10 },
  { key: 'logo_x', min: 15, max: 65 },
  { key: 'logo_y', min: 10, max: 30 },
  { key: 'logo_width', min: 15, max: 90, optional: true },
  { key: 'sender_x', min: 15, max: 100 },
  { key: 'sender_y', min: 15, max: 55, optional: true },
  { key: 'recipient_x', min: 105, max: 130 },
  { key: 'recipient_y', min: 40, max: 65 },
]

const previewUrl = ref(null)
const previewError = ref('')
const previewLoading = ref(false)
const previewOverlaps = ref([])

function resetPdfLayout() {
  invoiceForm.invoice_pdf_layout = defaultPdfLayout()
}

/**
 * Parse the `X-Invoice-Layout-Overlaps` header: JSON pairs of element names
 * such as [["logo","title"]], translated into readable warnings.
 */
function overlapWarnings(header) {
  try {
    const pairs = JSON.parse(header || '[]')
    return Array.isArray(pairs)
      ? pairs.map(([first, second]) => t('pdf_layout_overlap_pair', {
        first: t('pdf_layout_element_' + first),
        second: t('pdf_layout_element_' + second),
      }))
      : []
  } catch {
    return []
  }
}

/**
 * Render a recent invoice with the unsaved form values. The PDF comes back
 * as a blob and is shown in an iframe (the CSP allows `blob:` frames for this).
 * Validation errors (422) are mapped onto the form fields, and overlapping
 * header elements are listed as warnings above the preview.
 */
async function previewInvoice() {
  previewLoading.value = true
  previewError.value = ''
  previewOverlaps.value = []
  invoiceForm.clearErrors()
  try {
    const response = await fetch('/settings/invoice/preview', {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
      },
      body: JSON.stringify(invoiceForm.data()),
    })
    if (response.status === 422) {
      const data = await response.json()
      const errors = Object.entries(data.errors || {})
      for (const [field, messages] of errors) {
        invoiceForm.setError(field, messages[0])
      }
      previewError.value = errors.length ? errors.map(([, messages]) => messages[0]).join(' ') : (data.message || t('pdf_layout_preview_error'))
      return
    }
    if (!response.ok || !response.headers.get('content-type')?.includes('application/pdf')) throw new Error()
    previewOverlaps.value = overlapWarnings(response.headers.get('X-Invoice-Layout-Overlaps'))
    const nextUrl = URL.createObjectURL(await response.blob())
    if (previewUrl.value) URL.revokeObjectURL(previewUrl.value)
    previewUrl.value = nextUrl
  } catch {
    previewError.value = t('pdf_layout_preview_error')
  } finally {
    previewLoading.value = false
  }
}

onBeforeUnmount(() => {
  if (previewUrl.value) {
    URL.revokeObjectURL(previewUrl.value)
  }
})

function submitInvoice() {
  invoiceForm.put('/settings/invoice', { preserveScroll: true })
}

// --- Logo upload ---
const logoFile = ref(null)
const logoPreview = ref(null)
const logoUploading = ref(false)

function onLogoSelect(file) {
  if (!file) return
  logoFile.value = file
  logoPreview.value = URL.createObjectURL(file)
}

function uploadLogo() {
  if (!logoFile.value) return
  logoUploading.value = true
  const formData = new FormData()
  formData.append('logo', logoFile.value)

  router.post('/settings/invoice/logo', formData, {
    preserveScroll: true,
    onFinish: () => {
      logoUploading.value = false
      logoFile.value = null
      logoPreview.value = null
    },
  })
}

function deleteLogo() {
  router.delete('/settings/invoice/logo', { preserveScroll: true })
}

// --- Communications form ---
const commsForm = useForm({
  invoice_email_subject: props.organization.invoice_email_subject || '',
  invoice_email_body: props.organization.invoice_email_body || '',
  contact_email: props.organization.contact_email || '',
})

function submitCommunications() {
  commsForm.put('/settings/communications', { preserveScroll: true })
}

// --- Modules form ---
// Each module key falls back to the platform-wide feature flag value when the
// org has no explicit override yet.
const featureFlags = usePage().props.features || {}
const modulesForm = useForm({
  business_type: props.organization.business_type || '',
  modules: Object.fromEntries(
    props.modules.map((key) => {
      const orgValue = props.organization.enabled_modules?.[key]
      return [key, orgValue ?? !!featureFlags[key]]
    })
  ),
})

watch(() => modulesForm.business_type, (type) => {
  const preset = props.modulePresets[type]
  if (!preset) return
  props.modules.forEach((key) => {
    if (key in preset) {
      modulesForm.modules[key] = preset[key]
    }
  })
})

function submitModules() {
  modulesForm.put('/settings/modules', { preserveScroll: true })
}

// --- Expense categories ---
const newCategoryName = ref('')
const newCategoryDefaultAccountId = ref('')
const addingCategory = ref(false)
const categoryToDelete = ref(null)

const expenseAccountOptions = computed(() => [
  { value: '', label: t('no_default_expense_account') },
  ...props.expenseAccounts
    .slice()
    .sort((a, b) => String(a.code).localeCompare(String(b.code)))
    .map(account => ({
      value: String(account.id),
      label: `${account.code} — ${account.display_name ?? account.name}`,
    })),
])

function addCategory() {
  if (!newCategoryName.value.trim()) return
  addingCategory.value = true
  router.post('/settings/expense-categories', {
    name: newCategoryName.value.trim(),
    default_expense_account_id: newCategoryDefaultAccountId.value || null,
  }, {
    preserveScroll: true,
    onFinish: () => {
      newCategoryName.value = ''
      newCategoryDefaultAccountId.value = ''
      addingCategory.value = false
    },
  })
}

function updateCategory(category) {
  router.put(`/settings/expense-categories/${category.id}`, {
    name: category.name,
    default_expense_account_id: category.default_expense_account_id || null,
  }, { preserveScroll: true })
}

function confirmRemoveCategory(cat) {
  categoryToDelete.value = cat
}

function removeCategory() {
  if (!categoryToDelete.value) return
  router.delete(`/settings/expense-categories/${categoryToDelete.value.id}`, {
    preserveScroll: true,
    onFinish: () => { categoryToDelete.value = null },
  })
}

// --- Invoice catalog items ---
const newCatalogItem = ref({ name: '', default_unit_price: '', default_vat_rate_id: '' })
const addingCatalogItem = ref(false)
const catalogItemToDelete = ref(null)

function vatRateLabel(vatRateId) {
  const rate = props.vatRates.find(v => String(v.id) === String(vatRateId))
  return rate ? `${rate.name} (${rate.rate}%)` : ''
}

function addCatalogItem() {
  if (!newCatalogItem.value.name.trim()) return
  addingCatalogItem.value = true
  router.post('/invoices/catalog-items', {
    name: newCatalogItem.value.name.trim(),
    default_unit_price: newCatalogItem.value.default_unit_price || null,
    default_vat_rate_id: newCatalogItem.value.default_vat_rate_id || null,
  }, {
    preserveScroll: true,
    onFinish: () => {
      newCatalogItem.value = { name: '', default_unit_price: '', default_vat_rate_id: '' }
      addingCatalogItem.value = false
    },
  })
}

function confirmRemoveCatalogItem(item) {
  catalogItemToDelete.value = item
}

function removeCatalogItem() {
  if (!catalogItemToDelete.value) return
  router.delete(`/invoices/catalog-items/${catalogItemToDelete.value.id}`, {
    preserveScroll: true,
    onFinish: () => { catalogItemToDelete.value = null },
  })
}

const localeOptions = [
  { value: 'en', label: t('locale_en') },
  { value: 'fr', label: t('locale_fr') },
  { value: 'de', label: t('locale_de') },
  { value: 'it', label: t('locale_it') },
]

const cantonOptions = [
  { value: 'AG', label: 'Aargau' }, { value: 'AI', label: 'Appenzell I.Rh.' },
  { value: 'AR', label: 'Appenzell A.Rh.' }, { value: 'BE', label: 'Bern' },
  { value: 'BL', label: 'Basel-Land' }, { value: 'BS', label: 'Basel-Stadt' },
  { value: 'FR', label: 'Fribourg' }, { value: 'GE', label: 'Genève' },
  { value: 'GL', label: 'Glarus' }, { value: 'GR', label: 'Graubünden' },
  { value: 'JU', label: 'Jura' }, { value: 'LU', label: 'Luzern' },
  { value: 'NE', label: 'Neuchâtel' }, { value: 'NW', label: 'Nidwalden' },
  { value: 'OW', label: 'Obwalden' }, { value: 'SG', label: 'St. Gallen' },
  { value: 'SH', label: 'Schaffhausen' }, { value: 'SO', label: 'Solothurn' },
  { value: 'SZ', label: 'Schwyz' }, { value: 'TG', label: 'Thurgau' },
  { value: 'TI', label: 'Ticino' }, { value: 'UR', label: 'Uri' },
  { value: 'VD', label: 'Vaud' }, { value: 'VS', label: 'Valais' },
  { value: 'ZG', label: 'Zug' }, { value: 'ZH', label: 'Zürich' },
]

// Country options provided by shared helper (full ISO list, neighbours pinned).
const countryList = countryOptions(t)

// 12 fiscal year start choices, formatted MM-DD as stored on the org.
const fiscalYearStartOptions = (() => {
  const uiLocale = page.props.locale || 'en'
  const result = []
  for (let i = 0; i < 12; i++) {
    const monthName = new Date(2000, i, 1).toLocaleString(uiLocale, { month: 'long' })
    result.push({ value: `${String(i + 1).padStart(2, '0')}-01`, label: `1 ${monthName}` })
  }
  return result
})()

const businessTypeOptions = [
  { value: 'freelancer', label: t('business_type_freelancer') },
  { value: 'sme', label: t('business_type_sme') },
  { value: 'fiduciary', label: t('business_type_fiduciary') },
]
</script>

<template>
  <AppLayout :title="t('organization_settings')" help-page="user-management">
    <div class="max-w-6xl space-y-6">
      <div class="grid gap-6 lg:grid-cols-[13rem_minmax(0,1fr)]">
        <nav aria-label="Organization settings" class="space-y-1">
          <p class="px-3 pb-2 text-xs font-semibold uppercase tracking-wider text-[hsl(var(--muted-foreground))]">
            {{ t('organization_settings_nav') }}
          </p>
          <button
            v-for="tab in tabs"
            :key="`settings-nav-${tab.key}`"
            type="button"
            class="flex w-full items-center rounded-md px-3 py-2 text-left text-sm font-medium transition-colors"
            :class="activeTab === tab.key
              ? 'bg-[hsl(var(--accent))] text-[hsl(var(--accent-foreground))]'
              : 'text-[hsl(var(--muted-foreground))] hover:bg-[hsl(var(--accent))] hover:text-[hsl(var(--foreground))]'"
            @click="activeTab = tab.key"
          >
            {{ t(tab.label) }}
          </button>
          <Link
            href="/settings/activity-log"
            class="flex w-full items-center rounded-md px-3 py-2 text-sm font-medium text-[hsl(var(--muted-foreground))] transition-colors hover:bg-[hsl(var(--accent))] hover:text-[hsl(var(--foreground))]"
          >
            {{ t('activity_log') }}
          </Link>
        </nav>

        <div class="min-w-0 space-y-6">
      <!-- General Tab -->
      <div v-show="activeTab === 'general'" id="tabpanel-general" role="tabpanel" aria-labelledby="tab-general">
        <Card>
          <CardHeader>
            <CardTitle>{{ t('settings_general_title') }}</CardTitle>
            <CardDescription>{{ t('settings_general_desc') }}</CardDescription>
          </CardHeader>
          <CardContent>
            <form class="space-y-6" @submit.prevent="submitGeneral">
              <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <FormInput
                  id="name"
                  v-model="generalForm.name"
                  :label="t('company_name')"
                  :error="generalForm.errors.name"
                  required
                />
                <FormInput
                  id="legal_name"
                  v-model="generalForm.legal_name"
                  :label="t('legal_name_different')"
                  :error="generalForm.errors.legal_name"
                />
              </div>

              <FormInput
                id="address"
                v-model="generalForm.address"
                :label="t('address')"
                :error="generalForm.errors.address"
              />

              <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                <FormInput
                  id="postal_code"
                  v-model="generalForm.postal_code"
                  :label="t('postal_code')"
                  :error="generalForm.errors.postal_code"
                />
                <FormInput
                  id="city"
                  v-model="generalForm.city"
                  :label="t('city')"
                  :error="generalForm.errors.city"
                />
                <FormSelect
                  id="canton"
                  v-model="generalForm.canton"
                  :label="t('canton')"
                  :options="cantonOptions"
                  :placeholder="t('select_placeholder')"
                  :error="generalForm.errors.canton"
                />
              </div>

              <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                <FormSelect
                  id="country"
                  v-model="generalForm.country"
                  :label="t('country')"
                  :options="countryList"
                  :error="generalForm.errors.country"
                />
                <FormSelect
                  id="fiscal_year_start"
                  v-model="generalForm.fiscal_year_start"
                  :label="t('fiscal_year_start')"
                  :options="fiscalYearStartOptions"
                  :error="generalForm.errors.fiscal_year_start"
                />
                <div v-if="fiscalYearStartChanged" class="sm:col-span-3 rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-800 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-200">
                  <p>{{ t('fiscal_year_change_warning') }}</p>
                  <FormTextarea
                    id="fiscal_year_change_reason"
                    v-model="fiscalYearRequestForm.reason"
                    :label="t('fiscal_year_change_reason')"
                    :error="fiscalYearRequestForm.errors.reason"
                    class="mt-3"
                    rows="3"
                  />
                  <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    class="mt-2"
                    :disabled="fiscalYearRequestForm.processing"
                    @click="requestFiscalYearChange"
                  >
                    {{ t('request_fiscal_year_change') }}
                  </Button>
                </div>
                <div v-else-if="pendingFiscalYearChangeState" class="sm:col-span-3 rounded-md border border-blue-300 bg-blue-50 p-3 text-sm text-blue-800 dark:border-blue-800 dark:bg-blue-950 dark:text-blue-200">
                  <p v-if="pendingFiscalYearChangeState.status === 'approved'">
                    {{ t('fiscal_year_change_approved_notice', { start: pendingFiscalYearChangeState.requested_start, year: pendingFiscalYearChangeState.effective_year }) }}
                  </p>
                  <p v-else>
                    {{ t('fiscal_year_change_pending', { start: pendingFiscalYearChangeState.requested_start, year: pendingFiscalYearChangeState.effective_year }) }}
                  </p>
                  <p v-if="page.props.errors?.fiscal_year_change" class="mt-2 text-[hsl(var(--destructive))]">
                    {{ page.props.errors.fiscal_year_change }}
                  </p>
                  <div v-if="pendingFiscalYearChangeState.status === 'pending'" class="mt-3 flex flex-wrap gap-2">
                    <Button
                      type="button"
                      size="sm"
                      :disabled="fiscalYearReviewing"
                      :loading="fiscalYearReviewing"
                      @click="reviewFiscalYearChange('approve')"
                    >
                      {{ t('fiscal_year_change_approve') }}
                    </Button>
                    <Button
                      type="button"
                      variant="outline"
                      size="sm"
                      :disabled="fiscalYearReviewing"
                      @click="reviewFiscalYearChange('reject')"
                    >
                      {{ t('fiscal_year_change_reject') }}
                    </Button>
                  </div>
                  <div v-else-if="pendingFiscalYearChangeState.status === 'approved'" class="mt-3">
                    <Button
                      type="button"
                      size="sm"
                      :disabled="fiscalYearReviewing"
                      :loading="fiscalYearReviewing"
                      @click="reviewFiscalYearChange('apply')"
                    >
                      {{ t('fiscal_year_change_apply') }}
                    </Button>
                  </div>
                </div>
                <FormSelect
                  id="business_type"
                  v-model="generalForm.business_type"
                  :label="t('business_type')"
                  :options="businessTypeOptions"
                  :placeholder="t('select_placeholder')"
                  :error="generalForm.errors.business_type"
                />
              </div>

              <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <FormInput
                  id="vat_number"
                  v-model="generalForm.vat_number"
                  :label="t('vat_number')"
                  :error="generalForm.errors.vat_number"
                  :placeholder="t('placeholder_vat_uid')"
                />
                <FormSelect
                  id="currency"
                  v-model="generalForm.currency"
                  :label="t('currency')"
                  :options="currencyOptions(t)"
                  :error="generalForm.errors.currency"
                />
              </div>

              <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div>
                  <FormSelect
                    id="locale"
                    v-model="generalForm.locale"
                    :label="t('language')"
                    :options="localeOptions"
                    :error="generalForm.errors.locale"
                  />
                  <p class="mt-1 text-xs text-[hsl(var(--muted-foreground))]">{{ t('org_locale_hint') }}</p>
                </div>
                <FormInput
                  id="default_payment_terms_days"
                  v-model="generalForm.default_payment_terms_days"
                  :label="t('default_payment_terms')"
                  type="number"
                  :error="generalForm.errors.default_payment_terms_days"
                />
              </div>

              <div class="flex items-center gap-3">
                <input
                  id="require_two_factor"
                  v-model="generalForm.require_two_factor"
                  type="checkbox"
                  class="h-4 w-4 rounded border-[hsl(var(--input))] text-[hsl(var(--primary))] focus:ring-[hsl(var(--ring))]"
                >
                <div>
                  <label for="require_two_factor" class="text-sm font-medium">{{ t('require_two_factor') }}</label>
                  <p class="text-xs text-[hsl(var(--muted-foreground))]">{{ t('require_two_factor_desc') }}</p>
                </div>
              </div>

              <div class="flex justify-end">
                <Button type="submit" :disabled="generalForm.processing" :loading="generalForm.processing">
                  {{ t('save_changes') }}
                </Button>
              </div>
            </form>
          </CardContent>
        </Card>
      </div>

      <!-- Invoice Tab -->
      <div v-show="activeTab === 'invoice'" id="tabpanel-invoice" role="tabpanel" aria-labelledby="tab-invoice">
        <!-- Logo -->
        <Card class="mb-6">
          <CardHeader>
            <CardTitle>{{ t('settings_logo_title') }}</CardTitle>
            <CardDescription>{{ t('settings_logo_desc') }}</CardDescription>
          </CardHeader>
          <CardContent>
            <div class="space-y-4">
              <!-- Current logo preview -->
              <div v-if="hasLogo && !logoPreview" class="flex items-center gap-4">
                <img
                  :src="`/settings/logo?t=${Date.now()}`"
                  alt="Organization logo"
                  class="h-16 max-w-[120px] rounded border border-[hsl(var(--border))] object-contain p-1"
                >
                <Button variant="destructive" size="sm" @click="deleteLogo">
                  <Trash2 class="mr-1 h-4 w-4" />
                  {{ t('remove') }}
                </Button>
              </div>

              <!-- New logo preview -->
              <div v-if="logoPreview" class="flex items-center gap-4">
                <img
                  :src="logoPreview"
                  alt="New logo preview"
                  class="h-16 max-w-[120px] rounded border border-[hsl(var(--border))] object-contain p-1"
                >
                <Button size="sm" :disabled="logoUploading" @click="uploadLogo">
                  <Upload class="mr-1 h-4 w-4" />
                  {{ logoUploading ? t('uploading') + '…' : t('save_changes') }}
                </Button>
              </div>

              <!-- Upload input -->
              <FileUpload
                accept="image/png,image/jpeg"
                :max-size-mb="2"
                :help-text="t('settings_logo_hint')"
                @change="onLogoSelect"
              />
            </div>
          </CardContent>
        </Card>

        <!-- Invoice texts -->
        <Card>
          <CardHeader>
            <CardTitle>{{ t('settings_invoice_texts_title') }}</CardTitle>
            <CardDescription>{{ t('settings_invoice_texts_desc') }}</CardDescription>
          </CardHeader>
          <CardContent>
            <form class="space-y-6" @submit.prevent="submitInvoice">
              <div>
                <FormSelect
                  id="invoice_pdf_template"
                  v-model="invoiceForm.invoice_pdf_template"
                  :label="t('settings_invoice_template')"
                  :options="invoicePdfTemplates"
                  :error="invoiceForm.errors.invoice_pdf_template"
                />
                <p class="mt-1 text-xs text-[hsl(var(--muted-foreground))]">{{ t('settings_invoice_template_help') }}</p>
              </div>

              <fieldset class="space-y-4 rounded-md border border-[hsl(var(--border))] p-4">
                <legend class="px-1 font-medium">{{ t('pdf_layout_title') }}</legend>
                <p class="text-sm text-[hsl(var(--muted-foreground))]">{{ t('pdf_layout_help') }}</p>
                <div class="grid gap-3 sm:grid-cols-2">
                  <label v-for="key in pdfVisibilityFields" :key="key" class="flex items-center gap-2 text-sm">
                    <input v-model="invoiceForm.invoice_pdf_layout[key]" type="checkbox">
                    {{ t('pdf_layout_' + key) }}
                  </label>
                </div>
                <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                  <label v-for="{ key, min, max, optional } in pdfNumberFields" :key="key" class="space-y-1 text-sm">
                    <span class="block">{{ t('pdf_layout_' + key) }}</span>
                    <input v-model.number="invoiceForm.invoice_pdf_layout[key]" type="number" :min="min" :max="max" :required="!optional" :placeholder="t('pdf_layout_default')" class="w-full rounded-md border border-[hsl(var(--input))] bg-transparent px-3 py-2">
                    <span v-if="invoiceForm.errors['invoice_pdf_layout.' + key]" class="text-red-600">{{ invoiceForm.errors['invoice_pdf_layout.' + key] }}</span>
                  </label>
                </div>
                <div class="flex flex-wrap gap-3">
                  <Button v-if="canPreviewInvoice" type="button" :disabled="previewLoading" @click="previewInvoice">{{ t('pdf_layout_preview') }}</Button>
                  <Button type="button" variant="outline" @click="resetPdfLayout">{{ t('pdf_layout_reset') }}</Button>
                </div>
                <p v-if="previewError" role="alert" class="text-sm text-red-600">{{ previewError }}</p>
                <Alert v-if="previewOverlaps.length" variant="warning" :title="t('pdf_layout_overlap_title')">
                  <ul class="list-disc pl-5">
                    <li v-for="warning in previewOverlaps" :key="warning">{{ warning }}</li>
                  </ul>
                </Alert>
                <iframe v-if="previewUrl" :src="previewUrl" :title="t('pdf_layout_preview')" class="h-[700px] w-full rounded border border-[hsl(var(--border))]" />
              </fieldset>

              <div>
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                  <FormInput
                    id="phone"
                    v-model="invoiceForm.phone"
                    type="tel"
                    autocomplete="tel"
                    :label="t('phone')"
                    :error="invoiceForm.errors.phone"
                  />
                  <FormInput
                    id="website"
                    v-model="invoiceForm.website"
                    autocomplete="url"
                    :label="t('settings_website')"
                    placeholder="www.example.ch"
                    :error="invoiceForm.errors.website"
                  />
                </div>
                <p class="mt-1 text-xs text-[hsl(var(--muted-foreground))]">{{ t('settings_contact_details_hint') }}</p>
              </div>

              <FormTextarea
                id="invoice_header_text"
                v-model="invoiceForm.invoice_header_text"
                :label="t('settings_invoice_header')"
                :placeholder="t('settings_invoice_header_placeholder')"
                :error="invoiceForm.errors.invoice_header_text"
              />

              <FormTextarea
                id="invoice_footer_text"
                v-model="invoiceForm.invoice_footer_text"
                :label="t('settings_invoice_footer')"
                :placeholder="t('settings_invoice_footer_placeholder')"
                :error="invoiceForm.errors.invoice_footer_text"
              />

              <FormTextarea
                id="default_invoice_notes"
                v-model="invoiceForm.default_invoice_notes"
                :label="t('settings_default_invoice_notes')"
                :placeholder="t('settings_default_invoice_notes_placeholder')"
                :error="invoiceForm.errors.default_invoice_notes"
              />

              <div class="flex items-start gap-3">
                <input
                  id="invoice_show_branding"
                  v-model="invoiceForm.invoice_show_branding"
                  type="checkbox"
                  class="mt-0.5 h-4 w-4 rounded border-[hsl(var(--input))] text-[hsl(var(--primary))] focus:ring-[hsl(var(--ring))]"
                >
                <div>
                  <label for="invoice_show_branding" class="text-sm font-medium">{{ t('settings_invoice_show_branding') }}</label>
                  <p class="text-xs text-[hsl(var(--muted-foreground))]">{{ t('settings_invoice_show_branding_desc') }}</p>
                </div>
              </div>

              <div class="rounded-md border border-[hsl(var(--border))] bg-[hsl(var(--muted)/0.3)] p-3 text-sm">
                <p class="font-medium">{{ t('qr_iban_moved_title') }}</p>
                <p class="mt-1 text-[hsl(var(--muted-foreground))]">{{ t('qr_iban_moved_help') }}</p>
                <a href="/banking" class="mt-2 inline-block text-[hsl(var(--primary))] underline">{{ t('go_to_bank_accounts') }}</a>
              </div>

              <div class="flex justify-end">
                <Button type="submit" :disabled="invoiceForm.processing" :loading="invoiceForm.processing">
                  {{ t('save_changes') }}
                </Button>
              </div>
            </form>
          </CardContent>
        </Card>

        <!-- Catalog items -->
        <Card class="mt-6">
          <CardHeader>
            <CardTitle>{{ t('settings_catalog_items_title') }}</CardTitle>
            <CardDescription>{{ t('settings_catalog_items_desc') }}</CardDescription>
          </CardHeader>
          <CardContent>
            <ul class="divide-y divide-[hsl(var(--border))]">
              <li
                v-for="item in catalogItems"
                :key="item.id"
                class="flex items-center justify-between gap-3 py-2"
              >
                <div class="min-w-0">
                  <p class="truncate text-sm">{{ item.name }}</p>
                  <p class="truncate text-xs text-[hsl(var(--muted-foreground))]">
                    <span v-if="item.default_unit_price">{{ item.default_unit_price }}</span>
                    <span v-if="item.default_unit_price && vatRateLabel(item.default_vat_rate_id)"> · </span>
                    <span v-if="vatRateLabel(item.default_vat_rate_id)">{{ vatRateLabel(item.default_vat_rate_id) }}</span>
                  </p>
                </div>
                <Button
                  variant="ghost"
                  size="icon"
                  :aria-label="t('delete') + ' ' + item.name"
                  class="h-8 w-8 shrink-0 text-[hsl(var(--muted-foreground))] hover:text-[hsl(var(--destructive))]"
                  @click="confirmRemoveCatalogItem(item)"
                >
                  <Trash2 class="h-4 w-4" />
                </Button>
              </li>
            </ul>
            <div class="mt-4 grid grid-cols-1 gap-2 sm:grid-cols-4">
              <FormInput
                id="new_catalog_item_name"
                v-model="newCatalogItem.name"
                :placeholder="t('settings_catalog_item_name_placeholder')"
                class="sm:col-span-2"
              />
              <FormInput
                id="new_catalog_item_price"
                v-model="newCatalogItem.default_unit_price"
                type="number"
                :placeholder="t('unit_price')"
              />
              <FormSelect
                id="new_catalog_item_vat"
                v-model="newCatalogItem.default_vat_rate_id"
                :options="[{ value: '', label: t('no_vat') }, ...vatRates.map(v => ({ value: v.id, label: `${v.name} (${v.rate}%)` }))]"
              />
            </div>
            <div class="mt-2 flex justify-end">
              <Button :disabled="addingCatalogItem || !newCatalogItem.name.trim()" @click="addCatalogItem">
                <Plus class="mr-1 h-4 w-4" />
                {{ t('add') }}
              </Button>
            </div>
          </CardContent>
        </Card>
      </div>

      <!-- Communications Tab -->
      <div v-show="activeTab === 'communications'" id="tabpanel-communications" role="tabpanel" aria-labelledby="tab-communications">
        <Card>
          <CardHeader>
            <CardTitle>{{ t('settings_comms_title') }}</CardTitle>
            <CardDescription>{{ t('settings_comms_desc') }}</CardDescription>
          </CardHeader>
          <CardContent>
            <form class="space-y-6" @submit.prevent="submitCommunications">
              <FormInput
                id="contact_email"
                v-model="commsForm.contact_email"
                type="email"
                :label="t('settings_contact_email')"
                :error="commsForm.errors.contact_email"
                :placeholder="t('settings_contact_email_placeholder')"
              />

              <FormInput
                id="invoice_email_subject"
                v-model="commsForm.invoice_email_subject"
                :label="t('settings_email_subject')"
                :error="commsForm.errors.invoice_email_subject"
                :placeholder="t('settings_email_subject_placeholder')"
              />

              <FormTextarea
                id="invoice_email_body"
                v-model="commsForm.invoice_email_body"
                :label="t('settings_email_body')"
                :rows="6"
                :placeholder="t('settings_email_body_placeholder')"
                :error="commsForm.errors.invoice_email_body"
              />

              <div class="rounded-md bg-[hsl(var(--muted))] p-3">
                <p class="text-xs font-medium text-[hsl(var(--muted-foreground))]">{{ t('settings_email_placeholders_title') }}</p>
                <div class="mt-1 flex flex-wrap gap-2">
                  <code class="rounded bg-[hsl(var(--background))] px-1.5 py-0.5 text-xs">{customer_name}</code>
                  <code class="rounded bg-[hsl(var(--background))] px-1.5 py-0.5 text-xs">{invoice_number}</code>
                  <code class="rounded bg-[hsl(var(--background))] px-1.5 py-0.5 text-xs">{amount}</code>
                  <code class="rounded bg-[hsl(var(--background))] px-1.5 py-0.5 text-xs">{due_date}</code>
                  <code class="rounded bg-[hsl(var(--background))] px-1.5 py-0.5 text-xs">{organization_name}</code>
                </div>
              </div>

              <div class="flex justify-end">
                <Button type="submit" :disabled="commsForm.processing" :loading="commsForm.processing">
                  {{ t('save_changes') }}
                </Button>
              </div>
            </form>
          </CardContent>
        </Card>
      </div>

      <!-- Expenses Tab -->
      <div v-show="activeTab === 'expenses'" id="tabpanel-expenses" role="tabpanel" aria-labelledby="tab-expenses">
        <Card>
          <CardHeader>
            <CardTitle>{{ t('settings_expense_categories_title') }}</CardTitle>
            <CardDescription>{{ t('settings_expense_categories_desc') }}</CardDescription>
            <Link href="/accounting/chart-of-accounts" class="text-sm text-[hsl(var(--primary))] underline underline-offset-2">
              {{ t('manage_expense_accounts') }}
            </Link>
          </CardHeader>
          <CardContent>
            <ul class="divide-y divide-[hsl(var(--border))]">
              <li
                v-for="cat in expenseCategories"
                :key="cat.id"
                class="grid gap-3 py-3 sm:grid-cols-[minmax(0,1fr)_minmax(14rem,auto)_auto] sm:items-center"
              >
                <div>
                  <span class="text-sm">{{ cat.label ?? expenseCategoryLabel(cat.name) }}</span>
                  <p v-if="cat.default_expense_account" class="text-xs text-[hsl(var(--muted-foreground))]">
                    {{ cat.default_expense_account.code }} — {{ cat.default_expense_account.display_name ?? cat.default_expense_account.name }}
                  </p>
                </div>
                <FormSelect
                  :id="`category-account-${cat.id}`"
                  v-model="cat.default_expense_account_id"
                  :label="t('default_expense_account')"
                  :options="expenseAccountOptions"
                  @update:model-value="updateCategory(cat)"
                />
                <Button
                  variant="ghost"
                  size="icon"
                  :aria-label="t('delete') + ' ' + cat.name"
                  class="h-8 w-8 text-[hsl(var(--muted-foreground))] hover:text-[hsl(var(--destructive))]"
                  @click="confirmRemoveCategory(cat)"
                >
                  <Trash2 class="h-4 w-4" />
                </Button>
              </li>
            </ul>
            <div class="mt-4 grid gap-2 sm:grid-cols-[minmax(0,1fr)_minmax(14rem,auto)_auto] sm:items-end">
              <FormInput
                id="new_category"
                v-model="newCategoryName"
                :placeholder="t('new_category_placeholder')"
                class="flex-1"
                @keydown.enter.prevent="addCategory"
              />
              <FormSelect
                id="new_category_account"
                v-model="newCategoryDefaultAccountId"
                :label="t('default_expense_account')"
                :options="expenseAccountOptions"
              />
              <Button :disabled="addingCategory || !newCategoryName.trim()" @click="addCategory">
                <Plus class="mr-1 h-4 w-4" />
                {{ t('add') }}
              </Button>
            </div>
          </CardContent>
        </Card>
      </div>

      <!-- Modules Tab -->
      <div v-show="activeTab === 'modules'" id="tabpanel-modules" role="tabpanel" aria-labelledby="tab-modules">
        <Card>
          <CardHeader>
            <CardTitle>{{ t('settings_modules_title') }}</CardTitle>
            <CardDescription>{{ t('settings_modules_desc') }}</CardDescription>
          </CardHeader>
          <CardContent>
            <form class="space-y-3" @submit.prevent="submitModules">
              <!-- Activity-type preset -->
              <div class="mb-2 rounded-lg border border-[hsl(var(--border))] bg-[hsl(var(--muted))]/40 p-4">
                <FormSelect
                  id="modules_business_type"
                  v-model="modulesForm.business_type"
                  :label="t('business_type')"
                  :options="businessTypeOptions"
                  :placeholder="t('select_placeholder')"
                  :error="modulesForm.errors.business_type"
                />
                <p class="mt-1 text-xs text-[hsl(var(--muted-foreground))]">{{ t('modules_preset_hint') }}</p>
              </div>

              <label
                v-for="key in modules"
                :key="key"
                class="flex items-start gap-3 rounded-lg border border-[hsl(var(--border))] p-3 hover:bg-[hsl(var(--accent))]/50"
              >
                <input
                  type="checkbox"
                  v-model="modulesForm.modules[key]"
                  class="mt-0.5 h-4 w-4 rounded border-[hsl(var(--border))]"
                />
                <div class="flex-1">
                  <div class="text-sm font-medium">{{ t('module_' + key) }}</div>
                  <div class="text-xs text-[hsl(var(--muted-foreground))]">{{ t('module_' + key + '_desc') }}</div>
                </div>
              </label>
              <div class="flex justify-end pt-2">
                <Button type="submit" :disabled="modulesForm.processing">{{ t('save') }}</Button>
              </div>
            </form>
          </CardContent>
        </Card>
      </div>
    </div>
        </div>
      </div>

    <ConfirmDialog
      :open="!!categoryToDelete"
      :title="t('delete')"
      :message="t('are_you_sure')"
      :confirm-label="t('delete')"
      @confirm="removeCategory"
      @cancel="categoryToDelete = null"
    />

    <ConfirmDialog
      :open="!!catalogItemToDelete"
      :title="t('delete')"
      :message="t('are_you_sure')"
      :confirm-label="t('delete')"
      @confirm="removeCatalogItem"
      @cancel="catalogItemToDelete = null"
    />
  </AppLayout>
</template>
