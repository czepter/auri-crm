<script setup lang="ts">
import { Image, Upload } from 'lucide-vue-next'
import { Button } from '@/ui/button'

defineProps<{ setName: string; disabled?: boolean; secondary?: boolean }>()
const emit = defineEmits<{ pick: [] }>()
</script>

<template>
  <div class="grid justify-items-center gap-2 rounded-xl border border-dashed border-input px-6 py-12 text-center max-[640px]:px-4 max-[640px]:py-8">
    <Image aria-hidden="true" class="size-10 text-ink-2" />
    <h2 class="m-0 text-title font-semibold">{{ $t('galleryRecord.emptyTitle') }}</h2>
    <p class="m-0 mb-4 max-w-[44ch] text-body text-ink-2">{{ $t('galleryRecord.emptyBody', { set: setName }) }}</p>
    <Button type="button" :variant="secondary ? 'secondary' : 'default'" class="text-body max-[640px]:h-11" :disabled="disabled" @click="emit('pick')">
      <Upload aria-hidden="true" />
      {{ $t('galleryRecord.emptyAction') }}
    </Button>
  </div>
</template>
