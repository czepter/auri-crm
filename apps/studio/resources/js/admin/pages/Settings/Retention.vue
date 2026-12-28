<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { Link, useForm } from '@inertiajs/vue3'
import { toast } from 'vue-sonner'
import AdminLayout from '@/admin/layouts/AdminLayout.vue'
import FormSection from '@/ui/page/FormSection.vue'
import FormShell from '@/ui/page/FormShell.vue'
import SettingsNav from '@/admin/components/settings/SettingsNav.vue'
import { AlertDialog, AlertDialogBody, AlertDialogCancel, AlertDialogContent, AlertDialogFooter, AlertDialogHeader, AlertDialogTitle } from '@/ui/alert-dialog'
import { Button } from '@/ui/button'
import { ChoiceGroup } from '@/ui/choice-group'
import { Field } from '@/ui/field'
import { Input } from '@/ui/input'
import { Label } from '@/ui/label'
import { Switch } from '@/ui/switch'
import { shortDate } from '@/admin/lib/dates'

type Policy = App.Privacy.Data.RetentionPolicyData
type Part = keyof Policy

const props = defineProps<{
  months: number | null
  policy: Policy
  candidates: App.Privacy.Data.RetentionCandidateData[]
  funnel: { total: number; booked: number }
}>()

const PARTS: Part[] = ['name', 'text', 'messages', 'offers', 'galleries', 'order']
const TEMPLATES: { id: string; policy: Policy }[] = [
  { id: 'Anonymize', policy: { name: true, text: true, messages: true, offers: true, galleries: true, order: false } },
  { id: 'Texts', policy: { name: false, text: true, messages: true, offers: false, galleries: false, order: false } },
  { id: 'Name', policy: { name: true, text: false, messages: false, offers: false, galleries: false, order: false } },
  { id: 'All', policy: { name: true, text: true, messages: true, offers: true, galleries: true, order: true } },
]

const enabled = ref(props.months !== null)
const months = ref(String(props.months ?? 12))
const chosen = reactive<Policy>({ ...props.policy })
const confirming = ref(false)

const form = useForm({ current_password: '' })

// Der Auftrag trägt die anderen Teile: mit ihm sind sie alle weg.
const effective = computed<Policy>(() =>
  chosen.order ? { name: true, text: true, messages: true, offers: true, galleries: true, order: true } : { ...chosen },
)

const monthOptions = computed(() =>
  [...new Set([6, 12, 18, 24, Number(months.value)])].sort((a, b) => a - b).map((n) => ({ value: String(n), label: String(n) })),
)

const template = computed(() => TEMPLATES.find((t) => PARTS.every((part) => t.policy[part] === effective.value[part]))?.id ?? null)

function pickTemplate(id: string | null) {
  Object.assign(chosen, TEMPLATES.find((t) => t.id === id)?.policy)
}

const ended = computed(() => props.candidates.filter((c) => c.idleMonths >= Number(months.value)))
const due = computed(() => (enabled.value ? ended.value.filter((c) => !c.invoiced) : []))
const exempt = computed(() => (enabled.value ? ended.value.length - due.value.length : 0))

// Wer innerhalb von 30 Tagen die Frist erreicht, ohne sie schon erreicht zu haben.
const expiring = computed(() => {
  if (!enabled.value) return []
  const limit = new Date()
  limit.setDate(limit.getDate() + 30)

  return props.candidates
    .filter((c) => !c.invoiced && c.idleMonths < Number(months.value))
    .map((c) => {
      const on = new Date(`${c.idleSince}T12:00:00`)
      on.setMonth(on.getMonth() + Number(months.value))

      return { candidate: c, on }
    })
    .filter((row) => row.on <= limit)
    .sort((a, b) => a.on.getTime() - b.on.getTime())
})

