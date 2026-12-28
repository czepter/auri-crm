<script setup lang="ts">
import { ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { router } from '@inertiajs/vue3'
import { toast } from 'vue-sonner'
import { Button } from '@/ui/button'
import { DatePicker } from '@/ui/date-picker'
import { Dialog, DialogBody, DialogClose, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/ui/dialog'
import { Label } from '@/ui/label'
import { decideExpiryOnBlur } from '@/admin/lib/galleryExpiry'
import { shortDate } from '@/admin/lib/dates'

const props = defineProps<{
  gallery: { id: string; title: string | null; expiresAt: string | null } | null
}>()

const open = defineModel<boolean>('open', { required: true })

const { t } = useI18n()
const customDate = ref('')
const processing = ref(false)
const error = ref<string | null>(null)

const PRESET_DAYS = [14, 30, 90] as const

watch(
  () => [open.value, props.gallery?.id],
  ([isOpen]) => {
    if (!isOpen) return
    customDate.value = props.gallery?.expiresAt ?? ''
    error.value = null
  },
)

function submit(payload: { days?: number; expires_at?: string }) {
  if (!props.gallery) return

  processing.value = true
  error.value = null
  router.post(`/galerien/${props.gallery.id}/verlaengern`, payload, {
    preserveScroll: true,
    onSuccess: () => {
      open.value = false
    },
    onError: (bag) => {
      error.value = Object.values(bag)[0] ?? t('galleryRecord.actionFailed')
      toast.error(error.value)
    },
    onFinish: () => {
      processing.value = false
    },
  })
}

function updateCustomDate(text: string) {
  const decision = decideExpiryOnBlur(text)
  if (decision.save && decision.value) customDate.value = decision.value
}
</script>

<template>
  <Dialog v-model:open="open">
    <DialogContent>
      <DialogHeader>
        <DialogTitle>{{ $t('galleries.extend.title') }}</DialogTitle>
      </DialogHeader>

      <DialogBody v-if="gallery" class="flex flex-col gap-4">
        <div class="text-body font-semibold text-foreground">
          {{ gallery.title ?? '—' }}
          <span v-if="gallery.expiresAt" class="block text-small font-normal text-ink-2">
            {{ $t('galleries.meta.onlineUntil', { date: shortDate(gallery.expiresAt) }) }}
          </span>
        </div>

        <div class="flex flex-wrap gap-2">
          <Button
            v-for="days in PRESET_DAYS"
            :key="days"
            type="button"
            :variant="days === 30 ? 'default' : 'secondary'"
            :disabled="processing"
            class="max-[640px]:h-11"
            @click="submit({ days })"
          >
            {{ $t('galleries.extend.days', { days }) }}
          </Button>
        </div>

        <form class="flex flex-col gap-2 border-t border-border pt-4" @submit.prevent="customDate && submit({ expires_at: customDate })">
          <Label for="extend-expiry-date">{{ $t('galleries.extend.customDate') }}</Label>
          <div class="flex flex-wrap items-center gap-2">
            <DatePicker id="extend-expiry-date" v-model="customDate" class="w-[160px]" @blur="updateCustomDate" />
            <Button type="submit" variant="secondary" :disabled="processing || !customDate" class="max-[640px]:h-11">
              {{ $t('galleries.extend.save') }}
            </Button>
          </div>
          <p v-if="error" class="m-0 text-small text-destructive" role="alert">{{ error }}</p>
        </form>
      </DialogBody>

      <DialogFooter>
        <DialogClose as-child>
          <Button variant="ghost" type="button">{{ $t('common.cancel') }}</Button>
        </DialogClose>
      </DialogFooter>
    </DialogContent>
  </Dialog>
</template>
