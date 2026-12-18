<script setup lang="ts">
import { CopyButton } from '@/ui/copy-button'

// AURIC-60: the studio alone sets these, so the couple only read and copy them.
defineProps<{
  gates: { viewPassword: string | null; downloadPin: string | null }
  messaging: boolean
}>()

const ROWS = [
  { on: 'viewPassword', label: 'gallery.gateView', hint: 'portal.galleryGateViewHint' },
  { on: 'downloadPin', label: 'gallery.gateDownload', hint: 'portal.galleryGateDownloadHint' },
] as const
</script>

<template>
  <div v-for="row in ROWS" :key="row.on" class="border-b border-border py-4">
    <div class="flex items-center gap-4">
      <b class="flex-1 text-small font-semibold text-foreground">{{ $t(row.label) }}</b>
      <template v-if="gates[row.on]">
        <span class="text-small text-muted-foreground">••••••••</span>
        <CopyButton :value="gates[row.on]!" variant="ghost" />
      </template>
      <span v-else class="text-small text-muted-foreground">{{ $t('gallery.gateOff') }}</span>
    </div>
    <i18n-t :keypath="row.hint" tag="p" scope="global" class="mt-2 text-small text-muted-foreground">
      <template #write>
        <a class="text-foreground underline" :href="messaging ? '/nachrichten' : '/#kontakt'">{{ $t('portal.galleryGateWrite') }}</a>
      </template>
    </i18n-t>
  </div>
</template>
