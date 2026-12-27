<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { Link, router, useForm, usePage } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import AdminLayout from '@/admin/layouts/AdminLayout.vue'
import InboxTabs from '@/admin/components/inbox/InboxTabs.vue'
import Page from '@/ui/page/Page.vue'
import Empty from '@/ui/page/Empty.vue'
import Chip from '@/ui/page/Chip.vue'
import { Button } from '@/ui/button'
import { Field } from '@/ui/field'
import { Input } from '@/ui/input'
import { Textarea } from '@/ui/textarea'
import { Queue, QueueItem } from '@/ui/queue'
import { ChoiceGroup } from '@/ui/choice-group'
import { studioTime } from '@/admin/lib/dates'

type Draft = {
  id: string
  source: 'workflow' | 'reminder'
  workflow: string
  channel: string
  subject: string | null
  body: string
  to: string
  addresses: string
  caseName: string | null
  caseHref: string | null
  createdAt: string
  stale: string | null
  missing: string[]
  aiUsed: boolean
  aiNotice: string | null
}

const props = defineProps<{
  drafts: Draft[]
  openId: string | null
  workflowsOn: boolean
  nextStep: { workflow: string; caseName: string; at: string } | null
  aiActive: boolean
}>()

const { t } = useI18n()

const workflow = ref('')
const channel = ref('')

function tally(key: 'workflow' | 'channel', label: (value: string) => string) {
  const counts = new Map<string, number>()
  for (const draft of props.drafts) counts.set(draft[key], (counts.get(draft[key]) ?? 0) + 1)

  return [...counts].map(([value, count]) => ({ value, label: `${label(value)} ${count}` }))
}

const workflows = computed(() => tally('workflow', (value) => value))
const channels = computed(() => tally('channel', (value) => t(`drafts.channel.${value}`)))

const shown = computed(() =>
  props.drafts.filter((draft) => (!workflow.value || draft.workflow === workflow.value) && (!channel.value || draft.channel === channel.value)),
)

const selected = ref(props.openId)
// The draft on screen, kept so that a live update can never swap another one under "Senden".
const opened = ref(props.openId)
const gone = computed(() => !!opened.value && !props.drafts.some((draft) => draft.id === opened.value))
const find = (id: string | null) => shown.value.find((draft) => draft.id === id)
const open = computed(() => (gone.value ? null : (find(selected.value) ?? find(opened.value) ?? shown.value[0] ?? null)))

watch(
  () => open.value?.id,
  (id) => {
    if (id) opened.value = id
  },
  { immediate: true },
)

function advance(id: string) {
  if (opened.value === id) selected.value = opened.value = null
}

const form = useForm({ subject: '', body: '', reviewed: false })
const unlocked = ref(false)
const locked = computed(() => !!open.value?.stale && !unlocked.value)

watch(
  () => [open.value?.id, open.value?.subject, open.value?.body],
  () => {
    form.defaults({ subject: open.value?.subject ?? '', body: open.value?.body ?? '', reviewed: false })
    form.reset()
    form.clearErrors()
    unlocked.value = false
  },
  { immediate: true },
)

function review() {
  unlocked.value = true
  form.reviewed = true
}

function send() {
  if (!open.value || locked.value) return

  const { id, source } = open.value
  const options = {
    preserveScroll: true,
    onSuccess: () => advance(id),
    // The form is shared: a late error must not show on the draft opened meanwhile.
    onError: () => opened.value !== id && form.clearErrors(),
  }

  // A payment reminder (AutomationRun) has its own endpoint and field name.
  if (source === 'reminder') {
    form.transform(({ subject, body }) => ({ subject, message: body })).post(`/posteingang/entwuerfe/${id}/versenden`, options)
  } else {
    form.transform((data) => data).post(`/posteingang/workflow-entwuerfe/${id}/senden`, options)
  }
}

function discard() {
  if (!open.value) return

  const { id, source } = open.value
  const base = source === 'reminder' ? '/posteingang/entwuerfe' : '/posteingang/workflow-entwuerfe'
  router.post(`${base}/${id}/verwerfen`, {}, { preserveScroll: true, onSuccess: () => advance(id) })
}

function renew() {
  if (open.value) router.post(`/posteingang/workflow-entwuerfe/${open.value.id}/erneuern`, {}, { preserveScroll: true })
}

const improving = ref<string | null>(null)

function improve() {
  if (!open.value) return

  const { id } = open.value
  router.post(`/posteingang/workflow-entwuerfe/${id}/ki`, {}, {
    preserveScroll: true,
    onStart: () => (improving.value = id),
    onFinish: () => (improving.value = null),
  })
}

const page = usePage()
const at = (iso: string) => studioTime(iso, page.props.studioTimezone, false)
</script>

