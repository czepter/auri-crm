<script setup lang="ts">
import { computed, onMounted, ref, useTemplateRef } from 'vue'
import { ArrowLeft } from 'lucide-vue-next'
import { withoutTypedGreeting } from '@/lib/workflow/diff'
import { ACTIONS } from '@/lib/workflow/registry'
import { AlertDialog, AlertDialogAction, AlertDialogCancel, AlertDialogContent, AlertDialogFooter, AlertDialogHeader, AlertDialogTitle } from '@/ui/alert-dialog'
import { Button } from '@/ui/button'
import { ChoiceGroup } from '@/ui/choice-group'
import Chip from '@/ui/page/Chip.vue'
import FieldSelect from './FieldSelect.vue'
import MailPreview from './MailPreview.vue'
import PlaceholderField from './PlaceholderField.vue'

export interface MailText {
  subject?: string
  body: string
}

const WHATSAPP_LIMIT = 1024

const props = defineProps<{
  workflowId: string
  title: string
  path: string
  badge: string | null
  locked: boolean
  channel: 'mail' | 'whatsapp'
  text: MailText
  cases: readonly { id: string; label: string }[]
  subjectError?: string
  bodyError?: string
}>()
const emit = defineEmits<{ done: [text: MailText]; close: [] }>()

const subject = ref(props.text.subject ?? '')
const body = ref(props.text.body)
const caseId = ref(props.cases[0]?.id ?? '')
const device = ref('desktop')
const confirming = ref(false)
const mail = computed(() => props.channel === 'mail')
const dirty = computed(() => body.value !== props.text.body || (mail.value && subject.value !== (props.text.subject ?? '')))

const subjectField = useTemplateRef<InstanceType<typeof PlaceholderField>>('subjectField')
const bodyField = useTemplateRef<InstanceType<typeof PlaceholderField>>('bodyField')
const target = ref<'subject' | 'body'>('body')

const root = useTemplateRef<HTMLElement>('root')

onMounted(() => {
  const area = root.value?.querySelector<HTMLTextAreaElement>('[data-mail-body] textarea')
  if (!area || props.locked) return root.value?.focus()
  area.focus()
  area.setSelectionRange(area.value.length, area.value.length)
})

const insert = (name: string) => (target.value === 'subject' ? subjectField.value : bodyField.value)?.insert(name)

const done = () => (dirty.value && !props.locked ? emit('done', mail.value ? { subject: subject.value, body: body.value } : { body: body.value }) : emit('close'))
const back = () => (dirty.value && !props.locked ? (confirming.value = true) : emit('close'))

function onKey(event: KeyboardEvent) {
  if (event.key === 'Enter' && (event.ctrlKey || event.metaKey)) done()
  else if (event.key === 'Escape') back()
  else return
  event.preventDefault()
}
</script>

<template>
  <section ref="root" tabindex="-1" role="dialog" aria-modal="true" :aria-label="title" class="fixed inset-0 z-40 flex flex-col bg-background text-foreground outline-none" @keydown="onKey">
    <header class="flex items-center gap-4 border-b border-rule px-4 py-2">
      <Button variant="ghost" type="button" @click="back"><ArrowLeft aria-hidden="true" />{{ $t('workflowEditor.mail.back') }}</Button>
      <span class="h-4 w-px bg-line-hover" aria-hidden="true" />
      <div class="min-w-0">
        <h2 class="m-0 truncate text-body font-semibold">{{ title }}</h2>
        <p class="m-0 truncate text-small text-muted-foreground">{{ path }}</p>
      </div>
      <Chip v-if="badge" tone="info">{{ badge }}</Chip>
      <div class="ml-auto flex items-center gap-4">
        <FieldSelect v-if="cases.length" v-model="caseId" :options="cases.map((c) => ({ value: c.id, label: c.label }))" :aria-label="$t('workflowEditor.mail.previewWith')" />
        <Button type="button" @click="done">{{ $t('workflowEditor.done') }}</Button>
      </div>
    </header>

    <div class="grid min-h-0 flex-1 grid-cols-[minmax(0,1fr)_minmax(0,560px)]">
      <fieldset :disabled="locked" class="m-0 flex min-w-0 flex-col gap-8 overflow-auto border-0 p-8">
        <PlaceholderField
          v-if="mail"
          ref="subjectField"
          v-model="subject"
          :label="$t('workflowEditor.fields.message.subject')"
          :placeholders="ACTIONS.message.placeholders"
          :error="subjectError"
          @focusin="target = 'subject'"
        />
        <PlaceholderField
          ref="bodyField"
          v-model="body"
          data-mail-body
          :label="$t('workflowEditor.fields.message.body')"
          :placeholders="ACTIONS.message.placeholders"
          :max="mail ? undefined : WHATSAPP_LIMIT"
          :error="bodyError"
          :note="mail ? $t(withoutTypedGreeting(body) === body ? 'workflowEditor.autoGreeting' : 'workflowEditor.typedGreeting') : undefined"
          multiline
          tall
          @focusin="target = 'body'"
        />
        <div class="flex flex-col gap-2">
          <p class="m-0 text-small font-semibold">{{ $t('workflowEditor.placeholder') }}</p>
          <ul class="m-0 flex list-none flex-wrap gap-2 p-0">
            <li v-for="name in ACTIONS.message.placeholders" :key="name">
              <Button variant="outline" type="button" @pointerdown.prevent @click="insert(name)">{{ name }}</Button>
            </li>
          </ul>
        </div>
      </fieldset>

      <aside class="flex min-w-0 flex-col gap-4 overflow-auto border-l border-rule bg-sunk p-8" :aria-label="$t('workflowEditor.mail.preview')">
        <div class="flex items-center justify-between gap-4">
          <h3 class="m-0 text-body font-semibold">{{ $t('workflowEditor.mail.preview') }}</h3>
          <ChoiceGroup
            v-model="device"
            :options="[
              { value: 'desktop', label: $t('workflowEditor.mail.desktop') },
              { value: 'phone', label: $t('workflowEditor.mail.phone') },
            ]"
          />
        </div>
        <div :class="['w-full rounded-[var(--r)] border border-rule bg-background p-4', device === 'phone' && 'mx-auto max-w-[375px]']">
          <MailPreview :workflow-id="workflowId" :subject="mail ? subject : undefined" :body="body" :local="!cases.length" :case-id="caseId || undefined" />
        </div>
      </aside>
    </div>

    <AlertDialog v-model:open="confirming">
      <AlertDialogContent>
        <AlertDialogHeader>
          <AlertDialogTitle>{{ $t('workflowEditor.mail.unsaved') }}</AlertDialogTitle>
        </AlertDialogHeader>
        <AlertDialogFooter>
          <AlertDialogAction @click="done">{{ $t('workflowEditor.mail.apply') }}</AlertDialogAction>
          <AlertDialogAction tone="destructive" @click="emit('close')">{{ $t('workflowEditor.discard') }}</AlertDialogAction>
          <AlertDialogCancel>{{ $t('workflowEditor.mail.keepEditing') }}</AlertDialogCancel>
        </AlertDialogFooter>
      </AlertDialogContent>
    </AlertDialog>
  </section>
</template>
