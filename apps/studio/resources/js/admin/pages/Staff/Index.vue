<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import { Check } from 'lucide-vue-next'
import { router, useForm } from '@inertiajs/vue3'
import AdminLayout from '@/admin/layouts/AdminLayout.vue'
import Page from '@/ui/page/Page.vue'
import PageHead from '@/ui/page/PageHead.vue'
import Chip from '@/ui/page/Chip.vue'
import { Button } from '@/ui/button'
import { Input } from '@/ui/input'
import { Alert, AlertDescription, AlertTitle } from '@/ui/alert'
import { copyText } from '@/ui/copy-button'
import { Field } from '@/ui/field'
import { Table, TableCell, TableHead, TableRow } from '@/ui/table'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/ui/select'
import { Dialog, DialogBody, DialogClose, DialogContent, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/ui/dialog'
import { AlertDialog, AlertDialogAction, AlertDialogCancel, AlertDialogContent, AlertDialogFooter, AlertDialogHeader, AlertDialogTitle } from '@/ui/alert-dialog'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/ui/dropdown-menu'
import { SlideOver, SlideOverBody, SlideOverContent, SlideOverHeader, SlideOverTitle } from '@/ui/slide-over'
import { memberActions, requiresPasswordForRoleChange, teamHeadlineState } from '@/admin/lib/staffTeam'

type Member = {
  id: string
  isSelf?: boolean
  name: string
  email: string
  role: string
  roleLabel: string
  mfaConfirmed: boolean
  transferable: boolean
  canChangeRole?: boolean
}

type Invitation = {
  id: string
  email: string
  name: string
  role?: string
  roleLabel: string
  expiresOn: string
  expiresSoon?: boolean
  deliveryFailed: boolean
}

const props = withDefaults(defineProps<{
  staff: Member[]
  invitations: Invitation[]
  expiringInvitationCount?: number
  roles: { value: string; label: string; capabilities: string[] }[]
  capabilities: { value: string; label: string }[]
}>(), {
  expiringInvitationCount: 0,
})

const headline = computed(() =>
  teamHeadlineState({
    expiringCount: props.expiringInvitationCount,
    pendingCount: props.invitations.length,
    memberCount: props.staff.length,
  }),
)

const inviting = ref(false)
const form = useForm({ name: '', email: '', role: 'contributor', current_password: '' })
const needsInvitePassword = computed(() => form.role === 'admin')

watch(needsInvitePassword, (needed) => {
  if (!needed) {
    form.current_password = ''
    form.clearErrors('current_password')
  }
})

function invite() {
  form
    .transform((data) => (needsInvitePassword.value ? data : { name: data.name, email: data.email, role: data.role }))
    .post('/team/einladungen', {
      preserveScroll: true,
      onSuccess: () => {
        form.reset()
        inviting.value = false
      },
    })
}

const changingRole = ref<Member | null>(null)
const roleForm = useForm({ role: 'contributor', current_password: '' })

const needsRolePassword = computed(() =>
  changingRole.value !== null && requiresPasswordForRoleChange(changingRole.value.role, roleForm.role),
)

const canSubmitRoleChange = computed(() =>
  changingRole.value !== null && roleForm.role !== changingRole.value.role,
)

watch(needsRolePassword, (needed) => {
  if (!needed) {
    roleForm.current_password = ''
    roleForm.clearErrors('current_password')
  }
})

function openRoleChange(member: Member) {
  roleForm.clearErrors()
  roleForm.role = member.role
  roleForm.current_password = ''
  changingRole.value = member
}

function submitRoleChange() {
  if (!changingRole.value || !canSubmitRoleChange.value) return
  roleForm
    .transform((data) => (needsRolePassword.value ? data : { role: data.role }))
    .patch(`/team/${changingRole.value.id}/rolle`, {
      preserveScroll: true,
      onSuccess: () => {
        roleForm.reset('current_password')
        changingRole.value = null
      },
    })
}

const transferring = ref<Member | null>(null)
const transferForm = useForm({ current_password: '' })

function transfer() {
  if (!transferring.value) return
  transferForm.post(`/team/${transferring.value.id}/inhaber`, {
    preserveScroll: true,
    onSuccess: () => {
      transferForm.reset()
      transferring.value = null
    },
  })
}

const revoking = ref<Invitation | null>(null)

function confirmRevoke() {
  if (!revoking.value) return
  const target = revoking.value
  revoking.value = null
  router.delete(`/team/einladungen/${target.id}`, { preserveScroll: true })
}

const permissionsOpen = ref(false)
const busy = ref<string | null>(null)
const copied = ref<{ id: string; link: string; ok: boolean } | null>(null)

function resend(invitation: Invitation) {
  copied.value = null
  router.post(`/team/einladungen/${invitation.id}/erneut`, {}, {
    preserveScroll: true,
    onStart: () => (busy.value = invitation.id),
    onFinish: () => (busy.value = null),
  })
}

const copyingAdminLink = ref<Invitation | null>(null)
const adminLinkForm = useForm({ current_password: '' })

function copyLink(invitation: Invitation) {
  if (invitation.role === 'admin') {
    adminLinkForm.clearErrors()
    adminLinkForm.current_password = ''
    copyingAdminLink.value = invitation
    return
  }

  router.post(`/team/einladungen/${invitation.id}/link`, {}, {
    preserveScroll: true,
    onStart: () => (busy.value = invitation.id),
    onFinish: () => (busy.value = null),
    onSuccess: async (page) => {
      const link = String(page.props.flash.secret ?? '')
      copied.value = { id: invitation.id, link, ok: await copyText(link) }
    },
  })
}

function submitAdminLink() {
  if (!copyingAdminLink.value) return
  const target = copyingAdminLink.value
  adminLinkForm.post(`/team/einladungen/${target.id}/link`, {
    preserveScroll: true,
    onStart: () => (busy.value = target.id),
    onFinish: () => (busy.value = null),
    onSuccess: async (page) => {
      const link = String(page.props.flash.secret ?? '')
      copied.value = { id: target.id, link, ok: await copyText(link) }
      adminLinkForm.reset()
      copyingAdminLink.value = null
    },
  })
}

watch(
  () => props.invitations.filter((invitation) => invitation.deliveryFailed).map((invitation) => invitation.id),
  async (ids, before) => {
    const fresh = ids.find((id) => !before.includes(id))
    if (fresh === undefined) return

    await nextTick()
    if (document.activeElement === null || document.activeElement === document.body) {
      document.getElementById(`invitation-alert-${fresh}`)?.focus()
    }
  },
)

function initials(name: string) {
  const words = name.trim().split(/\s+/).filter(Boolean)

  return (words.length > 1 ? [words[0], words[words.length - 1]] : words)
    .map((word) => word[0])
    .join('')
    .toUpperCase()
}

function formatExpiryDate(value: string): string {
  const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value)
  if (!match) return value
  return `${match[3]}.${match[2]}.`
}