const sum = (key: 'leads' | 'messages' | 'offers' | 'galleries') => due.value.reduce((total, c) => total + c[key], 0)
const counts = computed<Record<Part, number>>(() => ({
  name: due.value.length,
  text: due.value.filter((c) => c.text !== null).length,
  messages: sum('messages'),
  offers: sum('offers'),
  galleries: sum('galleries'),
  order: due.value.length,
}))

const removedLeads = computed(() => (effective.value.order ? sum('leads') : 0))
const rate = (total: number) => (total === 0 ? 0 : Math.round((props.funnel.booked / total) * 100))
const rateBefore = computed(() => rate(props.funnel.total))
const rateAfter = computed(() => rate(props.funnel.total - removedLeads.value))

const lostCount = computed(() => due.value.filter((c) => c.outcome === 'lost').length)

const tiles = computed(() => [
  { key: 'Due', value: String(due.value.length), sub: 'due' },
  { key: 'Exempt', value: String(exempt.value), sub: 'exempt' },
  { key: 'Reports', value: removedLeads.value ? `${props.funnel.total} → ${props.funnel.total - removedLeads.value}` : String(props.funnel.total), hot: removedLeads.value > 0 },
  { key: 'Rate', value: removedLeads.value ? `${rateBefore.value} % → ${rateAfter.value} %` : `${rateBefore.value} %`, hot: removedLeads.value > 0 },
])

const verb = computed(() => (effective.value.order ? 'Delete' : effective.value.name ? 'Anonymize' : 'Clean'))
const warning = computed(() => (effective.value.order ? 'Order' : effective.value.name ? 'Name' : 'Text'))
const requests = computed(() => sum('leads'))
const removedParts = computed(() => PARTS.filter((part) => effective.value[part]))

const save = useForm({})

function patch() {
  save
    .transform(() => ({ retention_months: enabled.value ? Number(months.value) : null, policy: { ...chosen } }))
    .patch('/einstellungen/aufbewahrung', { preserveScroll: true })
}

function run() {
  form
    .transform((data) => ({ ...data, retention_months: Number(months.value), policy: { ...chosen } }))
    .post('/einstellungen/aufbewahrung/durchfuehren', {
      preserveScroll: true,
      onSuccess: () => {
        confirming.value = false
        form.reset('current_password')
      },
      onError: (errors) => {
        if (!errors.run) return
        confirming.value = false
        form.reset('current_password')
        toast.error(errors.run)
      },
    })
}

function submit() {
  if (enabled.value && due.value.length > 0) {
    confirming.value = true

    return
  }

  patch()
}
</script>

