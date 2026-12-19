<script setup lang="ts">
import { nextTick, ref, watch } from 'vue'
import { Check } from 'lucide-vue-next'
import { router, useForm } from '@inertiajs/vue3'
import AdminLayout from '@/admin/layouts/AdminLayout.vue'
import Page from '@/ui/page/Page.vue'
import PageHead from '@/ui/page/PageHead.vue'
import { Button } from '@/ui/button'
import { Input } from '@/ui/input'
import { Alert, AlertDescription, AlertTitle } from '@/ui/alert'
import { copyText } from '@/ui/copy-button'
import { Field } from '@/ui/field'
import { Table, TableCell, TableHead, TableRow } from '@/ui/table'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/ui/select'
import { Dialog, DialogBody, DialogClose, DialogContent, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/ui/dialog'
import { AlertDialog, AlertDialogAction, AlertDialogCancel, AlertDialogContent, AlertDialogFooter, AlertDialogHeader, AlertDialogTitle, AlertDialogTrigger } from '@/ui/alert-dialog'

type Member = {
  id: string
  name: string
  email: string
  role: string
  roleLabel: string
  mfaConfirmed: boolean
  transferable: boolean
}

type Invitation = { id: string; email: string; name: string; roleLabel: string; expiresOn: string; deliveryFailed: boolean }

const props = defineProps<{
  staff: Member[]
  invitations: Invitation[]
  roles: { value: string; label: string; capabilities: string[] }[]
  capabilities: { value: string; label: string }[]
}>()

const inviting = ref(false)
const form = useForm({ name: '', email: '', role: 'contributor' })

function invite() {
  form.post('/team/einladungen', {
    preserveScroll: true,
    onSuccess: () => {
      form.reset()
      inviting.value = false
    },
  })
}

const transferring = ref<Member | null>(null)
const transferForm = useForm({ current_password: '' })

function transfer() {
  transferForm.post(`/team/${transferring.value!.id}/inhaber`, {
    preserveScroll: true,
    onSuccess: () => {
      transferForm.reset()
      transferring.value = null
    },
  })
}

function revoke(invitation: Invitation) {
  router.delete(`/team/einladungen/${invitation.id}`, { preserveScroll: true })
}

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

function copyLink(invitation: Invitation) {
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

// Only a failure that appears while the page is open takes focus, and only
// from nobody: someone typing in the invite dialog keeps their caret.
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
</script>

<template>
  <AdminLayout active="team">
    <Page data-tokens wide>
      <div class="min-w-0 flex-1">
        <PageHead :title="$t('team.title')">
          <!-- Three fields and you are done — the page behind is the roster you
               are adding to, and it should still be there when you look up. -->
          <Dialog v-model:open="inviting">
            <DialogTrigger as-child>
              <Button class="ml-auto" variant="default" type="button">{{ $t('team.invite') }}</Button>
            </DialogTrigger>

            <DialogContent>
              <DialogHeader>
                <DialogTitle>{{ $t('team.invite') }}</DialogTitle>
              </DialogHeader>

              <DialogBody>
                <form id="team-invite-form" class="grid grid-cols-2 gap-x-6 gap-y-4" @submit.prevent="invite">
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
                </form>
              </DialogBody>

              <DialogFooter>
                <Button class="ml-auto" type="submit" form="team-invite-form" :disabled="form.processing">{{ $t('team.send') }}</Button>
                <DialogClose as-child>
                  <Button variant="ghost" type="button">{{ $t('common.cancel') }}</Button>
                </DialogClose>
              </DialogFooter>
            </DialogContent>
          </Dialog>
        </PageHead>

        <div class="max-w-[900px] px-6 pt-6 pb-8">
          <section v-if="invitations.length" class="mb-6">
            <h2 class="m-0 mb-2 text-small  font-semibold text-ink-2">{{ $t('team.pending') }}</h2>
            <template v-for="invitation in invitations" :key="invitation.id">
            <div class="flex items-center gap-2 py-2 border-t border-rule first-of-type:border-t-0">
              <span class="flex size-8 flex-none items-center justify-center rounded-full bg-sunk-2 text-small  font-semibold text-ink-2">{{ initials(invitation.name) }}</span>
              <span class="min-w-0 flex-1">
                <span class="block text-body  font-semibold ">{{ invitation.name }}</span>
                <span class="mt-px block text-small  text-ink-2">{{ invitation.email }} · {{ invitation.roleLabel }}</span>
              </span>
              <span
                v-if="invitation.deliveryFailed"
                class="flex-none rounded-[var(--r-sm)] bg-late-bg px-2 py-1 text-small font-semibold text-destructive"
              >
                {{ $t('team.undelivered') }}
              </span>
              <span v-else class="flex-none text-small tabular-nums text-ink-2">{{ $t('team.expires', { date: invitation.expiresOn }) }}</span>
              <AlertDialog>
                <AlertDialogTrigger as-child>
                  <Button type="button" variant="outline" tone="accent">{{ $t('team.revoke') }}</Button>
                </AlertDialogTrigger>
                <AlertDialogContent>
                  <AlertDialogHeader>
                    <AlertDialogTitle>{{ $t('team.revokeConfirm', { email: invitation.email }) }}</AlertDialogTitle>
                  </AlertDialogHeader>
                  <AlertDialogFooter>
                    <AlertDialogAction @click="revoke(invitation)">{{ $t('team.revoke') }}</AlertDialogAction>
                    <AlertDialogCancel>{{ $t('common.cancel') }}</AlertDialogCancel>
                  </AlertDialogFooter>
                </AlertDialogContent>
              </AlertDialog>
            </div>
            <Alert
              v-if="invitation.deliveryFailed"
              :id="`invitation-alert-${invitation.id}`"
              variant="destructive"
              tabindex="-1"
              class="mb-2 flex-wrap"
            >
              <div class="min-w-0 flex-1">
                <AlertTitle>{{ $t('team.deliveryFailed') }}</AlertTitle>
                <AlertDescription>{{ invitation.email }}</AlertDescription>
              </div>
              <Button type="button" variant="outline" :disabled="busy === invitation.id" @click="copyLink(invitation)">{{ $t('team.copyLink') }}</Button>
              <Button type="button" variant="outline" :disabled="busy === invitation.id" @click="resend(invitation)">{{ $t('team.resend') }}</Button>
              <template v-if="copied?.id === invitation.id">
                <Input class="basis-full" readonly :aria-label="$t('team.link')" :model-value="copied.link" @focus="($event.target as HTMLInputElement).select()" />
                <span class="basis-full text-small" aria-live="polite">{{ copied.ok ? $t('gallery.copied') : $t('gallery.copyFailed') }}</span>
              </template>
            </Alert>
            </template>
          </section>

          <section>
            <h2 class="m-0 mb-2 text-small  font-semibold text-ink-2">{{ $t('team.members') }}</h2>
            <div
              v-for="member in staff"
              :key="member.id"
              class="flex items-center gap-2 py-2 border-t border-rule first-of-type:border-t-0"
            >
              <span class="flex size-8 flex-none items-center justify-center rounded-full bg-sunk-2 text-small  font-semibold text-ink-2">{{ initials(member.name) }}</span>
              <span class="min-w-0 flex-1">
                <span class="block text-body  font-semibold ">{{ member.name }}</span>
                <span class="mt-px block text-small  text-ink-2">{{ member.email }}</span>
              </span>
              <span class="inline-flex items-center rounded-[var(--r-sm)] bg-sunk-2 px-2 py-1 text-small  font-semibold whitespace-nowrap text-ink-2">{{ member.roleLabel }}</span>
              <!-- An account without the second factor cannot reach anything, so
                   the list says so rather than looking complete. -->
              <span
                class="flex-none rounded-[var(--r-sm)] px-2 py-1 text-small  font-semibold"
                :class="member.mfaConfirmed ? 'bg-ok-bg text-ok' : 'bg-sunk-2 text-faint'"
              >
                {{ member.mfaConfirmed ? $t('team.mfaOn') : $t('team.mfaPending') }}
              </span>
              <Button v-if="member.transferable" type="button" variant="outline" @click="transferring = member">{{ $t('team.transfer') }}</Button>
            </div>
          </section>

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
                <Button class="ml-auto" type="submit" form="team-transfer-form" :disabled="transferForm.processing">{{ $t('team.transferConfirm') }}</Button>
                <DialogClose as-child>
                  <Button variant="ghost" type="button">{{ $t('common.cancel') }}</Button>
                </DialogClose>
              </DialogFooter>
            </DialogContent>
          </Dialog>

          <section class="mt-6">
            <h2 class="m-0 text-small  font-semibold text-ink-2">{{ $t('team.permissions') }}</h2>
            <Table class="mt-4 [&_td]:px-3 [&_td:first-child]:pl-0 [&_th]:px-3 [&_th:first-child]:pl-0">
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
          </section>
        </div>
      </div>
    </Page>
  </AdminLayout>
</template>
