<script setup>
/**
 * Payment account selector for invoice forms.
 *
 * An empty value means "automatic": the server picks the customer's default
 * account (same currency), then an account in the invoice currency, then the
 * organization's default invoicing account. The hint shows which account the
 * automatic choice currently resolves to.
 */
import { computed } from 'vue'
import FormSelect from '@/Components/UI/FormSelect.vue'
import { useTranslations } from '@/lib/useTranslations'
import { automaticBankAccount, bankAccountLabel, bankAccountOptions } from '@/lib/bankAccountOptions'

const props = defineProps({
  modelValue: { type: [String, Number], default: '' },
  accounts: { type: Array, default: () => [] },
  currency: { type: String, default: 'CHF' },
  customerDefaultId: { type: [String, Number], default: null },
  error: { type: String, default: undefined },
})

defineEmits(['update:modelValue'])

const { t } = useTranslations()

const automatic = computed(() => automaticBankAccount(props.accounts, props.currency, props.customerDefaultId))

const options = computed(() => bankAccountOptions(
  props.accounts,
  automatic.value
    ? `${t('invoice_bank_account_automatic')}: ${bankAccountLabel(automatic.value, props.currency)}`
    : t('invoice_bank_account_automatic'),
  props.currency,
))

const selected = computed(() => props.accounts.find((account) => String(account.id) === String(props.modelValue ?? '')))

const currencyMismatch = computed(() => {
  const account = selected.value ?? automatic.value
  if (!account?.currency || !props.currency) return null
  return account.currency.toUpperCase() !== props.currency.toUpperCase() ? account.currency.toUpperCase() : null
})
</script>

<template>
  <div>
    <FormSelect
      id="bank_account_id"
      :model-value="modelValue == null ? '' : String(modelValue)"
      :label="t('invoice_bank_account')"
      :options="options"
      :error="error"
      @update:model-value="$emit('update:modelValue', $event)"
    />
    <p
      v-if="currencyMismatch"
      class="mt-1 text-xs text-[hsl(var(--destructive))]"
      role="status"
    >
      {{ t('invoice_bank_account_currency_mismatch', { account: currencyMismatch, invoice: currency.toUpperCase() }) }}
    </p>
    <p v-else class="mt-1 text-xs text-[hsl(var(--muted-foreground))]">
      {{ t('invoice_bank_account_hint') }}
    </p>
  </div>
</template>
