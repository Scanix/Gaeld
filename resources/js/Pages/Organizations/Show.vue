<script setup>
import { usePage, router, useForm } from '@inertiajs/vue3'
import AppLayout from '@/Components/AppLayout.vue'
import Card from '@/Components/UI/Card.vue'
import CardHeader from '@/Components/UI/CardHeader.vue'
import CardTitle from '@/Components/UI/CardTitle.vue'
import CardContent from '@/Components/UI/CardContent.vue'
import Button from '@/Components/UI/Button.vue'
import Badge from '@/Components/UI/Badge.vue'
import Alert from '@/Components/UI/Alert.vue'
import FormInput from '@/Components/UI/FormInput.vue'
import FormSelect from '@/Components/UI/FormSelect.vue'
import DataTable from '@/Components/UI/DataTable.vue'
import Modal from '@/Components/UI/Modal.vue'
import ConfirmDialog from '@/Components/UI/ConfirmDialog.vue'
import Breadcrumb from '@/Components/UI/Breadcrumb.vue'
import { ref, computed } from 'vue'

const props = defineProps({
  organization: Object,
  invitations: { type: Array, default: () => [] },
  canManageUsers: { type: Boolean, default: false },
  canAddMember: { type: Boolean, default: true },
  memberQuota: { type: Object, default: () => ({}) },
  availableEmployees: { type: Array, default: () => [] },
})

const page = usePage()

import { useTranslations } from '@/lib/useTranslations'
const { t } = useTranslations()

const currentUser = computed(() => page.props.auth?.user)
const currentUserOrgRole = computed(() =>
  page.props.auth?.organizations?.find(o => o.id === props.organization.id)?.role
)
const isOwner = computed(() => currentUserOrgRole.value === 'owner')
const isOwnerOrAdmin = computed(() => ['owner', 'admin'].includes(currentUserOrgRole.value))
const memberLimitReached = computed(() =>
  props.canManageUsers
  && !props.canAddMember
  && props.memberQuota?.limit !== -1,
)

const localeOptions = [
  { value: 'en', label: t('locale_en') },
  { value: 'fr', label: t('locale_fr') },
  { value: 'de', label: t('locale_de') },
  { value: 'it', label: t('locale_it') },
]

// --- Members Table ---
const roleVariants = {
  owner: 'default',
  admin: 'info',
  member: 'secondary',
  viewer: 'outline',
}

const roleLabels = {
  owner: t('role_owner'),
  admin: t('role_admin'),
  accountant: t('role_accountant'),
  external_accountant: t('role_external_accountant'),
  member: t('role_member'),
  employee: t('role_employee'),
  viewer: t('role_viewer'),
}

const roleOptions = [
  { value: 'owner', label: t('role_owner') },
  { value: 'admin', label: t('role_admin') },
  { value: 'accountant', label: t('role_accountant') },
  { value: 'external_accountant', label: t('role_external_accountant') },
  { value: 'member', label: t('role_member') },
  { value: 'employee', label: t('role_employee') },
  { value: 'viewer', label: t('role_viewer') },
]

const roleOptionsForInvite = computed(() => {
  if (isOwner.value) return roleOptions
  return roleOptions.filter(r => r.value !== 'owner')
})

const userColumns = computed(() => {
  const cols = [
    { key: 'name', label: t('name') },
    { key: 'email', label: t('email') },
    { key: 'pivot', label: t('role') },
  ]
  if (props.canManageUsers) {
    cols.push({ key: 'actions', label: '' })
  }
  return cols
})

// --- Role Change ---
const employeeRoleTarget = ref(null)
const employeeRoleForm = useForm({ employee_id: '' })

function changeRole(user, newRole) {
  if (newRole === 'employee') {
    employeeRoleTarget.value = user
    employeeRoleForm.employee_id = ''
    return
  }

  router.post(`/organizations/${props.organization.id}/members/${user.id}/role`, {
    role: newRole,
  }, { preserveScroll: true })
}

