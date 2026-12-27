<script setup lang="ts">
import { computed } from 'vue'
import { BLOCKS, type BlockGroup, type BlockKind } from '@/lib/workflow/edit'
import type { Channel } from '@/lib/workflow/registry'
import { DropdownMenuItem } from '@/ui/dropdown-menu'
import { BLOCK_ICONS } from './blockIcons'

const props = defineProps<{ channels: readonly Channel[]; allowEnd: boolean }>()
const emit = defineEmits<{ pick: [kind: BlockKind] }>()

const GROUPS: BlockGroup[] = ['contact', 'message', 'internal', 'wait', 'flow']

const groups = computed(() =>
  GROUPS.map((group) => ({
    group,
    blocks: BLOCKS.filter((b) => b.group === group && (b.kind !== 'end' || props.allowEnd)).map((b) => ({
      ...b,
      available: !b.channel || props.channels.includes(b.channel),
    })),
  })).filter((g) => g.blocks.length > 0),
)
</script>

<template>
  <div v-for="(g, i) in groups" :key="g.group" role="group" :aria-label="$t(`workflowEditor.groups.${g.group}`)" :class="i > 0 ? 'mt-1 border-t border-rule pt-1' : ''">
    <p class="m-0 px-2 py-1 text-small font-semibold text-faint" aria-hidden="true">{{ $t(`workflowEditor.groups.${g.group}`) }}</p>
    <DropdownMenuItem
      v-for="block in g.blocks"
      :key="block.kind"
      :aria-disabled="!block.available || undefined"
      :class="block.available ? '' : 'opacity-50'"
      @select="(event: Event) => (block.available ? emit('pick', block.kind) : event.preventDefault())"
    >
      <component :is="BLOCK_ICONS[block.kind]" class="size-4 shrink-0" aria-hidden="true" />
      <span class="min-w-0 flex-1">{{ $t(`workflowEditor.blocks.${block.kind}`) }}</span>
      <span v-if="!block.available" class="text-small text-faint">{{ $t('workflowEditor.notSetUp') }}</span>
    </DropdownMenuItem>
  </div>
</template>
