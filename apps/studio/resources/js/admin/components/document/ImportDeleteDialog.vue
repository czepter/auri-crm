<script setup lang="ts">
import { ref, watch } from 'vue'
import { router } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import { toast } from 'vue-sonner'
import { AlertDialog, AlertDialogBody, AlertDialogCancel, AlertDialogContent, AlertDialogDescription, AlertDialogFooter, AlertDialogHeader, AlertDialogTitle } from '@/ui/alert-dialog'
import { Button } from '@/ui/button'

type Target = { url: string; kind: 'invoice' | 'quote' | 'creditNote'; number: string; hasFile: boolean; hasNotes?: boolean }

const target = defineModel<Target | null>({ required: true })
const { t } = useI18n()

// Outlives the model so the closing dialog keeps its words.
const shown = ref<Target | null>(null)
let opener: HTMLElement | null = null
let sent = false

watch(target, (value) => {
  if (!value) return
  shown.value = value
  sent = false
  // Sync: the menu that asked is still marked open, its item is about to go.
  opener = document.querySelector<HTMLElement>('[aria-haspopup="menu"][aria-expanded="true"]')
}, { flush: 'sync' })

const body = () => t(`${shown.value!.kind}Import.${shown.value!.hasNotes ? 'deleteBodyNotes' : shown.value!.hasFile ? 'deleteBody' : 'deleteBodyNoFile'}`)

function confirm() {
  if (sent) return
  sent = true
  const { url } = shown.value!
  target.value = null
  router.delete(url, { preserveScroll: true, onError: (errors) => toast.error(Object.values(errors)[0]) })
}
</script>

<template>
  <AlertDialog :open="target !== null" @update:open="(open) => open || (target = null)">
    <AlertDialogContent @close-auto-focus.prevent="opener?.focus()">
      <template v-if="shown">
        <AlertDialogHeader>
          <AlertDialogTitle>{{ $t(`${shown.kind}Import.deleteTitle`, { number: shown.number }) }}</AlertDialogTitle>
        </AlertDialogHeader>
        <AlertDialogBody>
          <AlertDialogDescription>{{ body() }}</AlertDialogDescription>
        </AlertDialogBody>
        <AlertDialogFooter>
          <Button type="button" tone="destructive" @click="confirm">{{ $t('common.delete') }}</Button>
          <AlertDialogCancel>{{ $t('common.cancel') }}</AlertDialogCancel>
        </AlertDialogFooter>
      </template>
    </AlertDialogContent>
  </AlertDialog>
</template>
