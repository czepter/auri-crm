<script setup lang="ts">
import { computed, nextTick, ref, useTemplateRef } from 'vue'
import { Link, router, useForm } from '@inertiajs/vue3'
import { ArrowDown, ArrowUp, Ellipsis, GripVertical, Pencil, Plus, Trash2 } from 'lucide-vue-next'
import { Button } from '@/ui/button'
import { Field } from '@/ui/field'
import { Input } from '@/ui/input'
import { Textarea } from '@/ui/textarea'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/ui/select'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/ui/dropdown-menu'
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
import RecordNav from '@/admin/components/crm/RecordNav.vue'
import { moveRow } from '@/admin/lib/rows'

/*
 * Die Galerie füllt zwei Dinge in RecordNav, die ein Projekt nicht hat: das
 * Titelbild über den Einträgen, und unter Bilder einen eigenen Abschnitt
 * Sets, deren Aktionen hinter „⋯“ liegen, nicht dauerhaft neben dem Namen.
 */

const props = defineProps<{
  nav: App.Gallery.Data.GalleryNavData
  area: string
  activeSetId: string | null
  galleryId: string
}>()

const base = computed(() => `/galerien/${props.galleryId}/sets`)
const bilder = computed(() => props.nav.tabs.find((tab) => tab.key === 'bilder'))
const sets = computed(() => bilder.value?.children.filter((child) => child.reorderable) ?? [])
const tabs = computed(() => props.nav.tabs.map((tab) => (tab.key === 'bilder' ? { ...tab, children: tab.children.filter((child) => !child.reorderable) } : tab)))

type SetRow = (typeof sets.value)[number]

// Der Fokus kehrt an die Zeile zurück, nicht an den Menüpunkt, der den
// Dialog geöffnet hat: der ist mit dem Menü verschwunden.
function focusRow(key: string | null) {
  nextTick(() => {
    const target = key === null ? null : document.querySelector<HTMLElement>(`[data-set-actions="${key}"]`)
    ;(target ?? addButton.value?.$el as HTMLElement | undefined)?.focus()
  })
}

const editorOpen = ref(false)
const editing = ref<SetRow | null>(null)
const nameInput = useTemplateRef<InstanceType<typeof Input>>('nameInput')
const addButton = useTemplateRef<InstanceType<typeof Button>>('addButton')
const form = useForm({ name: '', description: '' })
const DESCRIPTION_MAX = 500
// Zeichen wie Laravels max (mb_strlen), nicht UTF-16-Einheiten wie .length.
const descriptionLength = computed(() => Array.from(form.description).length)
const descriptionTooLong = computed(() => descriptionLength.value > DESCRIPTION_MAX)
let returnTo: string | null = null

