<script setup lang="ts">
import { computed } from 'vue'
import { Button } from '@/ui/button'
import { Dialog, DialogBody, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/ui/dialog'

const props = defineProps<{ open: boolean; duplicates: { filename: string; size: number; published: boolean }[] }>()
const emit = defineEmits<{ skip: []; replace: [] }>()
const published = computed(() => props.duplicates.filter((row) => row.published).length)

function megabytes(bytes: number) {
  return `${(bytes / 1_000_000).toFixed(1)} MB`
}
</script>

<template>
  <Dialog :open="open">
    <DialogContent hide-close>
      <DialogHeader>
        <DialogTitle>{{ $t('media.duplicatesFound', duplicates.length) }}</DialogTitle>
      </DialogHeader>
      <DialogBody>
        <div v-for="row in duplicates" :key="row.filename" class="flex gap-2 py-1 text-small">
          <span class="min-w-0 flex-1 truncate">{{ row.filename }}</span>
          <span class="tabular-nums text-ink-2">{{ megabytes(row.size) }}</span>
        </div>
        <p v-if="published > 0" class="mt-2 text-small text-ink-2">{{ $t('media.replacePublished', published) }}</p>
      </DialogBody>
      <DialogFooter>
        <Button class="ml-auto" type="button" @click="emit('replace')">{{ $t('media.replace') }}</Button>
        <Button variant="ghost" type="button" @click="emit('skip')">{{ $t('media.skipDuplicates') }}</Button>
      </DialogFooter>
    </DialogContent>
  </Dialog>
</template>
