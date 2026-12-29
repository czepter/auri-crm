<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { router } from '@inertiajs/vue3'
import { Button } from '@/ui/button'
import { Checkbox } from '@/ui/checkbox'
import { CopyButton } from '@/ui/copy-button'
import { Field } from '@/ui/field'
import { Input } from '@/ui/input'
import { Label } from '@/ui/label'
import {
  SlideOver,
  SlideOverBody,
  SlideOverContent,
  SlideOverFooter,
  SlideOverHeader,
  SlideOverTitle,
} from '@/ui/slide-over'
import { Textarea } from '@/ui/textarea'
import GalleryQrDialog from '@/admin/components/gallery/GalleryQrDialog.vue'
import { shortDate } from '@/admin/lib/dates'
import { errorLines, generatePassword, mailText, shareText } from '@/admin/lib/galleryShare'

const props = defineProps<{
  gallery: {
    id: string
    title: string | null
    slug: string
    url: string
    signinUrl: string | null
    guestImages: number
    hasCover?: boolean
    expiresAt?: string | null
    downloadRule?: 'open' | 'after_payment' | 'off'
    downloadBlockedByPayment?: boolean
    albumLimit?: number | null
    albumDeadlineOn?: string | null
    albumReminderAfterDays?: number | null
    viewPassword: string | null
    downloadPin: string | null
    mailMessage?: string | null
    mailBlocker?: string | null
  }
  sets: { name: string; access: 'internal' | 'guests' }[]
  total: number
  recipient: { name: string; email: string } | null
  publishable: boolean
  notice: 'empty' | 'draft' | 'withdrawn' | 'expired' | null
}>()

const open = defineModel<boolean>('open', { required: true })
const tab = defineModel<'mail' | 'link'>('tab', { required: true })
const emit = defineEmits<{ closeAutoFocus: [event: Event] }>()

const { t } = useI18n()
const showingQr = ref(false)
const canSendMail = computed(() => !!props.recipient?.email && !props.gallery.mailBlocker)
const mailing = computed(() => tab.value === 'mail' && canSendMail.value)
const hasAlbum = computed(() => (props.gallery.albumLimit ?? 0) > 0)

const BUTTON = 'text-body max-[640px]:h-11'

const subject = ref('')
const message = ref('')
const includePassword = ref(true)
const remindAfter7Days = ref(true)
const processing = ref(false)
const errors = ref<string[]>([])

watch(open, (isOpen) => {
  if (!isOpen) return
  errors.value = []
  subject.value = props.gallery.title ?? ''
  message.value = props.gallery.mailMessage ?? mailText(props.recipient?.name ?? null)
  includePassword.value = true
  remindAfter7Days.value = props.gallery.albumReminderAfterDays != null
    ? props.gallery.albumReminderAfterDays > 0
    : props.publishable && hasAlbum.value
})

const title = computed(() =>
  props.recipient?.name
    ? t('galleryRecord.sendSlideTitle', { name: props.recipient.name })
    : t('galleryRecord.sendSlideFallback'),
)

const invoiceReadiness = computed(() => {
  if (props.gallery.downloadRule === 'off') return t('galleryRecord.sendReadinessDownloadOff')
  if (props.gallery.downloadRule === 'after_payment') {
    return props.gallery.downloadBlockedByPayment
      ? t('galleryRecord.sendReadinessInvoiceOpen')
      : t('galleryRecord.sendReadinessInvoicePaid')
  }

  return t('galleryRecord.sendReadinessDownloadOpen')
})

const copyUrl = computed(() => props.gallery.signinUrl ?? props.gallery.url)
const pasteText = computed(() => shareText({ name: null, url: props.gallery.url, password: props.gallery.viewPassword }))

function post(data: Record<string, string | boolean | number | null>) {
  router.post(`/galerien/${props.gallery.id}/veroeffentlichen`, data, {
    preserveScroll: true,
    onStart: () => {
      processing.value = true
      errors.value = []
    },
    onError: (bag) => (errors.value = errorLines(bag)),
    onFinish: () => (processing.value = false),
    onSuccess: () => (open.value = false),
  })
}

function sendMail() {
  const payload: Record<string, string | boolean | number | null> = {
    subject: subject.value,
    message: message.value,
    include_password: props.gallery.viewPassword !== null && includePassword.value,
  }

  if (hasAlbum.value) {
    payload.album_reminder_after_days = remindAfter7Days.value ? 7 : null
  }

  post(payload)
}

function rotatePassword() {
  router.patch(`/galerien/${props.gallery.id}`, { view_password: generatePassword() }, { preserveScroll: true, only: ['gallery'] })
}
</script>

