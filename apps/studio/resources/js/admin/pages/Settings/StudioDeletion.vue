<script setup lang="ts">
import { computed, ref } from 'vue'
import { Link, router, useForm, usePage } from '@inertiajs/vue3'
import AdminLayout from '@/admin/layouts/AdminLayout.vue'
import FormShell from '@/ui/page/FormShell.vue'
import SettingsNav from '@/admin/components/settings/SettingsNav.vue'
import { Alert, AlertDescription, AlertTitle } from '@/ui/alert'
import { Button } from '@/ui/button'
import { Dialog, DialogBody, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/ui/dialog'
import { Field } from '@/ui/field'
import { PinInput, PinInputGroup, PinInputSlot } from '@/ui/pin-input'
import { canSubmitDeletionCode, deletionSummarySentence, type StudioDeletionCounts } from '@/admin/lib/studioDeletion'

const props = defineProps<{
  studioName?: string | null
  codeSent: boolean
  graceDays: number
  counts: StudioDeletionCounts
}>()

const page = usePage()
const LENGTH = 6

const modalOpen = ref(true)
const requestingCode = ref(false)
const form = useForm({ code: '' })
const digits = ref<string[]>([])

const displayName = computed(() => props.studioName || page.props.brand || 'Studio')
const summaryText = computed(() => deletionSummarySentence(props.counts))
const canConfirm = computed(() => canSubmitDeletionCode(digits.value, form.processing))

function requestCode() {
  router.post('/einstellungen/studio-loeschen/code', {}, {
    preserveScroll: true,
    onStart: () => (requestingCode.value = true),
    onFinish: () => (requestingCode.value = false),
  })
}

function confirm() {
  if (!canConfirm.value) return
  form
    .transform(() => ({ code: digits.value.join('') }))
    .post('/einstellungen/studio-loeschen', {
      preserveScroll: true,
      onSuccess: () => {
        digits.value = []
        form.reset('code')
      },
    })
}

function cancelScheduled() {
  router.delete('/einstellungen/studio-loeschen', { preserveScroll: true })
}
</script>

<template>
  <AdminLayout active="einstellungen">
    <FormShell
      :kicker="$t('settings.backToAll')"
      kicker-href="/einstellungen"
      :title="$t('settings.navDeleteStudio')"
    >
      <template #nav><SettingsNav active="deletion" /></template>

      <section class="surface-card flex flex-col gap-4 rounded-[var(--r-lg)] p-6 max-[640px]:p-4">
        <Alert v-if="page.props.studioDeletion" variant="danger">
          <AlertTitle>{{ $t('settings.deletionOn', { date: page.props.studioDeletion }) }}</AlertTitle>
          <AlertDescription>{{ summaryText }}</AlertDescription>
        </Alert>

        <template v-else>
          <p class="text-body text-foreground">{{ summaryText }}</p>
          <p class="text-body text-muted-foreground">{{ $t('settings.deletionGrace', { days: graceDays }) }}</p>
        </template>

        <Alert variant="neutral">
          <AlertTitle>{{ $t('settings.deletionBackupTitle') }}</AlertTitle>
          <AlertDescription>
            <Link href="/einstellungen/export" class="text-foreground underline underline-offset-4">
              {{ $t('settings.deletionBackupAction') }}
            </Link>
          </AlertDescription>
        </Alert>

        <div class="flex flex-wrap items-center gap-2">
          <Button v-if="page.props.studioDeletion" variant="outline" type="button" @click="cancelScheduled">
            {{ $t('settings.deletionCancelScheduled') }}
          </Button>
          <Button v-else variant="default" tone="destructive" type="button" @click="modalOpen = true">
            {{ $t('settings.deletionOpenModal') }}
          </Button>
        </div>
      </section>
    </FormShell>

    <Dialog v-model:open="modalOpen">
      <DialogContent class="max-w-[520px]">
        <DialogHeader>
          <DialogTitle>{{ $t('settings.deletionModalTitle', { name: displayName }) }}</DialogTitle>
          <DialogDescription>
            {{ summaryText }} {{ $t('settings.deletionGrace', { days: graceDays }) }}
          </DialogDescription>
        </DialogHeader>

        <DialogBody class="flex flex-col gap-4">
          <Alert variant="neutral">
            <AlertTitle>{{ $t('settings.deletionBackupTitle') }}</AlertTitle>
            <AlertDescription>
              <Link href="/einstellungen/export" class="text-foreground underline underline-offset-4">
                {{ $t('settings.deletionBackupAction') }}
              </Link>
            </AlertDescription>
          </Alert>

          <Alert v-if="page.props.studioDeletion" variant="danger">
            <AlertTitle>{{ $t('settings.deletionOn', { date: page.props.studioDeletion }) }}</AlertTitle>
          </Alert>

          <form
            v-else-if="codeSent"
            id="studio-deletion-confirm-form"
            class="flex flex-col gap-4"
            @submit.prevent="confirm"
          >
            <div class="flex items-center justify-between gap-2">
              <span class="text-small text-muted-foreground" role="status">{{ $t('settings.deletionCodeSent') }}</span>
              <Button variant="ghost" size="sm" type="button" :disabled="requestingCode" @click="requestCode">
                {{ $t('settings.deletionNewCode') }}
              </Button>
            </div>

            <Field id="deletion-code" :label="$t('settings.deletionCode')" :error="form.errors.code">
              <PinInput v-model="digits" @complete="confirm">
                <PinInputGroup>
                  <PinInputSlot
                    v-for="index in LENGTH"
                    :key="index"
                    :id="index === 1 ? 'deletion-code' : undefined"
                    :index="index - 1"
                  />
                </PinInputGroup>
              </PinInput>
            </Field>
          </form>
        </DialogBody>

        <DialogFooter class="justify-end gap-2">
          <Button :as="Link" href="/einstellungen" variant="secondary">
            {{ $t('common.cancel') }}
          </Button>
          <Button v-if="page.props.studioDeletion" variant="default" type="button" @click="cancelScheduled">
            {{ $t('settings.deletionCancelScheduled') }}
          </Button>
          <Button
            v-else-if="!codeSent"
            variant="default"
            tone="destructive"
            type="button"
            :disabled="requestingCode"
            @click="requestCode"
          >
            {{ $t('settings.deletionRequest') }}
          </Button>
          <Button
            v-else
            variant="default"
            tone="destructive"
            type="submit"
            form="studio-deletion-confirm-form"
            :disabled="!canConfirm"
          >
            {{ $t('settings.deletionConfirm') }}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  </AdminLayout>
</template>
