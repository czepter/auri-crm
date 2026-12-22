<script setup lang="ts">
import { useTemplateRef } from 'vue'
import { router } from '@inertiajs/vue3'
import { DropdownMenuCheckboxItem, DropdownMenuItemIndicator } from 'reka-ui'
import { ArrowDown, ArrowUp, Check, Ellipsis, Pencil, Trash2, Users } from 'lucide-vue-next'
import { Button } from '@/ui/button'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/ui/dropdown-menu'

const props = defineProps<{
  galleryId: string
  set: { id: string; name: string; access: 'internal' | 'guests' }
  index: number
  total: number
}>()

const emit = defineEmits<{
  edit: [opener: HTMLElement]
  move: [by: -1 | 1]
  remove: [opener: HTMLElement]
}>()

const trigger = useTemplateRef<InstanceType<typeof Button>>('trigger')
const opener = () => trigger.value?.$el as HTMLElement

function setGuests(guests: boolean) {
  router.patch(`/galerien/${props.galleryId}/sets/${props.set.id}`, { access: guests ? 'guests' : 'internal' }, { preserveScroll: true, preserveState: true })
}
</script>

<template>
  <DropdownMenu :modal="false">
    <DropdownMenuTrigger as-child>
      <Button
        ref="trigger"
        variant="ghost"
        size="icon"
        type="button"
        class="flex-none hover:bg-sunk-2 max-[640px]:size-11"
        :data-set-actions="set.id"
        :aria-label="$t('galleryRecord.setActions', { name: set.name })"
      >
        <Ellipsis />
      </Button>
    </DropdownMenuTrigger>
    <DropdownMenuContent align="start" class="w-[248px]">
      <DropdownMenuItem class="max-[640px]:min-h-11" @select="emit('edit', opener())"><Pencil class="size-4" />{{ $t('galleryRecord.editSet') }}</DropdownMenuItem>
      <DropdownMenuCheckboxItem
        class="flex w-full cursor-pointer items-center gap-2 rounded-[4px] px-2 py-2 text-body text-foreground outline-none select-none data-[highlighted]:bg-accent data-[highlighted]:text-accent-foreground max-[640px]:min-h-11"
        :model-value="set.access === 'guests'"
        @update:model-value="setGuests($event === true)"
      >
        <Users class="size-4" />{{ $t('galleryRecord.setGuests') }}
        <DropdownMenuItemIndicator class="ml-auto"><Check class="size-4" /></DropdownMenuItemIndicator>
      </DropdownMenuCheckboxItem>
      <DropdownMenuItem class="max-[640px]:min-h-11" :disabled="index === 0" @select="emit('move', -1)"><ArrowUp class="size-4" />{{ $t('galleryRecord.moveSetUp') }}</DropdownMenuItem>
      <DropdownMenuItem class="max-[640px]:min-h-11" :disabled="index === total - 1" @select="emit('move', 1)"><ArrowDown class="size-4" />{{ $t('galleryRecord.moveSetDown') }}</DropdownMenuItem>
      <!-- scale-ok: hairline -->
      <div role="separator" class="my-1 h-px bg-border" />
      <DropdownMenuItem
        class="text-destructive max-[640px]:min-h-11"
        :disabled="total === 1"
        :aria-describedby="total === 1 ? `last-set-${set.id}` : undefined"
        @select="emit('remove', opener())"
      >
        <Trash2 class="size-4" />{{ $t('galleryRecord.deleteSetAction') }}
      </DropdownMenuItem>
      <p v-if="total === 1" :id="`last-set-${set.id}`" class="m-0 px-2 pb-2 text-small text-ink-2">{{ $t('galleryRecord.lastSet') }}</p>
    </DropdownMenuContent>
  </DropdownMenu>
</template>
