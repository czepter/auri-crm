<script setup lang="ts">
import { computed, nextTick, ref, useTemplateRef } from 'vue'
import { router, useForm } from '@inertiajs/vue3'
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
import { moveRow } from '@/admin/lib/rows'

export interface ManagedSet {
  key: string
  label: string
  count: number | null
  description: string | null
}

const props = defineProps<{
  galleryId: string
  sets: ManagedSet[]
  activeSetId: string | null
}>()

const base = computed(() => `/galerien/${props.galleryId}/sets`)

const editorOpen = ref(false)
const editing = ref<ManagedSet | null>(null)
const nameInput = useTemplateRef<InstanceType<typeof Input>>('nameInput')
const form = useForm({ name: '', description: '' })
const DESCRIPTION_MAX = 500
const descriptionLength = computed(() => Array.from(form.description).length)
const descriptionTooLong = computed(() => descriptionLength.value > DESCRIPTION_MAX)
let opener: HTMLElement | null = null
let returnTo: string | null = null

function focusBack() {
  nextTick(() => {
    const rows = returnTo === null ? [] : [...document.querySelectorAll<HTMLElement>(`[data-set-actions="${returnTo}"]`)]
    for (const target of [...rows, opener]) {
      if (!target?.isConnected) continue
      target.focus()
      if (document.activeElement === target) return
    }
  })
}

function openEditor(set: ManagedSet | null, from: HTMLElement) {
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
  const input = nameInput.value?.$el as HTMLInputElement | undefined
  input?.focus()
  input?.select()
}

function save() {
  const options = {
    preserveScroll: true,
    preserveState: true,
    onSuccess: () => {
      returnTo = editing.value === null ? (props.sets.find((set) => set.label === form.name)?.key ?? null) : null
      editorOpen.value = false
    },
  }

  if (editing.value === null) form.post(base.value, options)
  else form.patch(`${base.value}/${editing.value.key}`, options)
}

function move(index: number, by: -1 | 1) {
  router.patch(`${base.value}/reihenfolge`, { order: moveRow(props.sets.map((set) => set.key), index, index + by) }, { preserveScroll: true, preserveState: true })
}

const removeOpen = ref(false)
const removing = ref<ManagedSet | null>(null)
const target = ref('')
const others = computed(() => props.sets.filter((set) => set.key !== removing.value?.key))
const deleting = ref(false)

function openRemove(set: ManagedSet, from: HTMLElement) {
  removing.value = set
  opener = from
  returnTo = null
  target.value = props.sets.find((other) => other.key !== set.key)?.key ?? ''
  removeOpen.value = true
}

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
  const index = props.sets.findIndex((set) => set.key === payload.setId)
  if (index === -1) return

  if (payload.action === 'move') move(index, payload.by)
  else if (payload.action === 'edit') openEditor(props.sets[index], payload.opener)
  else openRemove(props.sets[index], payload.opener)
}

const add = (from: HTMLElement) => openEditor(null, from)

defineExpose({ run, add })
</script>

<template>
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
