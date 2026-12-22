<script setup lang="ts">
import { computed, nextTick, ref, useTemplateRef } from 'vue'
import { Link, router, useForm } from '@inertiajs/vue3'
import { GripVertical, Plus, Users } from 'lucide-vue-next'
import { Button } from '@/ui/button'
import { Field } from '@/ui/field'
import { Input } from '@/ui/input'
import { Textarea } from '@/ui/textarea'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/ui/select'
import { Dialog, DialogBody, DialogClose, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/ui/dialog'
import {
  AlertDialog,
  AlertDialogBody,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
} from '@/ui/alert-dialog'
import GallerySetMenu from '@/admin/components/gallery/GallerySetMenu.vue'
import { moveRow } from '@/admin/lib/rows'

const props = defineProps<{
  nav: App.Gallery.Data.GalleryNavData
  area: string
  activeSetId: string | null
  galleryId: string
}>()

const emit = defineEmits<{ changeCover: [] }>()

const base = computed(() => `/galerien/${props.galleryId}/sets`)
const bilder = computed(() => props.nav.tabs.find((tab) => tab.key === 'bilder'))
const sets = computed(() => bilder.value?.children.filter((child) => child.reorderable) ?? [])
const areas = computed(() => props.nav.tabs.filter((tab) => tab.key !== 'bilder'))
const total = computed(() => sets.value.reduce((sum, set) => sum + (set.count ?? 0), 0))
const bilderCurrent = computed(() => props.area === 'bilder' && (props.activeSetId === null || sets.value.length === 1))
const open = (key: string) => props.area === 'bilder' && !bilderCurrent.value && key === props.activeSetId
const AREA = 'flex h-10 flex-none items-center justify-between gap-2 rounded-lg px-3 text-body text-foreground no-underline hover:bg-sunk max-[640px]:h-11'

type SetRow = (typeof sets.value)[number]

const editorOpen = ref(false)
const editing = ref<SetRow | null>(null)
const nameInput = useTemplateRef<InstanceType<typeof Input>>('nameInput')
const addButton = useTemplateRef<InstanceType<typeof Button>>('addButton')
const form = useForm({ name: '', description: '' })
const DESCRIPTION_MAX = 500
// Zeichen wie Laravels max (mb_strlen), nicht UTF-16-Einheiten wie .length.
const descriptionLength = computed(() => Array.from(form.description).length)
const descriptionTooLong = computed(() => descriptionLength.value > DESCRIPTION_MAX)
let opener: HTMLElement | null = null
let returnTo: string | null = null

// Ein neues oder gelöschtes Set hat keinen Auslöser mehr, der noch da ist:
// dann die Zeile des Sets, das übrig bleibt. Versteckte Menüs nehmen keinen Fokus.
function focusBack() {
  nextTick(() => {
    const rows = returnTo === null ? [] : [...document.querySelectorAll<HTMLElement>(`[data-set-actions="${returnTo}"]`)]
    for (const target of [...rows, opener, addButton.value?.$el as HTMLElement | undefined]) {
      if (!target?.isConnected) continue
      target.focus()
      if (document.activeElement === target) return
    }
  })
}

function openEditor(set: SetRow | null, from: HTMLElement) {
  editing.value = set
  opener = from
  returnTo = null
  form.name = set?.label ?? ''
  form.description = set?.description ?? ''
  form.clearErrors()
  editorOpen.value = true
}

function focusName(event: Event) {
  event.preventDefault()
  const input = (nameInput.value?.$el as HTMLInputElement | undefined)
  input?.focus()
  input?.select()
}

function save() {
  const options = {
    preserveScroll: true,
    preserveState: true,
    onSuccess: () => {
      returnTo = editing.value === null ? (sets.value.find((set) => set.label === form.name)?.key ?? null) : null
      editorOpen.value = false
    },
  }

  if (editing.value === null) form.post(base.value, options)
  else form.patch(`${base.value}/${editing.value.key}`, options)
}

function move(index: number, by: -1 | 1) {
  router.patch(`${base.value}/reihenfolge`, { order: moveRow(sets.value.map((set) => set.key), index, index + by) }, { preserveScroll: true, preserveState: true })
}

const dragging = ref<string | null>(null)

function dragStart(event: DragEvent, key: string) {
  dragging.value = key
  const row = (event.currentTarget as HTMLElement).closest('li')
  if (event.dataTransfer) {
    event.dataTransfer.effectAllowed = 'move'
    if (row) event.dataTransfer.setDragImage(row, 12, 12)
  }
}

function drop(key: string) {
  const keys = sets.value.map((set) => set.key)
  const from = dragging.value === null ? -1 : keys.indexOf(dragging.value)

  dragging.value = null
  if (from === -1 || keys[from] === key) return

  router.patch(`${base.value}/reihenfolge`, { order: moveRow(keys, from, keys.indexOf(key)) }, { preserveScroll: true, preserveState: true })
}

const removeOpen = ref(false)
const removing = ref<SetRow | null>(null)
const target = ref('')
const others = computed(() => sets.value.filter((set) => set.key !== removing.value?.key))
const deleting = ref(false)

function openRemove(set: SetRow, from: HTMLElement) {
  removing.value = set
  opener = from
  returnTo = null
  target.value = sets.value.find((other) => other.key !== set.key)?.key ?? ''
  removeOpen.value = true
}

// Auch ein leeres Set nennt ein Ziel: ohne eines fielen Bilder still aus
// dem Entwurf, und der Server nimmt keins ohne an.
function remove() {
  if (removing.value === null) return

  const gone = removing.value.key
  deleting.value = true
  router.delete(`${base.value}/${gone}`, {
    data: { target_set_id: target.value },
    preserveScroll: true,
    preserveState: true,
    onSuccess: () => {
      returnTo = target.value
      removeOpen.value = false
      if (props.activeSetId === gone) router.visit(`/galerien/${props.galleryId}/bilder/${target.value}`, { preserveScroll: true })
    },
    onFinish: () => (deleting.value = false),
  })
}

function run(payload: { action: 'edit' | 'remove'; setId: string; opener: HTMLElement } | { action: 'move'; setId: string; by: -1 | 1 }) {
  const index = sets.value.findIndex((set) => set.key === payload.setId)
  if (index === -1) return

  if (payload.action === 'move') move(index, payload.by)
  else if (payload.action === 'edit') openEditor(sets.value[index], payload.opener)
  else openRemove(sets.value[index], payload.opener)
}

const add = (from: HTMLElement) => openEditor(null, from)

defineExpose({ run, add })
</script>

<template>
  <div class="w-80 flex-none overflow-y-auto border-r border-border p-6 max-[640px]:w-full max-[640px]:overflow-visible max-[640px]:border-r-0 max-[640px]:border-b max-[640px]:px-4 max-[640px]:py-2">
    <div class="relative mb-4 grid aspect-3/2 place-items-center overflow-hidden rounded-lg bg-sunk max-[640px]:hidden">
      <template v-if="nav.cover">
        <img class="size-full object-cover" :src="`${nav.cover}?w=400&fmt=jpeg`" alt="" />
        <Button type="button" variant="outline" class="absolute bottom-2 left-2" @click="emit('changeCover')">{{ $t('galleryRecord.changeCover') }}</Button>
      </template>
      <span v-else class="text-body text-ink-2">{{ $t('galleryRecord.noCover') }}</span>
    </div>

    <nav class="flex flex-col gap-1 max-[640px]:flex-row max-[640px]:overflow-x-auto max-[640px]:p-1" :aria-label="$t('galleries.title')">
      <Link
        v-if="bilder"
        :class="[AREA, bilderCurrent && 'bg-sunk font-semibold', area === 'bilder' && 'max-[640px]:bg-sunk max-[640px]:font-semibold']"
        :href="bilder.href"
        :aria-current="bilderCurrent ? 'page' : undefined"
      >
        {{ $t(bilder.label) }}
        <span class="tabular-nums text-ink-2">{{ total }}</span>
      </Link>

      <div class="mb-2 ml-4 flex flex-col gap-1 border-l border-border pl-2 max-[640px]:hidden">
        <ul class="m-0 flex list-none flex-col p-0">
          <li
            v-for="(set, index) in sets"
            :key="set.key"
            class="group relative flex items-center rounded-lg hover:bg-sunk"
            :class="[open(set.key) && 'bg-sunk font-semibold', dragging === set.key && 'opacity-50']"
            @dragover.prevent
            @drop="drop(set.key)"
          >
            <!-- Nur die Maus zieht hier; die Tastatur nimmt „Nach oben“ und
                 „Nach unten“ im Menü, also ist der Griff kein Tabstopp. -->
            <span
              class="absolute inset-y-0 -left-6 flex w-6 cursor-grab items-center justify-center text-ink-2 opacity-0 group-hover:opacity-100 active:cursor-grabbing"
              draggable="true"
              aria-hidden="true"
              @dragstart="dragStart($event, set.key)"
              @dragend="dragging = null"
            >
              <GripVertical class="size-4" />
            </span>

            <Link
              class="flex h-10 min-w-0 flex-1 items-center gap-2 rounded-lg px-2 text-body text-foreground no-underline"
              :href="set.href"
              :title="set.label"
              :aria-current="open(set.key) ? 'true' : undefined"
            >
              <span class="truncate">{{ set.label }}</span>
              <span v-if="set.tag" class="flex-none text-ink-2" role="img" :aria-label="$t('galleryRecord.setGuestsOn')" :title="$t('galleryRecord.setGuestsOn')">
                <Users class="size-4" />
              </span>
              <span class="ml-auto flex-none font-normal tabular-nums text-ink-2">{{ set.count ?? 0 }}</span>
            </Link>

            <GallerySetMenu
              :gallery-id="galleryId"
              :set="{ id: set.key, name: set.label, access: set.tag ? 'guests' : 'internal' }"
              :index="index"
              :total="sets.length"
              @edit="openEditor(set, $event)"
              @move="move(index, $event)"
              @remove="openRemove(set, $event)"
            />
          </li>
        </ul>
        <Button ref="addButton" variant="ghost" type="button" class="self-start px-2 text-body" @click="add($event.currentTarget as HTMLElement)">
          <Plus />{{ $t('galleryRecord.addSet') }}
        </Button>
      </div>

      <Link
        v-for="tab in areas"
        :key="tab.key"
        :class="[AREA, tab.key === area && 'bg-sunk font-semibold']"
        :href="tab.href"
        :aria-current="tab.key === area ? 'page' : undefined"
      >
        {{ $t(tab.label) }}
      </Link>
    </nav>
  </div>

  <Dialog v-model:open="editorOpen">
    <DialogContent @open-auto-focus="focusName" @close-auto-focus.prevent="focusBack">
      <form class="contents" novalidate @submit.prevent="save">
        <DialogHeader>
          <DialogTitle>{{ editing ? $t('galleryRecord.editSet') : $t('galleryRecord.newSet') }}</DialogTitle>
        </DialogHeader>
        <DialogBody class="flex flex-col gap-4">
          <Field v-slot="{ id }" :label="$t('galleryRecord.setName')" :error="form.errors.name">
            <Input
              :id="id"
              ref="nameInput"
              v-model="form.name"
              type="text"
              maxlength="80"
              autocomplete="off"
              :aria-invalid="form.errors.name ? true : undefined"
              :aria-describedby="form.errors.name ? `${id}-error` : undefined"
            />
          </Field>
          <Field
            v-slot="{ id }"
            :label="$t('galleryRecord.setDescription')"
            :error="form.errors.description || (descriptionTooLong ? $t('galleryRecord.setDescriptionTooLong') : undefined)"
          >
            <Textarea
              :id="id"
              v-model="form.description"
              rows="4"
              :aria-invalid="descriptionTooLong || form.errors.description ? true : undefined"
              :aria-describedby="`${id}-hint ${id}-error`"
            />
            <div class="flex justify-between gap-4 text-small text-faint">
              <span :id="`${id}-hint`">{{ $t('galleryRecord.setDescriptionHint') }}</span>
              <span class="tabular-nums" :class="descriptionTooLong && 'text-destructive'">{{ descriptionLength }}/{{ DESCRIPTION_MAX }}</span>
            </div>
          </Field>
        </DialogBody>
        <DialogFooter>
          <Button type="submit" :disabled="form.processing || descriptionTooLong">{{ $t('common.save') }}</Button>
          <DialogClose as-child>
            <Button variant="ghost" type="button">{{ $t('common.cancel') }}</Button>
          </DialogClose>
        </DialogFooter>
      </form>
    </DialogContent>
  </Dialog>

  <AlertDialog v-model:open="removeOpen">
    <AlertDialogContent @close-auto-focus.prevent="focusBack">
      <AlertDialogHeader>
        <AlertDialogTitle>
          {{ $t('galleryRecord.removeSet', { name: removing?.label ?? '' }) }}
        </AlertDialogTitle>
      </AlertDialogHeader>

      <AlertDialogBody v-if="removing?.count">
        <Field v-slot="{ id }" :label="$t('galleryRecord.removeSetTarget', removing.count)" :hint="$t('galleryRecord.removeSetMoves', removing.count)">
          <Select v-model="target">
            <SelectTrigger :id="id" class="w-full"><SelectValue /></SelectTrigger>
            <SelectContent>
              <SelectItem v-for="other in others" :key="other.key" :value="other.key">{{ other.label }}</SelectItem>
            </SelectContent>
          </Select>
        </Field>
      </AlertDialogBody>

      <AlertDialogFooter>
        <Button type="button" tone="destructive" :disabled="deleting || target === ''" @click="remove">{{ $t('galleryRecord.deleteSet') }}</Button>
        <AlertDialogCancel>{{ $t('common.cancel') }}</AlertDialogCancel>
      </AlertDialogFooter>
    </AlertDialogContent>
  </AlertDialog>
</template>