<template>
  <AdminLayout active="einstellungen">
    <FormShell :kicker="$t('settings.kicker')" :title="$t('settings.navRetention')">
      <template #nav><SettingsNav active="retention" /></template>

      <form class="min-w-0" @submit.prevent="submit">
        <FormSection :title="$t('settings.retentionOn')">
          <div class="flex flex-wrap items-center gap-2">
            <Switch id="retention-on" v-model="enabled" />
            <Label for="retention-on">{{ $t('settings.retentionOn') }}</Label>
            <ChoiceGroup v-model="months" :options="monthOptions" :class="enabled ? '' : 'pointer-events-none'" />
            <span class="text-small text-ink-2">{{ $t('settings.retentionMonths') }}</span>
          </div>

          <div class="mt-6 grid grid-cols-2 gap-2" :class="enabled ? '' : 'pointer-events-none'" :inert="!enabled">
            <div v-for="tile in tiles" :key="tile.key" class="surface-card px-4 py-4">
              <div class="text-small font-semibold text-ink-2">{{ $t(`settings.retention${tile.key}`) }}</div>
              <div class="mt-1 text-heading  font-semibold tabular-nums" :class="tile.hot && 'text-destructive'">{{ tile.value }}</div>
              <div class="mt-1 text-small text-ink-2">
                <template v-if="tile.sub === 'due'">{{ $t('settings.retentionDueSub', { lost: lostCount, declined: due.length - lostCount }) }}</template>
                <template v-else-if="tile.sub === 'exempt'">{{ $t('settings.retentionExemptSub') }}</template>
                <template v-else-if="!tile.hot">{{ $t('settings.retentionUnchanged') }}</template>
                <template v-else-if="tile.key === 'Reports'">−{{ removedLeads }}</template>
                <template v-else>+{{ rateAfter - rateBefore }} %</template>
              </div>
            </div>
          </div>
        </FormSection>

        <FormSection :title="$t('settings.retentionParts')" :class="enabled ? '' : 'pointer-events-none'" :inert="!enabled">
          <div>
            <div>
              <ChoiceGroup
                :label="$t('settings.retentionTemplate')"
                :model-value="template"
                :options="TEMPLATES.map((t) => ({ value: t.id, label: $t(`settings.retentionTpl${t.id}`) }))"
                @update:model-value="pickTemplate"
              />

              <div class="mt-6 flex justify-end text-small font-semibold text-ink-2">
                <span>{{ $t('settings.retentionAffected') }}</span>
              </div>
              <div
                v-for="part in PARTS"
                :key="part"
                class="flex items-center gap-4 py-3 border-b border-rule"
                :class="chosen.order && part !== 'order' && 'opacity-55'"
                :inert="chosen.order && part !== 'order'"
              >
                <div class="min-w-0 flex-1">
                  <div class="text-body font-semibold">{{ $t(`settings.retentionPart${part[0].toUpperCase()}${part.slice(1)}`) }}</div>
                  <div class="text-small text-ink-2">{{ $t(`settings.retentionPart${part[0].toUpperCase()}${part.slice(1)}Sub`) }}</div>
                </div>
                <span class="w-8 text-right text-body tabular-nums">{{ counts[part] }}</span>
                <ChoiceGroup
                  :model-value="effective[part] ? 'off' : 'keep'"
                  :options="[
                    { value: 'keep', label: $t('settings.retentionKeep') },
                    { value: 'off', label: part === 'name' ? $t('settings.retentionAnonymize') : $t('settings.retentionDelete') },
                  ]"
                  @update:model-value="(value) => (chosen[part] = value === 'off')"
                />
              </div>
            </div>
          </div>
        </FormSection>

        <FormSection v-if="due.length" :title="$t('settings.retentionDue')" :class="enabled ? '' : 'pointer-events-none'" :inert="!enabled">
          <div class="min-w-0">
            <div>
              <div class="grid grid-cols-[minmax(0,1fr)_64px_80px_72px] gap-2 py-2 text-small font-semibold text-ink-2 border-b border-rule">
                <span class="truncate">{{ $t('settings.retentionColContact') }}</span>
                <span class="truncate">{{ $t('settings.retentionColRequest') }}</span>
                <span class="truncate">{{ $t('settings.retentionColOutcome') }}</span>
                <span class="truncate">{{ $t('settings.retentionColOrder') }}</span>
              </div>
              <div class="max-h-[520px] overflow-y-auto">
                <div
                  v-for="candidate in due"
                  :key="candidate.id"
                  class="grid grid-cols-[minmax(0,1fr)_64px_80px_72px] items-center gap-2 py-2 border-b border-rule"
                >
                  <div class="min-w-0">
                    <Link class="block break-words text-body font-semibold underline underline-offset-2" :href="`/kontakte/${candidate.id}`">
                      {{ candidate.name }}
                    </Link>
                    <div class="truncate text-small text-ink-2">{{ candidate.type }}</div>
                    <span v-if="effective.name" class="mt-1 inline-block rounded-[var(--r-sm)] bg-late-bg px-2 py-1 text-small font-semibold text-destructive">
                      {{ $t('settings.retentionMarkName') }}
                    </span>
                  </div>
                  <div class="truncate text-small" :class="effective.text && 'text-ink-2'">{{ effective.text ? '—' : candidate.text }}</div>
                  <div class="text-small">
                    {{ candidate.outcomeLabel }}
                    <div class="text-small text-ink-2">{{ $t('settings.retentionIdle', { n: candidate.idleMonths }) }}</div>
                  </div>
                  <span
                    class="w-fit rounded-[var(--r-sm)] px-2 py-1 text-small font-semibold"
                    :class="effective.order ? 'bg-late-bg text-destructive' : 'bg-sunk text-ink-2'"
                  >
                    {{ effective.order ? $t('settings.retentionRemoved') : $t('settings.retentionStays') }}
                  </span>
                </div>
              </div>
            </div>
          </div>
        </FormSection>

        <div class="mt-6">
          <Button class="ml-auto" type="submit" :disabled="save.processing">
            {{ enabled && due.length > 0 ? $t('settings.retentionRun') : $t('settings.numberingSave') }}
          </Button>
        </div>
      </form>

      <AlertDialog v-model:open="confirming">
        <AlertDialogContent>
          <form class="contents" @submit.prevent="run">
            <AlertDialogHeader>
              <AlertDialogTitle>{{ $t(`settings.retentionTitle${verb}`, requests) }}</AlertDialogTitle>
            </AlertDialogHeader>
            <AlertDialogBody>
              <div>
                <div v-for="part in removedParts" :key="part" class="flex justify-between gap-4 py-2 text-body border-b border-rule">
                  <span class="font-semibold">{{ $t(`settings.retentionPart${part[0].toUpperCase()}${part.slice(1)}`) }}</span>
                  <span class="tabular-nums text-ink-2">
                    {{ $t(part === 'name' ? 'settings.retentionDoneAnonymized' : 'settings.retentionDoneDeleted', { count: counts[part] }) }}
                  </span>
                </div>
                <div v-if="removedLeads" class="flex justify-between gap-4 py-2 text-body font-semibold text-destructive border-b border-rule">
                  <span>{{ $t('settings.retentionRate') }}</span>
                  <span class="tabular-nums">{{ rateBefore }} % → {{ rateAfter }} %</span>
                </div>
              </div>

              <p class="m-0 rounded-md bg-late-bg px-4 py-3 text-small  text-destructive">
                <strong>{{ $t('settings.retentionFinal') }}</strong> {{ $t(`settings.retentionWarn${warning}`) }}
              </p>

              <Field :label="$t('settings.retentionPassword')" id="retention-password" :error="form.errors.current_password">
                <Input id="retention-password" v-model="form.current_password" type="password" autocomplete="current-password" required />
              </Field>
            </AlertDialogBody>
            <AlertDialogFooter>
              <Button type="submit" tone="destructive" class="ml-0" :disabled="form.processing">
                {{ $t('settings.retentionRun') }}
              </Button>
              <AlertDialogCancel>{{ $t('common.cancel') }}</AlertDialogCancel>
            </AlertDialogFooter>
          </form>
        </AlertDialogContent>
      </AlertDialog>

      <template #preview>
        <aside v-if="expiring.length" class="sticky top-6 w-[352px] flex-none surface-card px-4 py-4 max-[1100px]:hidden">
          <div class="flex justify-between pb-1 text-small font-semibold text-ink-2">
            <span>{{ $t('settings.retentionExpiring') }}</span>
            <span>{{ expiring.length }}</span>
          </div>
          <div
            v-for="row in expiring"
            :key="row.candidate.id"
            class="flex items-center gap-4 py-2 border-b border-rule"
          >
            <span class="min-w-0 flex-1 truncate text-body font-semibold">{{ row.candidate.name }}</span>
            <span class="text-small text-ink-2">{{ row.candidate.type }}</span>
            <span class="w-24 text-right text-small tabular-nums">{{ shortDate(row.on) }}</span>
          </div>
        </aside>
      </template>
    </FormShell>
  </AdminLayout>
</template>