<template>
  <AdminLayout active="posteingang">
    <Page>
      <template v-if="drafts.length" #left>
        <Queue>
          <div class="grid gap-2 px-3 pb-2">
            <ChoiceGroup v-model="workflow" :options="[{ value: '', label: `${$t('drafts.all')} ${drafts.length}` }, ...workflows]" />
            <ChoiceGroup v-if="channels.length > 1" v-model="channel" :options="[{ value: '', label: $t('drafts.all') }, ...channels]" />
          </div>

          <QueueItem
            v-for="draft in shown"
            :key="draft.id"
            :name="draft.to"
            :meta="draft.stale ? $t('drafts.stale') : at(draft.createdAt)"
            :alert="!!draft.stale"
            :step="`${$t(`drafts.channel.${draft.channel}`)} · ${draft.workflow}`"
            :title="draft.caseName"
            :active="open?.id === draft.id"
            @select="selected = opened = draft.id"
          />
        </Queue>
      </template>

      <main data-tokens class="min-w-0 flex-1 overflow-y-auto px-6 pt-4 pb-4">
        <InboxTabs active="drafts" :drafts="drafts.length" />

        <div role="status">
          <Empty v-if="gone" :text="$t('drafts.gone')" />
        </div>

        <form v-if="open" class="max-w-[68ch]" @submit.prevent="send" @keydown.meta.enter="send" @keydown.ctrl.enter="send">
          <h1 class="m-0 text-title font-semibold">{{ $t('drafts.heading', { workflow: open.workflow, to: open.to }) }}</h1>
          <p v-if="open.caseHref" class="m-0 mt-1 text-small text-ink-2">
            {{ open.caseName }} · <Link class="text-ring no-underline hover:underline" :href="open.caseHref">{{ $t('drafts.openCase') }}</Link>
          </p>

          <div v-if="open.stale" class="mt-4 flex flex-wrap items-center gap-2 rounded-[7px] bg-due-bg py-2 pr-2 pl-3 text-small font-semibold text-due">
            {{ $t('drafts.staleBecause', { reason: open.stale }) }}
            <template v-if="locked">
              <Button class="ml-auto" variant="outline" type="button" @click="renew">{{ $t('drafts.renew') }}</Button>
              <Button variant="outline" type="button" @click="review">{{ $t('drafts.edit') }}</Button>
            </template>
          </div>

          <div class="mt-4 flex flex-wrap gap-2">
            <Chip>{{ $t('drafts.channelTag', { channel: $t(`drafts.channel.${open.channel}`) }) }}</Chip>
            <Chip v-if="open.missing.length">{{ $t('drafts.missing', { facts: open.missing.join(', ') }) }}</Chip>
            <Chip v-if="open.aiUsed">{{ $t('drafts.aiUsed') }}</Chip>
            <Chip v-if="open.aiNotice">{{ open.aiNotice }}</Chip>
          </div>

          <div class="mt-4 grid gap-4">
            <Field v-slot="{ id }" :label="$t('drafts.to')">
              <Input :id="id" :model-value="open.addresses" readonly />
            </Field>
            <Field v-slot="{ id }" :label="$t('drafts.subject')" :error="form.errors.subject">
              <Input :id="id" v-model="form.subject" :readonly="locked" required />
            </Field>
            <Field v-slot="{ id }" :label="$t('drafts.body')" :error="form.errors.body">
              <Textarea :id="id" v-model="form.body" rows="12" :readonly="locked" required />
            </Field>
          </div>

          <div class="mt-6 flex items-center gap-2">
            <Button type="submit" :disabled="locked || form.processing" :state="form.processing ? 'loading' : 'idle'">{{ $t('inbox.send') }}</Button>
            <Button v-if="aiActive && !locked" variant="outline" type="button" :state="improving === open.id ? 'loading' : 'idle'" @click="improve">{{ $t('drafts.improve') }}</Button>
            <Button class="ml-auto" variant="ghost" type="button" @click="discard">{{ $t('inbox.discard') }}</Button>
          </div>
        </form>

        <template v-else-if="gone" />

        <Empty v-else-if="workflowsOn" :text="$t('drafts.emptyTitle')">
          <p v-if="nextStep" class="m-0 w-full text-body text-ink-2">
            {{ $t('drafts.nextStep', { workflow: nextStep.workflow, case: nextStep.caseName, date: at(nextStep.at) }) }}
          </p>
          <Link class="text-ring no-underline hover:underline" href="/workflows">{{ $t('drafts.viewWorkflows') }}</Link>
        </Empty>

        <Empty v-else :text="$t('drafts.offTitle')">
          <p class="m-0 w-full text-body text-ink-2">{{ $t('drafts.offText') }}</p>
          <Button :as="Link" href="/workflows">{{ $t('drafts.viewWorkflows') }}</Button>
        </Empty>
      </main>
    </Page>
  </AdminLayout>
</template>
