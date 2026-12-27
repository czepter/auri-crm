<script setup lang="ts">
import { computed, inject, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { EllipsisVertical } from 'lucide-vue-next'
import { edgesOf, kindOf, targetOf, type BlockKind } from '@/lib/workflow/edit'
import type { WorkflowNode } from '@/lib/workflow/graph'
import { blockTitle, filterCount, summary } from '@/lib/workflow/summary'
import { Button } from '@/ui/button'
import Chip from '@/ui/page/Chip.vue'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/ui/dropdown-menu'
import BlockMenuItems from './BlockMenuItems.vue'
import { BLOCK_ICONS } from './blockIcons'
import { editorKey } from './context'
import PlaceholderText from './PlaceholderText.vue'

const props = defineProps<{ node: WorkflowNode }>()

const { t } = useI18n()
const editor = inject(editorKey)!

const title = computed(() => blockTitle(t, props.node))
const text = computed(() => summary(t, props.node, editor.graph.value))
const filters = computed(() => filterCount(props.node))
const errors = computed(() => editor.errorsOf(props.node.id))
const visited = computed(() => editor.visited.value.has(props.node.id))
const selected = computed(() => editor.selectedId.value === props.node.id)
const step = computed(() => editor.order.value.get(props.node.id) ?? 0)
const isTrigger = computed(() => props.node.type === 'trigger')
const allowEnd = computed(() => edgesOf(props.node).every((edge) => targetOf(props.node, edge) === undefined))

const menuOpen = ref(false)
const replacing = ref(false)
const expanded = ref(false)

const off = computed(() => props.node.type === 'action' && props.node.params.off === true)
const isMail = computed(() => props.node.type === 'action' && props.node.params.kind === 'message')

const onOpen = () => {
  if (editor.editable.value) editor.selectedId.value = props.node.id
  else expanded.value = !expanded.value
}

const onEdit = () => (isMail.value && editor.editable.value ? editor.openMail(props.node.id) : onOpen())

const onMenu = (open: boolean) => {
  menuOpen.value = open
  if (!open) replacing.value = false
}

const onReplace = (kind: BlockKind) => {
  menuOpen.value = false
  editor.replace(props.node.id, kind)
}
</script>

<template>
  <article
    tabindex="0"
    :data-node-id="node.id"
    :aria-label="$t('workflowEditor.step', { n: step, total: editor.order.value.size, title })"
    :aria-current="selected || undefined"
    :class="[
      'rounded-[var(--r)] p-4 outline-2 outline-offset-0',
      visited ? 'bg-ok-bg' : 'bg-background',
      off && 'opacity-60',
      editor.editable.value ? 'w-[340px] cursor-pointer' : 'w-full',
      errors.length ? 'outline outline-destructive' : selected ? 'outline outline-action' : 'outline-none',
    ]"
    @click="onOpen"
    @dblclick="isMail && onEdit()"
    @keydown.enter.self.prevent="onEdit"
  >
    <div class="flex items-center gap-2">
      <component :is="BLOCK_ICONS[kindOf(node)]" class="size-4 shrink-0 text-muted-foreground" aria-hidden="true" />
      <h3 class="m-0 min-w-0 flex-1 truncate text-body font-semibold">{{ title }}</h3>
      <Chip v-if="off">{{ $t('workflowEditor.stepOff') }}</Chip>
      <span v-if="errors.length" class="inline-flex size-4 shrink-0 items-center justify-center rounded-full bg-destructive text-small font-semibold text-destructive-foreground" aria-hidden="true">!</span>
      <DropdownMenu v-if="editor.editable.value && !editor.locked.value" :open="menuOpen" @update:open="onMenu">
        <DropdownMenuTrigger as-child>
          <Button variant="ghost" size="icon" type="button" :aria-label="$t('workflowEditor.cardMenu', { title })" @click.stop>
            <EllipsisVertical />
          </Button>
        </DropdownMenuTrigger>
        <DropdownMenuContent align="end" class="max-h-80 w-64 overflow-y-auto">
          <BlockMenuItems v-if="replacing" :channels="editor.channels" :allow-end="allowEnd" @pick="onReplace" />
          <template v-else>
            <DropdownMenuItem @select="onEdit">{{ $t('workflowEditor.edit') }}</DropdownMenuItem>
            <template v-if="!isTrigger">
              <DropdownMenuItem @select.prevent="replacing = true">{{ $t('workflowEditor.replace') }}</DropdownMenuItem>
              <DropdownMenuItem class="text-destructive" @select="editor.remove(node)">{{ $t('common.delete') }}</DropdownMenuItem>
            </template>
          </template>
        </DropdownMenuContent>
      </DropdownMenu>
    </div>
    <p v-if="text" :class="['m-0 mt-1 text-small text-muted-foreground', expanded ? 'break-words' : 'truncate']"><PlaceholderText :text="text" /></p>
    <Chip v-if="filters" class="mt-2">{{ $t('workflowEditor.filters', { n: filters }) }}</Chip>
    <ul v-if="errors.length" class="m-0 mt-2 list-none p-0">
      <li v-for="error in errors" :key="error.code + (error.field ?? '')" class="text-small text-destructive">{{ error.message }}</li>
    </ul>
  </article>
</template>
