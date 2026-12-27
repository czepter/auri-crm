<script setup lang="ts">
import { Download, FolderInput, Image, Trash2, X } from 'lucide-vue-next'
import { Button } from '@/ui/button'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/ui/dropdown-menu'

defineProps<{ count: number; sets: { id: string; name: string }[]; downloadHref: string | null }>()
const emit = defineEmits<{ move: [setId: string]; cover: []; remove: [opener: HTMLElement]; clear: [] }>()

const ACTION = 'px-3 text-body text-foreground hover:bg-sunk max-[640px]:size-11 max-[640px]:justify-center max-[640px]:px-0'
</script>

<template>
  <div
    role="toolbar"
    :aria-label="$t('galleryRecord.selection')"
    class="pointer-events-auto flex items-center gap-1 rounded-xl border border-input bg-background p-2 max-[640px]:w-full max-[640px]:justify-between"
  >
    <b aria-live="polite" class="px-3 text-body font-semibold whitespace-nowrap max-[640px]:px-1">{{ $t('galleryRecord.selected', count) }}</b>
    <DropdownMenu v-if="sets.length > 1" :modal="false">
      <DropdownMenuTrigger as-child>
        <Button variant="ghost" type="button" :class="ACTION" :aria-label="$t('galleryRecord.moveToSet')">
          <FolderInput aria-hidden="true" />
          <span class="max-[640px]:hidden">{{ $t('galleryRecord.moveToSet') }}</span>
        </Button>
      </DropdownMenuTrigger>
      <DropdownMenuContent side="top">
        <DropdownMenuItem v-for="set in sets" :key="set.id" @select="emit('move', set.id)">{{ set.name }}</DropdownMenuItem>
      </DropdownMenuContent>
    </DropdownMenu>
    <template v-if="downloadHref !== null">
      <Button variant="ghost" type="button" :class="ACTION" :aria-label="$t('galleryRecord.asCover')" @click="emit('cover')">
        <Image aria-hidden="true" />
        <span class="max-[640px]:hidden">{{ $t('galleryRecord.asCover') }}</span>
      </Button>
      <Button as-child variant="ghost" :class="ACTION">
        <a :href="downloadHref" :aria-label="$t('gallery.download')">
          <Download aria-hidden="true" />
          <span class="max-[640px]:hidden">{{ $t('gallery.download') }}</span>
        </a>
      </Button>
    </template>
    <Button variant="ghost" type="button" :class="ACTION" :aria-label="$t('common.delete')" @click="emit('remove', $event.currentTarget as HTMLElement)">
      <Trash2 aria-hidden="true" />
      <span class="max-[640px]:hidden">{{ $t('common.delete') }}</span>
    </Button>
    <Button variant="ghost" size="icon" type="button" class="text-foreground hover:bg-sunk max-[640px]:size-11" :aria-label="$t('galleryRecord.clearSelection')" @click="emit('clear')">
      <X aria-hidden="true" />
    </Button>
  </div>
</template>
