<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { router } from '@inertiajs/vue3'
import { Button } from '@/ui/button'
import { Checkbox } from '@/ui/checkbox'
import { CopyButton } from '@/ui/copy-button'
import { ArrowLeft } from 'lucide-vue-next'
import { Dialog, DialogBody, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/ui/dialog'
import { Field } from '@/ui/field'
import { Input } from '@/ui/input'
import { Label } from '@/ui/label'
import { Textarea } from '@/ui/textarea'
import GalleryQrDialog from '@/admin/components/gallery/GalleryQrDialog.vue'
import { errorLines, generatePassword, mailText, shareText } from '@/admin/lib/galleryShare'

const props = defineProps<{
  gallery: {
    id: string
    title: string | null
    slug: string
    url: string
    signinUrl: string | null
    guestImages: number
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
const mailing = computed(() => tab.value === 'mail' && !!props.recipient?.email && !props.gallery.mailBlocker)
const couple = computed(() => props.recipient?.name ?? t('galleryRecord.permission.client'))
const guestsSee = computed(() => {
  const shared = props.sets.filter((set) => set.access === 'guests')
  if (shared.length === 0) return t('galleryRecord.sharesNone')
  if (shared.length === props.sets.length && props.gallery.guestImages === props.total) {
    return t('galleryRecord.sharesAll', { count: props.total }, props.total)
  }

  const names = shared.map((set) => `„${set.name}“`).join(', ')

  return t('galleryRecord.sharesSets', { sets: names, count: props.gallery.guestImages }, props.gallery.guestImages)
})

const BUTTON = 'text-body max-[640px]:h-11'
const SHEET = 'max-[640px]:top-auto max-[640px]:bottom-0 max-[640px]:left-0 max-[640px]:w-full max-[640px]:max-w-none max-[640px]:translate-x-0 max-[640px]:translate-y-0 max-[640px]:overflow-y-auto max-[640px]:rounded-b-none max-[640px]:pb-[env(safe-area-inset-bottom)]'

const subject = ref('')
const message = ref('')
const includePassword = ref(true)
const processing = ref(false)
const errors = ref<string[]>([])

watch(open, (isOpen) => {
  if (!isOpen) return
  errors.value = []
  subject.value = props.gallery.title ?? ''
  message.value = props.gallery.mailMessage ?? mailText(props.recipient?.name ?? null)
  includePassword.value = true
})

// Passwort und Link gehen an Gäste, darum ohne den Namen des Paars.
const pasteText = computed(() => shareText({ name: null, url: props.gallery.url, password: props.gallery.viewPassword }))

function post(data: Record<string, string | boolean>) {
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
  post({ subject: subject.value, message: message.value, include_password: props.gallery.viewPassword !== null && includePassword.value })
}

function rotatePassword() {
  router.patch(`/galerien/${props.gallery.id}`, { view_password: generatePassword() }, { preserveScroll: true, only: ['gallery'] })
}
</script>

<template>
  <Dialog v-model:open="open">
    <DialogContent :class="SHEET" @close-auto-focus="emit('closeAutoFocus', $event)">
      <DialogHeader>
        <DialogTitle>{{ $t('galleryRecord.shareTitle') }}</DialogTitle>
      </DialogHeader>

      <DialogBody class="flex flex-col gap-4">
        <p v-if="notice" class="m-0 text-small text-destructive" role="alert">{{ $t(`galleryRecord.shareNotice.${notice}`) }}</p>
        <p v-for="line in errors" :key="line" class="text-small text-destructive" role="alert">{{ line }}</p>

        <template v-if="mailing && recipient">
          <Button type="button" variant="ghost" :class="BUTTON" class="self-start" @click="tab = 'link'">
            <ArrowLeft />{{ $t('common.back') }}
          </Button>
          <Field :label="$t('sendMail.recipient')" dense>
            <Input :model-value="`${recipient.name} <${recipient.email}>`" readonly />
          </Field>
          <Field v-slot="{ id }" :label="$t('sendMail.subject')" dense>
            <Input :id="id" v-model="subject" type="text" />
          </Field>
          <Field v-slot="{ id }" :label="$t('sendMail.message')" dense>
            <Textarea :id="id" v-model="message" rows="5" />
          </Field>
          <div v-if="gallery.viewPassword" class="flex items-center gap-2">
            <Checkbox id="send-password" v-model="includePassword" />
            <Label for="send-password">{{ $t('galleryRecord.passwordInMail') }}</Label>
          </div>
        </template>

        <template v-else>
          <section v-if="recipient?.email || gallery.signinUrl || gallery.mailBlocker" class="flex flex-col gap-2 rounded-lg border border-border p-4" aria-labelledby="share-couple">
            <h3 id="share-couple" class="m-0 text-body font-semibold">{{ couple }}</h3>
            <p class="m-0 text-body text-ink-2">{{ $t('galleryRecord.sharesAll', { count: total }, total) }}</p>
            <p v-if="gallery.signinUrl" class="m-0 text-body break-all select-all">{{ gallery.signinUrl }}</p>
            <div class="flex flex-wrap gap-2">
              <p v-if="gallery.mailBlocker" class="m-0 basis-full text-small text-destructive">{{ gallery.mailBlocker }}</p>
              <Button v-else-if="recipient?.email" type="button" :class="BUTTON" @click="tab = 'mail'">{{ $t('galleryRecord.writeMail') }}</Button>
              <CopyButton
                v-if="gallery.signinUrl"
                :value="gallery.signinUrl"
                :label="$t('galleryRecord.copyShort')"
                :class="BUTTON"
                :aria-label="`${$t('galleryRecord.copyShort')}: ${couple}`"
              />
            </div>
          </section>

          <section class="flex flex-col gap-2 rounded-lg border border-border p-4" aria-labelledby="share-guests">
            <h3 id="share-guests" class="m-0 text-body font-semibold">{{ $t('galleryRecord.guests') }}</h3>
            <p class="m-0 text-body text-ink-2">{{ guestsSee }}</p>
            <p class="m-0 text-body break-all select-all">{{ gallery.url }}</p>
            <div class="flex flex-wrap items-center gap-2">
              <CopyButton
                :value="gallery.url"
                :label="$t('galleryRecord.copyShort')"
                :class="BUTTON"
                :aria-label="`${$t('galleryRecord.copyShort')}: ${$t('galleryRecord.guests')}`"
              />
              <Button type="button" variant="secondary" :class="BUTTON" @click="showingQr = true">{{ $t('galleryRecord.qr') }}</Button>
            </div>
          </section>

          <section class="flex flex-col gap-2 rounded-lg border border-border p-4" aria-labelledby="share-password">
            <h3 id="share-password" class="m-0 text-body font-semibold">{{ $t('galleries.passwordField') }}</h3>
            <p class="m-0 text-body text-ink-2">{{ $t('galleryRecord.guestPassword') }}</p>
            <div class="flex flex-wrap items-center gap-2">
              <Input
                :model-value="gallery.viewPassword ?? ''"
                readonly
                aria-labelledby="share-password"
                class="min-w-0 flex-1 basis-48 text-body max-[640px]:h-11"
                @focus="($event.target as HTMLInputElement).select()"
              />
              <Button type="button" variant="secondary" :class="BUTTON" @click="rotatePassword">{{ $t('galleryRecord.generate') }}</Button>
              <CopyButton
                v-if="gallery.viewPassword"
                :value="gallery.viewPassword"
                :class="BUTTON"
                :aria-label="`${$t('gallery.copy')}: ${$t('galleries.passwordField')}`"
              />
            </div>
          </section>

          <section v-if="gallery.downloadPin" class="flex flex-col gap-2 rounded-lg border border-border p-4" aria-labelledby="share-pin">
            <h3 id="share-pin" class="m-0 text-body font-semibold">{{ $t('gallery.pinLabel') }}</h3>
            <div class="flex flex-wrap items-center gap-2">
              <Input
                :model-value="gallery.downloadPin"
                readonly
                aria-labelledby="share-pin"
                class="min-w-0 flex-1 basis-48 text-body max-[640px]:h-11"
                @focus="($event.target as HTMLInputElement).select()"
              />
              <CopyButton :value="gallery.downloadPin" :class="BUTTON" :aria-label="`${$t('gallery.copy')}: ${$t('gallery.pinLabel')}`" />
            </div>
          </section>

          <Field v-slot="{ id }" :label="$t('galleryRecord.pasteField')" dense>
            <Textarea :id="id" :model-value="pasteText" readonly rows="5" />
          </Field>
          <CopyButton :value="pasteText" :label="$t('galleryRecord.copyAll')" :class="BUTTON" class="self-start" :disabled="notice === 'empty'" />
        </template>
      </DialogBody>

      <DialogFooter v-if="mailing || publishable">
        <template v-if="mailing">
          <Button type="button" :class="BUTTON" :disabled="notice === 'empty'" :state="processing ? 'loading' : 'idle'" @click="sendMail">
            {{ publishable ? $t('galleryRecord.sendAndPublish') : $t('sendMail.submit') }}
          </Button>
          <Button v-if="publishable" type="button" variant="secondary" :class="BUTTON" :disabled="processing" @click="post({})">{{ $t('galleryRecord.publishSilently') }}</Button>
        </template>
        <Button v-else type="button" variant="secondary" :class="BUTTON" :disabled="processing" @click="post({})">{{ $t('galleryRecord.publish') }}</Button>
      </DialogFooter>
    </DialogContent>
  </Dialog>

  <GalleryQrDialog v-model:open="showingQr" :gallery="gallery" />
</template>
