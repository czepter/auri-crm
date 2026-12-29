<script setup lang="ts">
import { nextTick, onMounted, onUnmounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Button } from '@/ui/button'
import { Input } from '@/ui/input'
import { Label } from '@/ui/label'

const props = defineProps<{ galleryId: string }>()
const emit = defineEmits<{ close: [] }>()

const { t } = useI18n()
const email = ref('')
const sending = ref(false)
const sent = ref(false)
const error = ref<string | null>(null)
const root = ref<HTMLElement | null>(null)

function onKey(event: KeyboardEvent) {
  if (event.key === 'Escape') emit('close')
}

async function submit() {
  if (sending.value || email.value.trim() === '') return

  sending.value = true
  error.value = null

  try {
    const response = await fetch(`/galerien/${props.galleryId}/gast/email`, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        Accept: 'application/json',
        'X-CSRF-TOKEN': document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '',
      },
      body: JSON.stringify({ email: email.value.trim() }),
    })

    if (!response.ok) {
      error.value = t('gallery.emailConfirmFailed')
      return
    }

    sent.value = true
  } catch {
    error.value = t('gallery.emailConfirmFailed')
  } finally {
    sending.value = false
  }
}

onMounted(async () => {
  window.addEventListener('keydown', onKey)
  await nextTick()
  root.value?.querySelector<HTMLInputElement>('input')?.focus()
})

onUnmounted(() => window.removeEventListener('keydown', onKey))
</script>

<template>
  <div
    ref="root"
    data-tokens
    data-testid="email-confirm-sheet"
    role="dialog"
    aria-modal="true"
    aria-labelledby="email-sheet-title"
    class="fixed inset-0 z-60 flex items-end justify-center bg-[rgba(12,10,9,.7)] min-[761px]:items-center"
    @click.self="emit('close')"
  >
    <div class="w-full rounded-t-xl border border-border bg-background px-6 pt-6 pb-[calc(24px+env(safe-area-inset-bottom))] min-[761px]:max-w-[400px] min-[761px]:rounded-xl min-[761px]:pb-6">
      <h2 id="email-sheet-title" class="m-0 mb-4 text-body font-semibold text-foreground">{{ $t('gallery.emailConfirmTitle') }}</h2>

      <template v-if="sent">
        <p role="status" class="m-0 mb-6 text-body text-muted-foreground">{{ $t('gallery.emailConfirmSent') }}</p>
        <Button class="min-h-11 w-full justify-center" type="button" variant="portal-ghost" @click="emit('close')">
          {{ $t('common.close') }}
        </Button>
      </template>

      <form v-else class="flex flex-col gap-4" @submit.prevent="submit">
        <Label class="flex flex-col gap-2">
          <span class="text-small font-semibold text-foreground">{{ $t('gallery.emailLabel') }}</span>
          <Input
            v-model="email"
            data-testid="email-confirm-input"
            type="email"
            autocomplete="email"
            required
            :readonly="sending"
          />
        </Label>

        <p v-if="error" role="alert" class="m-0 text-small text-destructive">{{ error }}</p>

        <div class="flex flex-col gap-2">
          <Button class="min-h-11 w-full justify-center" type="submit" :disabled="sending || email.trim() === ''">
            {{ $t('gallery.emailConfirmSend') }}
          </Button>
          <Button class="min-h-11 w-full justify-center" type="button" variant="portal-ghost" @click="emit('close')">
            {{ $t('common.cancel') }}
          </Button>
        </div>
      </form>
    </div>
  </div>
</template>
