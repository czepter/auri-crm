<script setup lang="ts">
import { DialogContent, DialogPortal, DialogRoot, DialogTitle } from 'reka-ui'
import { ChevronLeft, ChevronRight } from 'lucide-vue-next'
import { Button } from '@/ui/button'

const props = defineProps<{ src: string; filename: string }>()
const emit = defineEmits<{ close: []; prev: []; next: [] }>()

const control = 'justify-center text-body text-white hover:text-white focus-visible:outline-white! max-[640px]:h-11'
</script>

<template>
  <DialogRoot :open="true" @update:open="emit('close')">
    <DialogPortal>
      <DialogContent class="fixed inset-0 z-50 bg-[rgba(15,15,15,0.92)] outline-none" :aria-describedby="undefined">
        <!-- The listeners sit here because DialogContent attaches its own attributes twice, which pages two pictures per key. -->
        <div
          tabindex="-1"
          class="flex h-full flex-col outline-none"
          @click.self="emit('close')"
          @keydown.left.prevent="emit('prev')"
          @keydown.right.prevent="emit('next')"
        >
          <div class="flex items-center gap-4 px-6 py-4 max-[640px]:px-4">
            <DialogTitle class="m-0 min-w-0 flex-1 truncate text-small text-white">{{ props.filename }}</DialogTitle>
            <Button type="button" variant="ghost" :class="[control, 'min-w-11 px-2']" @click="emit('close')">
              {{ $t('common.close') }}
            </Button>
          </div>
          <img class="min-h-0 flex-1 object-contain px-6 max-[640px]:px-4" :src="`${props.src}?w=2400&fmt=jpeg`" alt="" />
          <div class="flex justify-center gap-4 p-4">
            <Button type="button" variant="ghost" size="icon" :class="[control, 'max-[640px]:w-11']" :aria-label="$t('gallery.previous')" @click="emit('prev')">
              <ChevronLeft />
            </Button>
            <Button type="button" variant="ghost" size="icon" :class="[control, 'max-[640px]:w-11']" :aria-label="$t('gallery.next')" @click="emit('next')">
              <ChevronRight />
            </Button>
          </div>
        </div>
      </DialogContent>
    </DialogPortal>
  </DialogRoot>
</template>