function assignEmployeeRole() {
  employeeRoleForm.transform(data => ({ ...data, role: 'employee' })).post(
    `/organizations/${props.organization.id}/members/${employeeRoleTarget.value.id}/role`,
    {
      preserveScroll: true,
      onSuccess: () => { employeeRoleTarget.value = null },
    },
  )
}

// --- Remove Member ---
const removeTarget = ref(null)
function confirmRemove(user) { removeTarget.value = user }
function executeRemove() {
  router.delete(`/organizations/${props.organization.id}/members/${removeTarget.value.id}`, {
    preserveScroll: true,
    onFinish: () => { removeTarget.value = null },
  })
}

// --- Leave Organization ---
const showLeaveConfirm = ref(false)
function executeLeave() {
  router.post(`/organizations/${props.organization.id}/leave`, {}, {
    onFinish: () => { showLeaveConfirm.value = false },
  })
}

// --- Delete Organization ---
const showDeleteConfirm = ref(false)
function executeDelete() {
  router.delete(`/organizations/${props.organization.id}`, {
    onFinish: () => { showDeleteConfirm.value = false },
  })
}

// --- Invite Member Modal ---
const showInviteModal = ref(false)
const inviteForm = useForm({
  email: '',
  role: 'member',
})

function submitInvite() {
  inviteForm.post(`/organizations/${props.organization.id}/invitations`, {
    onSuccess: () => {
      showInviteModal.value = false
      inviteForm.reset()
    },
    preserveScroll: true,
  })
}

// --- Invitation Actions ---
function cancelInvitation(invitation) {
  router.delete(`/organizations/${props.organization.id}/invitations/${invitation.id}`, {
    preserveScroll: true,
  })
}

function resendInvitation(invitation) {
  router.post(`/organizations/${props.organization.id}/invitations/${invitation.id}/resend`, {}, {
    preserveScroll: true,
  })
}

// --- Pending Invitations Table ---
const invitationColumns = computed(() => [
  { key: 'email', label: t('email') },
  { key: 'role', label: t('role') },
  { key: 'inviter', label: t('invited_by'), format: (v) => v?.name ?? '—' },
  { key: 'expires_at', label: t('expires'), format: (v) => v ? new Date(v).toLocaleDateString() : '—' },
  { key: 'actions', label: '' },
])

function canChangeUserRole(user) {
  // Can't change own role if sole owner
  if (user.id === currentUser.value?.id) return false
  return true
}
</script>