<template>
  <SlideOver v-model:open="open">
    <SlideOverContent width="md" :aria-label="title" @close-auto-focus="emit('closeAutoFocus', $event)">
      <SlideOverHeader>
        <SlideOverTitle>{{ title }}</SlideOverTitle>
      </SlideOverHeader>

      <SlideOverBody class="flex flex-col gap-6">
        <p v-if="notice === 'empty'" class="m-0 text-small text-destructive" role="alert">
          {{ $t('galleryRecord.shareNotice.empty') }}
        </p>
        <p v-for="line in errors" :key="line" class="m-0 text-small text-destructive" role="alert">{{ line }}</p>

        <!-- Readiness check (Board 54) -->
        <dl class="m-0 grid grid-cols-[96px_minmax(0,1fr)] gap-x-4 gap-y-2 text-body">
          <dt class="text-ink-2">{{ $t('galleryRecord.images') }}</dt>
          <dd class="m-0 text-foreground">
            {{ total > 0 ? $t('galleryRecord.sendReadinessImages', { count: total }) : $t('galleryRecord.sendReadinessNoImages') }}
          </dd>
          <dt class="text-ink-2">{{ $t('galleryRecord.cover') }}</dt>
          <dd class="m-0 text-foreground">
            {{ $t(gallery.hasCover ? 'galleryRecord.sendReadinessCoverChosen' : 'galleryRecord.sendReadinessCoverMissing') }}
          </dd>
          <dt class="text-ink-2">{{ $t('galleryRecord.invoice') }}</dt>
          <dd class="m-0 text-foreground">{{ invoiceReadiness }}</dd>
          <dt class="text-ink-2">{{ $t('galleryRecord.onlineUntilField') }}</dt>
          <dd class="m-0 text-foreground">
            {{ gallery.expiresAt ? shortDate(gallery.expiresAt) : $t('galleryRecord.sendReadinessNoExpiry') }}
          </dd>
        </dl>

        <template v-if="mailing && recipient">
          <Field v-slot="{ id }" :label="$t('galleryRecord.sendRecipientLabel')" dense>
            <Input :id="id" :model-value="`${recipient.name} <${recipient.email}>`" readonly />
          </Field>

          <Field v-slot="{ id }" :label="$t('galleryRecord.sendMessageLabel')" dense>
            <Textarea :id="id" v-model="message" rows="7" />
          </Field>

          <div class="flex flex-col gap-2">
            <div v-if="gallery.viewPassword" class="flex items-center gap-2">
              <Checkbox id="send-password" v-model="includePassword" />
              <Label variant="inline" for="send-password">{{ $t('galleryRecord.sendPasswordCheckbox') }}</Label>
            </div>

            <div v-if="hasAlbum" class="flex items-center gap-2">
              <Checkbox id="send-album-reminder" v-model="remindAfter7Days" />
              <Label variant="inline" for="send-album-reminder">{{ $t('galleryRecord.sendReminderCheckbox') }}</Label>
            </div>
          </div>
        </template>

        <template v-else>
          <p v-if="gallery.mailBlocker" class="m-0 text-small text-destructive">{{ gallery.mailBlocker }}</p>

          <div class="flex flex-col gap-2">
            <Label>{{ $t('galleryRecord.guests') }}</Label>
            <p class="m-0 text-body break-all select-all text-foreground">{{ gallery.url }}</p>
            <div class="flex flex-wrap items-center gap-2">
              <CopyButton :value="gallery.url" :label="$t('galleryRecord.copyShort')" :class="BUTTON" />
              <Button type="button" variant="secondary" :class="BUTTON" @click="showingQr = true">{{ $t('galleryRecord.qr') }}</Button>
            </div>
          </div>

          <div class="flex flex-col gap-2">
            <Label>{{ $t('galleries.passwordField') }}</Label>
            <div class="flex flex-wrap items-center gap-2">
              <Input
                :model-value="gallery.viewPassword ?? ''"
                readonly
                class="min-w-0 flex-1 basis-48 text-body max-[640px]:h-11"
                @focus="($event.target as HTMLInputElement).select()"
              />
              <Button type="button" variant="secondary" :class="BUTTON" @click="rotatePassword">{{ $t('galleryRecord.generate') }}</Button>
              <CopyButton v-if="gallery.viewPassword" :value="gallery.viewPassword" :class="BUTTON" />
            </div>
          </div>

          <Field v-slot="{ id }" :label="$t('galleryRecord.pasteField')" dense>
            <Textarea :id="id" :model-value="pasteText" readonly rows="5" />
          </Field>
        </template>
      </SlideOverBody>

      <SlideOverFooter>
        <CopyButton
          :value="copyUrl"
          :label="$t('galleryRecord.copyShort')"
          variant="secondary"
          :class="BUTTON"
          :disabled="notice === 'empty'"
        />
        <Button
          v-if="mailing"
          type="button"
          :class="BUTTON"
          :disabled="notice === 'empty'"
          :state="processing ? 'loading' : 'idle'"
          @click="sendMail"
        >
          {{ publishable ? $t('galleryRecord.sendAndPublishLabel') : $t('galleryRecord.sendOnlyLabel') }}
        </Button>
        <Button
          v-else-if="publishable"
          type="button"
          :class="BUTTON"
          :disabled="notice === 'empty' || processing"
          @click="post({})"
        >
          {{ $t('galleryRecord.publish') }}
        </Button>
      </SlideOverFooter>
    </SlideOverContent>
  </SlideOver>

  <GalleryQrDialog v-model:open="showingQr" :gallery="gallery" />
</template>