function openEditor(set: SetRow | null) {
  editing.value = set
  returnTo = set?.key ?? null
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
      returnTo = sets.value.find((set) => set.label === form.name)?.key ?? returnTo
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

function openRemove(set: SetRow) {
  removing.value = set
  returnTo = set.key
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
</script>

<template>
  <RecordNav :tabs="tabs" :active="area" :active-child="activeSetId ?? (area === 'bilder' ? 'alle' : null)" :width="240">
    <!-- Das Titelbild ist kein Bereich, sondern das Gesicht des Datensatzes.
         Ein leerer Zustand steht hier nicht: das erste Bild wird Titelbild
         und beim Löschen rückt das nächste nach, also fehlt es nur, wenn es
         gar keine Bilder gibt — und dann wäre auch nichts zu wählen.

         Der Klick führt zu den Bildern und nicht zur Gestaltung: dort wird
         gewählt, welches es ist. Die Gestaltung entscheidet, wie es
         aufgemacht wird — ein Bild ist ein Bild. -->
    <template v-if="nav.cover" #above>
      <Link :href="`/galerien/${galleryId}/bilder`" class="mb-4 block no-underline max-[640px]:mb-2 max-[640px]:w-full">
        <img class="aspect-4/3 w-full rounded-[var(--r-sm)] object-cover max-[640px]:aspect-[16/5]" :src="`${nav.cover}?w=400&fmt=jpeg`" alt="" />
      </Link>
    </template>

    <template #tab-append="{ tab }">
      <section v-if="tab.key === 'bilder'" class="mt-2 mb-4 flex flex-col gap-1 max-[640px]:order-1 max-[640px]:w-full" aria-labelledby="gallery-sets">
        <div class="flex items-center justify-between gap-2 pl-2">
          <h2 id="gallery-sets" class="m-0 text-small font-semibold text-ink-2">{{ $t('galleryRecord.sets') }}</h2>
          <Button ref="addButton" variant="ghost" type="button" class="h-6 gap-1" @click="openEditor(null)">
            <Plus />{{ $t('galleryRecord.addSet') }}
          </Button>
        </div>

        <ul class="m-0 flex list-none flex-col gap-px p-0">
          <li
            v-for="(set, index) in sets"
            :key="set.key"
            class="flex items-center rounded-md"
            :class="[set.key === activeSetId && 'bg-muted font-semibold', dragging === set.key && 'opacity-50']"
            @dragover.prevent
            @drop="drop(set.key)"
          >
            <!-- Nur die Maus zieht hier; die Tastatur nimmt „Nach oben“ und
                 „Nach unten“ im Menü, also ist der Griff kein Tabstopp. -->
            <span
              class="flex size-6 flex-none cursor-grab items-center justify-center text-faint hover:text-ink-2 active:cursor-grabbing"
              draggable="true"
              aria-hidden="true"
              @dragstart="dragStart($event, set.key)"
              @dragend="dragging = null"
            >
              <GripVertical class="size-4" />
            </span>

            <Link
              class="flex min-h-6 min-w-0 flex-1 items-center gap-1 rounded-[4px] text-small text-foreground no-underline"
              :href="set.href"
              :title="set.label"
              :aria-current="set.key === activeSetId ? 'page' : undefined"
            >
              <span class="truncate">{{ set.label }}</span>
              <span class="flex-none tabular-nums text-ink-2">({{ set.count ?? 0 }})</span>
              <span v-if="set.tag" class="ml-auto flex-none pl-2 text-faint">{{ $t(set.tag) }}</span>
            </Link>

            <DropdownMenu>
              <DropdownMenuTrigger as-child>
                <Button
                  variant="ghost"
                  size="icon"
                  type="button"
                  class="size-6 flex-none rounded-[4px] hover:bg-sunk-2"
                  :data-set-actions="set.key"
                  :aria-label="$t('galleryRecord.setActions', { name: set.label })"
                >
                  <Ellipsis />
                </Button>
              </DropdownMenuTrigger>
              <DropdownMenuContent align="start" class="w-[208px]">
                <DropdownMenuItem @select="openEditor(set)"><Pencil class="size-4" />{{ $t('galleryRecord.editSet') }}</DropdownMenuItem>
                <DropdownMenuItem :disabled="index === 0" @select="move(index, -1)"><ArrowUp class="size-4" />{{ $t('galleryRecord.moveSetUp') }}</DropdownMenuItem>
                <DropdownMenuItem :disabled="index === sets.length - 1" @select="move(index, 1)"><ArrowDown class="size-4" />{{ $t('galleryRecord.moveSetDown') }}</DropdownMenuItem>
                <!-- scale-ok: hairline -->
                <div role="separator" class="my-1 h-px bg-border" />
                <DropdownMenuItem
                  class="text-destructive"
                  :disabled="sets.length === 1"
                  :aria-describedby="sets.length === 1 ? `last-set-${set.key}` : undefined"
                  @select="openRemove(set)"
                >
                  <Trash2 class="size-4" />{{ $t('galleryRecord.deleteSetAction') }}
                </DropdownMenuItem>
                <p v-if="sets.length === 1" :id="`last-set-${set.key}`" class="m-0 px-2 pb-2 text-small text-ink-2">{{ $t('galleryRecord.lastSet') }}</p>
              </DropdownMenuContent>
            </DropdownMenu>
          </li>
        </ul>
      </section>
    </template>
  </RecordNav>

  <Dialog v-model:open="editorOpen">
    <DialogContent @open-auto-focus="focusName" @close-auto-focus.prevent="focusRow(returnTo)">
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
    <AlertDialogContent @close-auto-focus.prevent="focusRow(returnTo)">
      <AlertDialogHeader>
        <AlertDialogTitle>
          {{ removing?.count ? $t('galleryRecord.removeSetTarget', removing.count) : $t('galleryRecord.removeSet', { name: removing?.label ?? '' }) }}
        </AlertDialogTitle>
      </AlertDialogHeader>

      <AlertDialogBody v-if="removing?.count">
        <Field v-slot="{ id }" :label="$t('galleryRecord.moveTo')" :hint="$t('galleryRecord.removeSetMoves', removing.count)">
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