<template>
  <AppLayout :title="organization.name">
    <Breadcrumb :items="[{ label: t('organizations'), href: '/organizations' }, { label: organization.name }]" class="mb-4" />

    <div class="flex flex-wrap items-center justify-between gap-3 mb-6">
      <div class="flex items-center gap-3">
        <h2 class="text-xl font-semibold">{{ organization.name }}</h2>
      </div>
      <div class="flex flex-wrap items-center gap-2">
        <Button
          v-if="!isOwner && organization.users?.length > 1"
          variant="outline"
          @click="showLeaveConfirm = true"
        >{{ t('leave_organization') }}</Button>
        <Button v-if="isOwnerOrAdmin" as="a" href="/settings">{{ t('edit_settings') }}</Button>
        <Button
          v-if="isOwner"
          variant="destructive"
          @click="showDeleteConfirm = true"
        >{{ t('delete_organization') }}</Button>
      </div>
    </div>

    <div class="grid gap-6 lg:grid-cols-2">
      <!-- Organization Details -->
      <Card>
        <CardHeader><CardTitle>{{ t('organization_details') }}</CardTitle></CardHeader>
        <CardContent>
          <dl class="grid grid-cols-2 gap-y-3 text-sm">
            <dt class="text-[hsl(var(--muted-foreground))]">{{ t('legal_name') }}</dt>
            <dd>{{ organization.legal_name || '—' }}</dd>
            <dt class="text-[hsl(var(--muted-foreground))]">{{ t('address') }}</dt>
            <dd>{{ organization.address || '—' }}</dd>
            <dt class="text-[hsl(var(--muted-foreground))]">{{ t('city') }}</dt>
            <dd>{{ [organization.postal_code, organization.city].filter(Boolean).join(' ') || '—' }}</dd>
            <dt class="text-[hsl(var(--muted-foreground))]">{{ t('canton') }}</dt>
            <dd>{{ organization.canton || '—' }}</dd>
            <dt class="text-[hsl(var(--muted-foreground))]">{{ t('country') }}</dt>
            <dd>{{ organization.country || '—' }}</dd>
            <dt class="text-[hsl(var(--muted-foreground))]">{{ t('vat_number') }}</dt>
            <dd>{{ organization.vat_number || '—' }}</dd>
            <dt class="text-[hsl(var(--muted-foreground))]">{{ t('currency') }}</dt>
            <dd>{{ organization.currency || 'CHF' }}</dd>
            <dt class="text-[hsl(var(--muted-foreground))]">{{ t('locale') }}</dt>
            <dd class="uppercase">{{ organization.locale || '—' }}</dd>
            <dt class="text-[hsl(var(--muted-foreground))]">{{ t('require_two_factor') }}</dt>
            <dd>
              <Badge :variant="organization.require_two_factor ? 'default' : 'secondary'">
                {{ organization.require_two_factor ? t('enabled') : t('disabled') }}
              </Badge>
            </dd>
          </dl>
        </CardContent>
      </Card>

      <!-- Settings -->
      <Card>
        <CardHeader><CardTitle>{{ t('organization_settings') }}</CardTitle></CardHeader>
        <CardContent>
          <dl class="grid grid-cols-2 gap-y-3 text-sm">
            <dt class="text-[hsl(var(--muted-foreground))]">{{ t('default_payment_terms') }}</dt>
            <dd>{{ t('payment_terms_days', { days: organization.default_payment_terms_days ?? 30 }) }}</dd>
          </dl>
        </CardContent>
      </Card>
    </div>

    <!-- Members -->
    <Card id="members" class="mt-6 scroll-mt-20">
      <CardHeader>
        <div class="flex items-center justify-between">
          <div>
            <CardTitle>{{ t('members') }}</CardTitle>
            <p
              v-if="memberQuota.limit !== undefined && memberQuota.limit !== -1"
              class="mt-1 text-xs text-[hsl(var(--muted-foreground))]"
            >
              {{ t('member_usage', { current: memberQuota.total, limit: memberQuota.limit }) }}
            </p>
          </div>
          <Button
            v-if="canManageUsers && canAddMember"
            size="sm"
            @click="showInviteModal = true"
          >{{ t('invite_member') }}</Button>
        </div>
      </CardHeader>
      <CardContent>
        <Alert
          v-if="memberLimitReached"
          variant="warning"
          :title="t('member_limit_reached_title')"
          class="mb-4"
        >
          <p>
            {{ t('member_limit_reached', {
              plan: memberQuota.plan_name || t('current_plan'),
              current: memberQuota.total,
              limit: memberQuota.limit,
            }) }}
          </p>
          <Button
            v-if="memberQuota.billing_available"
            as="a"
            href="/billing"
            variant="link"
            size="sm"
            class="mt-2 h-auto p-0"
          >
            {{ t('view_billing') }}
          </Button>
        </Alert>
        <DataTable
          :columns="userColumns"
          :rows="organization.users ?? []"
          :empty-message="t('no_members')"
        >
          <template #cell-pivot="{ value, row }">
            <div v-if="canManageUsers && canChangeUserRole(row)" class="w-28">
              <select
                :value="value?.role"
                class="w-full rounded-md border border-[hsl(var(--input))] bg-transparent px-2 py-1 text-sm"
                @change="changeRole(row, $event.target.value)"
              >
                <option v-for="opt in roleOptions" :key="opt.value" :value="opt.value">
                  {{ opt.label }}
                </option>
              </select>
            </div>
            <Badge v-else :variant="roleVariants[value?.role] ?? 'secondary'">
              {{ roleLabels[value?.role] ?? value?.role ?? 'member' }}
            </Badge>
          </template>
          <template #cell-actions="{ row }">
            <Button
              v-if="canManageUsers && row.id !== currentUser?.id"
              variant="ghost"
              size="sm"
              class="text-[hsl(var(--destructive))]"
              @click="confirmRemove(row)"
            >{{ t('remove_member') }}</Button>
          </template>
        </DataTable>
      </CardContent>
    </Card>

    <!-- Pending Invitations -->
    <Card v-if="canManageUsers && invitations.length > 0" class="mt-6">
      <CardHeader><CardTitle>{{ t('pending_invitations') }}</CardTitle></CardHeader>
      <CardContent>
        <DataTable
          :columns="invitationColumns"
          :rows="invitations"
          :empty-message="'—'"
        >
          <template #cell-role="{ value }">
            <Badge :variant="roleVariants[value] ?? 'secondary'">
              {{ roleLabels[value] ?? value }}
            </Badge>
          </template>
          <template #cell-actions="{ row }">
            <div class="flex gap-2">
              <Button variant="ghost" size="sm" @click="resendInvitation(row)">{{ t('resend') }}</Button>
              <Button variant="ghost" size="sm" class="text-[hsl(var(--destructive))]" @click="cancelInvitation(row)">{{ t('cancel_invitation') }}</Button>
            </div>
          </template>
        </DataTable>
      </CardContent>
    </Card>

    <!-- Invite Member Modal -->
    <Modal :show="showInviteModal" @close="showInviteModal = false" :title="t('invite_member')">
      <form class="space-y-6" @submit.prevent="submitInvite">
        <FormInput
          id="invite_email"
          v-model="inviteForm.email"
          type="email"
          :label="t('email')"
          :error="inviteForm.errors.email"
          required
        />
        <FormSelect
          id="invite_role"
          v-model="inviteForm.role"
          :label="t('role')"
          :options="roleOptionsForInvite"
          :error="inviteForm.errors.role"
        />
        <div class="flex justify-end gap-3">
          <Button variant="outline" @click="showInviteModal = false">{{ t('cancel') }}</Button>
          <Button type="submit" :disabled="inviteForm.processing">{{ t('invite_member') }}</Button>
        </div>
      </form>
    </Modal>

    <!-- Remove Member Confirmation -->
    <Modal :show="!!employeeRoleTarget" @close="employeeRoleTarget = null" :title="t('role_employee')">
      <form class="space-y-6" @submit.prevent="assignEmployeeRole">
        <FormSelect
          id="employee_record"
          v-model="employeeRoleForm.employee_id"
          :label="t('employee')"
          :options="availableEmployees"
          :error="employeeRoleForm.errors.employee_id"
          required
        />
        <div class="flex justify-end gap-3">
          <Button type="button" variant="outline" @click="employeeRoleTarget = null">{{ t('cancel') }}</Button>
          <Button type="submit" :disabled="employeeRoleForm.processing">{{ t('save') }}</Button>
        </div>
      </form>
    </Modal>

    <!-- Remove Member Confirmation -->
    <ConfirmDialog
      :open="!!removeTarget"
      :title="t('remove_member')"
      :message="t('confirm_remove_member', { name: removeTarget?.name })"
      @confirm="executeRemove"
      @cancel="removeTarget = null"
    />

    <!-- Leave Organization Confirmation -->
    <ConfirmDialog
      :open="showLeaveConfirm"
      :title="t('leave_organization')"
      :message="t('confirm_leave_organization', { name: organization.name })"
      @confirm="executeLeave"
      @cancel="showLeaveConfirm = false"
    />

    <!-- Delete Organization Confirmation -->
    <ConfirmDialog
      :open="showDeleteConfirm"
      :title="t('delete_organization')"
      :message="t('confirm_delete_organization', { name: organization.name })"
      variant="destructive"
      @confirm="executeDelete"
      @cancel="showDeleteConfirm = false"
    />
  </AppLayout>
</template>
