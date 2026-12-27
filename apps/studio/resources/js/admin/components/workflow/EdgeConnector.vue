<script setup lang="ts">
import { computed, inject, ref } from 'vue'
import { Plus } from 'lucide-vue-next'
import { canEndAt, type BlockKind } from '@/lib/workflow/edit'
import type { EdgeName } from '@/lib/workflow/graph'
import { Button } from '@/ui/button'
import { DropdownMenu, DropdownMenuContent, DropdownMenuTrigger } from '@/ui/dropdown-menu'
import BlockMenuItems from './BlockMenuItems.vue'
import { editorKey } from './context'

const props = defineProps<{ parentId: string; edge: EdgeName }>()

const editor = inject(editorKey)!
const open = ref(false)
const allowEnd = computed(() => canEndAt(editor.graph.value, props.parentId, props.edge))

const pick = (kind: BlockKind) => {
  open.value = false
  editor.insert(props.parentId, props.edge, kind)
}
</script>

<template>
  <div class="flex h-12 flex-col items-center">
    <span class="w-px flex-1 bg-line-hover" aria-hidden="true" />
    <DropdownMenu v-if="!editor.locked.value" v-model:open="open">
      <DropdownMenuTrigger as-child>
        <Button variant="outline" size="icon" type="button" :aria-label="$t('workflowEditor.insert')" class="group size-6 shrink-0">
          <Plus class="opacity-0 group-hover:opacity-100 group-focus-visible:opacity-100 group-data-[state=open]:opacity-100" />
        </Button>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="center" class="max-h-80 w-64 overflow-y-auto">
        <BlockMenuItems :channels="editor.channels" :allow-end="allowEnd" @pick="pick" />
      </DropdownMenuContent>
    </DropdownMenu>
    <span class="w-px flex-1 bg-line-hover" aria-hidden="true" />
  </div>
</template>