function actionsFor(member: Member) {
  return memberActions({
    isSelf: Boolean(member.isSelf),
    canChangeRole: Boolean(member.canChangeRole),
    transferable: member.transferable,
  })
}
</script>

<template>
  <AdminLayout active="team">
    <Page data-tokens wide>
      <div class="min-w-0 flex-1">
        <div class="mx-auto w-full max-w-[1480px]">
          <PageHead
            :kicker="$t('team.title')"
            :title="headline.kind === 'expiring'
              ? $t('team.headlineExpiring', headline.count)
              : headline.kind === 'pending'
                ? $t('team.headlinePending', headline.count)
                : $t('team.headlineMembers', headline.count)"
          >
            <Dialog v-model:open="inviting">
              <DialogTrigger as-child>
                <Button class="ml-auto max-[640px]:ml-0 max-[640px]:w-full" variant="default" type="button">
                  {{ $t('team.invite') }}
                </Button>
              </DialogTrigger>

              <DialogContent>
                <DialogHeader>
                  <DialogTitle>{{ $t('team.invite') }}</DialogTitle>
                </DialogHeader>

                <DialogBody>
                  <form id="team-invite-form" class="grid grid-cols-2 gap-x-6 gap-y-4 max-[640px]:grid-cols-1" @submit.prevent="invite">
                    <Field id="name" wide :label="$t('team.name')" :error="form.errors.name">
                      <Input id="name" v-model="form.name" type="text" required />
                    </Field>
                    <Field id="email" :label="$t('auth.email')" :error="form.errors.email">
                      <Input id="email" v-model="form.email" type="email" required />
                    </Field>
                    <Field id="role" :label="$t('team.role')">
                      <Select :model-value="form.role" @update:model-value="(value) => (form.role = String(value))">
                        <SelectTrigger id="role">
                          <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                          <SelectItem v-for="role in roles" :key="role.value" :value="role.value">{{ role.label }}</SelectItem>
                        </SelectContent>
                      </Select>
                    </Field>
                    <Field
                      v-if="needsInvitePassword"
                      id="invite-current-password"
                      wide
                      :label="$t('profile.currentPassword')"
                      :error="form.errors.current_password"
                    >
                      <Input
                        id="invite-current-password"
                        v-model="form.current_password"
                        type="password"
                        autocomplete="current-password"
                        required
                      />
                    </Field>
                  </form>
                </DialogBody>

                <DialogFooter>
                  <DialogClose as-child>
                    <Button variant="secondary" type="button">{{ $t('common.cancel') }}</Button>
                  </DialogClose>
                  <Button type="submit" form="team-invite-form" :disabled="form.processing">{{ $t('team.send') }}</Button>
                </DialogFooter>
              </DialogContent>
            </Dialog>
          </PageHead>

          <div class="grid grid-cols-[minmax(0,1fr)_380px] items-start gap-4 px-6 pt-6 pb-8 max-[1024px]:grid-cols-1 max-[640px]:px-4">
            <div class="flex min-w-0 flex-col gap-4">
              <section v-if="invitations.length" class="surface-card rounded-[var(--r-lg)] p-6 max-[640px]:p-4">
                <h2 class="mb-2 text-body font-semibold">{{ $t('team.pending') }}</h2>

                <template v-for="invitation in invitations" :key="invitation.id">
                  <div class="flex min-h-16 flex-wrap items-center gap-4 border-t border-border py-3 first-of-type:border-t-0">
                    <span class="grid size-10 flex-none place-items-center rounded-full bg-accent-bg text-small font-semibold text-foreground">
                      {{ initials(invitation.name) }}
                    </span>
                    <div class="min-w-0 flex-1">
                      <div class="flex flex-wrap items-center gap-2">
                        <span class="text-body font-semibold text-foreground">{{ invitation.name }}</span>
                        <Chip v-if="invitation.deliveryFailed" tone="danger">{{ $t('team.undelivered') }}</Chip>
                      </div>
                      <p class="text-small text-muted-foreground">
                        {{ invitation.roleLabel }}, {{ $t('team.expires', { date: formatExpiryDate(invitation.expiresOn) }) }}
                      </p>
                    </div>
                    <div class="flex items-center gap-2 max-[640px]:w-full">
                      <Button
                        type="button"
                        variant="secondary"
                        class="max-[640px]:flex-1"
                        :disabled="busy === invitation.id"
                        @click="resend(invitation)"
                      >
                        {{ $t('team.resend') }}
                      </Button>
                      <DropdownMenu>
                        <DropdownMenuTrigger as-child>
                          <Button
                            type="button"
                            variant="secondary"
                            :aria-label="$t('team.actionsFor', { name: invitation.name })"
                          >
                            {{ $t('team.more') }}
                          </Button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="end">
                          <DropdownMenuItem :disabled="busy === invitation.id" @select="copyLink(invitation)">
                            {{ $t('team.copyLink') }}
                          </DropdownMenuItem>
                          <DropdownMenuItem class="text-destructive" @select="revoking = invitation">
                            {{ $t('team.revoke') }}
                          </DropdownMenuItem>
                        </DropdownMenuContent>
                      </DropdownMenu>
                    </div>
                  </div>

                  <Alert
                    v-if="invitation.deliveryFailed"
                    :id="`invitation-alert-${invitation.id}`"
                    variant="danger"
                    tabindex="-1"
                    class="mb-2"
                  >
                    <AlertTitle>{{ $t('team.deliveryFailed') }}</AlertTitle>
                    <AlertDescription>{{ invitation.email }}</AlertDescription>
                    <div class="mt-2 flex flex-wrap gap-2">
                      <Button type="button" variant="outline" size="sm" :disabled="busy === invitation.id" @click="copyLink(invitation)">
                        {{ $t('team.copyLink') }}
                      </Button>
                      <Button type="button" variant="outline" size="sm" :disabled="busy === invitation.id" @click="resend(invitation)">
                        {{ $t('team.resend') }}
                      </Button>
                    </div>
                  </Alert>

                  <div v-if="copied?.id === invitation.id" class="mb-2 flex flex-col gap-2">
                    <Input
                      readonly
                      :aria-label="$t('team.link')"
                      :model-value="copied.link"
                      @focus="($event.target as HTMLInputElement).select()"
                    />
                    <span class="text-small text-muted-foreground" aria-live="polite">
                      {{ copied.ok ? $t('gallery.copied') : $t('gallery.copyFailed') }}
                    </span>
                  </div>
                </template>
              </section>

              <section class="surface-card rounded-[var(--r-lg)] p-6 max-[640px]:p-4">
                <h2 class="mb-2 text-body font-semibold">{{ $t('team.members') }}</h2>

                <div
                  v-for="member in staff"
                  :key="member.id"
                  class="flex min-h-16 items-center gap-4 border-t border-border py-3 first-of-type:border-t-0"
                >
                  <span class="grid size-10 flex-none place-items-center rounded-full bg-accent-bg text-small font-semibold text-foreground">
                    {{ initials(member.name) }}
                  </span>
                  <div class="min-w-0 flex-1">
                    <div class="text-body font-semibold text-foreground">
                      {{ member.name }}{{ member.isSelf ? ` ${$t('team.you')}` : '' }}
                    </div>
                    <p class="text-small text-muted-foreground">
                      {{ member.roleLabel }}<template v-if="!member.mfaConfirmed">, {{ $t('team.mfaPending') }}</template>
                    </p>
                  </div>

                  <DropdownMenu v-if="actionsFor(member).length">
                    <DropdownMenuTrigger as-child>
                      <Button
                        type="button"
                        variant="secondary"
                        :aria-label="$t('team.actionsFor', { name: member.name })"
                      >
                        {{ $t('team.more') }}
                      </Button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="end">
                      <DropdownMenuItem v-if="actionsFor(member).includes('change_role')" @select="openRoleChange(member)">
                        {{ $t('team.changeRole') }}
                      </DropdownMenuItem>
                      <DropdownMenuItem v-if="actionsFor(member).includes('transfer_ownership')" @select="transferring = member">
                        {{ $t('team.transfer') }}
                      </DropdownMenuItem>
                    </DropdownMenuContent>
                  </DropdownMenu>
                </div>
              </section>
            </div>

            <section class="surface-card rounded-[var(--r-lg)] p-6 max-[640px]:p-4">
              <h2 class="mb-4 text-body font-semibold">{{ $t('team.whoCanWhat') }}</h2>
              <dl class="mb-4 flex flex-col gap-4">
                <div v-for="role in roles" :key="role.value">
                  <dt class="text-body font-semibold text-foreground">{{ role.label }}</dt>
                  <dd class="mt-1 text-small text-muted-foreground">{{ $t(`team.roleSummary.${role.value}`) }}</dd>
                </div>
              </dl>
              <Button type="button" variant="secondary" class="max-[640px]:w-full" @click="permissionsOpen = true">
                {{ $t('team.comparePermissions') }}
              </Button>
            </section>
          </div>
        </div>
      </div>

      <AlertDialog :open="revoking !== null" @update:open="(open) => { if (!open) revoking = null }">
        <AlertDialogContent>
          <AlertDialogHeader>
            <AlertDialogTitle>{{ $t('team.revokeConfirm', { email: revoking?.email }) }}</AlertDialogTitle>
          </AlertDialogHeader>
          <AlertDialogFooter>
            <AlertDialogCancel>{{ $t('common.cancel') }}</AlertDialogCancel>
            <AlertDialogAction @click="confirmRevoke">{{ $t('team.revoke') }}</AlertDialogAction>
          </AlertDialogFooter>
        </AlertDialogContent>
      </AlertDialog>

      <Dialog :open="changingRole !== null" @update:open="(open) => { if (!open) changingRole = null }">
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{{ $t('team.changeRoleTitle', { name: changingRole?.name }) }}</DialogTitle>
          </DialogHeader>

          <DialogBody>
            <form id="team-role-form" class="flex flex-col gap-4" @submit.prevent="submitRoleChange">
              <Field id="change-role-select" :label="$t('team.role')" :error="roleForm.errors.role">
                <Select :model-value="roleForm.role" @update:model-value="(value) => (roleForm.role = String(value))">
                  <SelectTrigger id="change-role-select">
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectItem v-for="role in roles" :key="role.value" :value="role.value">{{ role.label }}</SelectItem>
                  </SelectContent>
                </Select>
              </Field>
              <Field
                v-if="needsRolePassword"
                id="role-current-password"
                :label="$t('profile.currentPassword')"
                :error="roleForm.errors.current_password"
              >
                <Input
                  id="role-current-password"
                  v-model="roleForm.current_password"
                  type="password"
                  autocomplete="current-password"
                  required
                />
              </Field>
            </form>
          </DialogBody>

          <DialogFooter>
            <DialogClose as-child>
              <Button variant="secondary" type="button">{{ $t('common.cancel') }}</Button>
            </DialogClose>
            <Button type="submit" form="team-role-form" :disabled="roleForm.processing || !canSubmitRoleChange">
              {{ $t('team.changeRoleSave') }}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      <Dialog :open="copyingAdminLink !== null" @update:open="(open) => { if (!open) copyingAdminLink = null }">
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{{ $t('team.copyLink') }}</DialogTitle>
          </DialogHeader>

          <DialogBody>
            <form id="team-admin-link-form" @submit.prevent="submitAdminLink">
              <Field id="admin-link-password" :label="$t('profile.currentPassword')" :error="adminLinkForm.errors.current_password">
                <Input id="admin-link-password" v-model="adminLinkForm.current_password" type="password" autocomplete="current-password" required />
              </Field>
            </form>
          </DialogBody>

          <DialogFooter>
            <DialogClose as-child>
              <Button variant="secondary" type="button">{{ $t('common.cancel') }}</Button>
            </DialogClose>
            <Button type="submit" form="team-admin-link-form" :disabled="adminLinkForm.processing">{{ $t('team.copyLink') }}</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      <Dialog :open="transferring !== null" @update:open="(open) => { if (!open) transferring = null }">
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{{ $t('team.transferTitle', { name: transferring?.name }) }}</DialogTitle>
          </DialogHeader>

          <DialogBody>
            <form id="team-transfer-form" @submit.prevent="transfer">
              <Field id="transfer-password" :label="$t('profile.currentPassword')" :error="transferForm.errors.current_password">
                <Input id="transfer-password" v-model="transferForm.current_password" type="password" autocomplete="current-password" required />
              </Field>
            </form>
          </DialogBody>

          <DialogFooter>
            <DialogClose as-child>
              <Button variant="secondary" type="button">{{ $t('common.cancel') }}</Button>
            </DialogClose>
            <Button type="submit" form="team-transfer-form" :disabled="transferForm.processing">{{ $t('team.transferConfirm') }}</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      <SlideOver v-model:open="permissionsOpen">
        <SlideOverContent width="lg">
          <SlideOverHeader>
            <SlideOverTitle>{{ $t('team.permissions') }}</SlideOverTitle>
          </SlideOverHeader>
          <SlideOverBody>
            <div class="overflow-x-auto">
              <Table class="[&_td]:px-3 [&_td:first-child]:pl-0 [&_th]:px-3 [&_th:first-child]:pl-0">
                <thead>
                  <tr>
                    <TableHead />
                    <TableHead v-for="role in roles" :key="role.value" class="text-center">
                      {{ role.label }}
                      <span class="ml-1 font-normal tabular-nums">{{ staff.filter((member) => member.role === role.value).length }}</span>
                    </TableHead>
                  </tr>
                </thead>
                <tbody>
                  <TableRow v-for="capability in capabilities" :key="capability.value">
                    <TableCell>{{ capability.label }}</TableCell>
                    <TableCell v-for="role in roles" :key="role.value" class="text-center align-middle">
                      <Check v-if="role.capabilities.includes(capability.value)" class="inline size-4 stroke-[1.8]" :aria-label="$t('team.allowed')" />
                    </TableCell>
                  </TableRow>
                </tbody>
              </Table>
            </div>
          </SlideOverBody>
        </SlideOverContent>
      </SlideOver>
    </Page>
  </AdminLayout>
</template>
