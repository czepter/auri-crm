<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { toast } from 'vue-sonner'
import { router } from '@inertiajs/vue3'
import { Button } from '@/ui/button'
import { Dialog, DialogBody, DialogClose, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/ui/dialog'
import GalleryAssetPicker from '@/admin/components/gallery/GalleryAssetPicker.vue'
import type { SelectionState } from '@/admin/lib/gallerySelection'

const props = defineProps<{
  galleryId: string
  assets?: { id: string; src: string; filename: string; isCover: boolean }[]
}>()
const open = defineModel<boolean>('open', { required: true })

const { t } = useI18n()

const chosen = ref<string | null>(null)
const pictures = computed(() => (props.assets ?? []).map((asset) => ({ ...asset, src: `${asset.src}?w=400&fmt=jpeg` })))
const selection = computed({
  get: (): SelectionState => ({
    selected: new Set([chosen.value ?? props.assets?.find((asset) => asset.isCover)?.id ?? '']),
    anchor: null,
  }),
  set: (next: SelectionState) => (chosen.value = next.anchor),
})

watch(open, (isOpen) => {
  if (!isOpen) return
  chosen.value = null
  if (!props.assets?.length) router.reload({ only: ['assets'] })
})

function save() {
  router.patch(`/galerien/${props.galleryId}/titelbild`, { asset_id: chosen.value }, {
    preserveScroll: true,
    onSuccess: () => (open.value = false),
    onError: (bag) => toast.error(Object.values(bag)[0] ?? t('galleryRecord.actionFailed')),
  })
}
</script>

<template>
  <Dialog v-model:open="open">
    <DialogContent>
      <DialogHeader>
        <DialogTitle>{{ $t('galleryRecord.changeCover') }}</DialogTitle>
      </DialogHeader>

      <DialogBody>
        <GalleryAssetPicker v-model="selection" :assets="pictures" />
      </DialogBody>

      <DialogFooter>
        <Button type="button" :disabled="chosen === null" @click="save">{{ $t('common.save') }}</Button>
        <DialogClose as-child>
          <Button variant="ghost" type="button">{{ $t('common.cancel') }}</Button>
        </DialogClose>
      </DialogFooter>
    </DialogContent>
  </Dialog>
</template>
