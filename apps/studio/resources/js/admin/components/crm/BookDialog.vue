<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import { router } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import { toast } from 'vue-sonner'
import { formatEuros } from '@/lib/money'
import { AlertDialog, AlertDialogBody, AlertDialogCancel, AlertDialogContent, AlertDialogDescription, AlertDialogFooter, AlertDialogHeader, AlertDialogTitle } from '@/ui/alert-dialog'
import { Button } from '@/ui/button'
import { Field } from '@/ui/field'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/ui/select'

const props = defineProps<{
  quotes: App.Crm.Screens.CaseHeaderData['openQuotes']
  /** The booking route, and what it takes besides the quote. */
  url: string
  data?: Record<string, string>
  /** What opened the dialog, to hand the focus back to. */
  opener: () => HTMLElement | null | undefined
}>()

const open = defineModel<boolean>('open', { required: true })

const { t } = useI18n()
const picked = ref('none')
const busy = ref(false)
watch(open, () => (picked.value = 'none'))

const only = computed(() => (props.quotes.length === 1 ? props.quotes[0] : null))
const chosen = computed(() => only.value ?? props.quotes.find((quote) => quote.id === picked.value))

function book(accept: boolean) {
  const quote = accept ? chosen.value : undefined
  const message = quote
    ? t('bookDialog.accepted', { number: quote.number })
    : t('bookDialog.stillOpen', { numbers: props.quotes.map((row) => row.number).join(', ') }, props.quotes.length)

  busy.value = true
  router.post(props.url, { ...props.data, ...(quote ? { quote: quote.id } : {}) }, {
    preserveScroll: true,
    onSuccess: () => {
      if (!quote) return void toast(message)

      toast(message, { duration: 10_000, action: { label: t('common.undo'), onClick: () => undo(quote) } })
    },
    onError: (errors) => void toast.error(Object.values(errors)[0]),
    onFinish: () => {
      busy.value = false
      open.value = false
    },
  })
}

function undo({ id, number }: App.Crm.Screens.CaseHeaderData['openQuotes'][number]) {
  router.delete(`/angebote/${id}/angenommen`, {
    preserveScroll: true,
    onSuccess: () => void toast(t('bookDialog.revoked', { number })),
    onError: (errors) => void toast.error(Object.values(errors)[0]),
  })
}

function focusSafe(event: Event) {
  const panel = event.target as HTMLElement
  // Reka focuses Cancel a tick after this event; go after it.
  void nextTick(() => nextTick(() => panel.querySelector<HTMLElement>('[data-book-only]')?.focus()))
}

function focusOpener(event: Event) {
  event.preventDefault()
  props.opener()?.focus()
}
</script>

<template>
  <AlertDialog :open="open && quotes.length > 0" @update:open="open = $event">
    <AlertDialogContent @open-auto-focus="focusSafe" @close-auto-focus="focusOpener">
      <AlertDialogHeader>
        <AlertDialogTitle>{{ $t('bookDialog.title') }}</AlertDialogTitle>
      </AlertDialogHeader>
      <AlertDialogBody>
        <Field v-if="!only" v-slot="{ id }" :label="$t('bookDialog.quote')">
          <Select v-model="picked">
            <SelectTrigger :id="id"><SelectValue /></SelectTrigger>
            <SelectContent>
              <SelectItem value="none">{{ $t('bookDialog.none') }}</SelectItem>
              <SelectItem v-for="quote in quotes" :key="quote.id" :value="quote.id">{{ quote.number }} ({{ formatEuros(quote.gross) }})</SelectItem>
            </SelectContent>
          </Select>
        </Field>
        <AlertDialogDescription>
          {{ only ? `${$t('bookDialog.isOpen', { number: only.number, amount: formatEuros(only.gross) })} ` : '' }}{{ $t('bookDialog.consequence') }}
        </AlertDialogDescription>
      </AlertDialogBody>
      <AlertDialogFooter class="flex-wrap gap-y-2">
        <Button data-book-only type="button" class="ml-0" :disabled="busy" @click="book(false)">{{ $t('bookDialog.bookOnly') }}</Button>
        <Button variant="secondary" type="button" class="ml-0" :disabled="busy || !chosen" @click="book(true)">{{ $t('bookDialog.bookAndAccept') }}</Button>
        <AlertDialogCancel :disabled="busy">{{ $t('common.cancel') }}</AlertDialogCancel>
      </AlertDialogFooter>
    </AlertDialogContent>
  </AlertDialog>
</template>
