<script lang="ts">
import type { Step } from '@/admin/lib/inquiryCapture'

// Inertia answers the browser's back and forward buttons by mounting this page
// afresh, and every step is a history entry: what was typed waits here for
// the instance that comes next on the same address.
type Kept = {
  data: Record<string, unknown>
  contact: App.Crm.Data.ContactSuggestionData | null
  creating: boolean
  term: string
  nameTouched: boolean
  backdating: boolean
  reached: Step
}

let kept = null as Kept | null
</script>

<script setup lang="ts">
import { Link, router, useForm } from '@inertiajs/vue3'
import { useEventListener, useOnline } from '@vueuse/core'
import { Check } from 'lucide-vue-next'
import { computed, nextTick, onBeforeUnmount, onMounted, onUnmounted, ref, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { toast } from 'vue-sonner'
import AdminLayout from '@/admin/layouts/AdminLayout.vue'
import FormShell from '@/ui/page/FormShell.vue'
import ContactTypeahead from '@/admin/components/crm/ContactTypeahead.vue'
import ConflictNote from '@/admin/components/crm/ConflictNote.vue'
import ProjectFields from '@/admin/components/crm/ProjectFields.vue'
import { Alert } from '@/ui/alert'
import {
  AlertDialog,
  AlertDialogAction,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
} from '@/ui/alert-dialog'
import { Button } from '@/ui/button'
import { DatePicker } from '@/ui/date-picker'
import { TimePicker } from '@/ui/time-picker'
import { Input } from '@/ui/input'
import { ChoiceGroup } from '@/ui/choice-group'
import { Field } from '@/ui/field'
import { Textarea } from '@/ui/textarea'
import { dayWithWeekday, isoDate, shortDate } from '@/admin/lib/dates'
import { useContactSearch } from '@/admin/lib/contactSearch'
import { endsNextDay, firstStepWithError, stepOf } from '@/admin/lib/inquiryCapture'

type Option = { value: string; label: string }

type FieldDefinition = InstanceType<typeof ProjectFields>['$props']['fields'][number]

type Contact = App.Crm.Data.ContactSuggestionData

const props = defineProps<{
  date: string | null
  types: Option[]
  sources: Option[]
  channels: Option[]
  fieldsByType: Record<string, FieldDefinition[]>
  presets: { type: string[]; source: string[]; channel: string[] }
}>()

const { t } = useI18n()

// ProjectType::isCatchAll() und die beiden Other-Fälle der Enums hängen alle
// an diesem einen Schlüssel; der Anzeigename daneben ist umbenennbar.
const CATCH_ALL = 'other'

const restored: Kept | null = kept
kept = null

const contact = ref<Contact | null>(restored?.contact ?? null)
const creating = ref(restored?.creating ?? false)
const term = ref(restored?.term ?? '')
const conflicts = ref<App.Crm.Data.DateConflictData[]>([])

const form = useForm({
  contact_id: null as string | null,
  contact_name: '',
  contact_email: '',
  contact_phone: '',
  // C-09 (#244): one row per person, because `contacts` holds name, mail and
  // phone in one row. Split into stacked blocks the table is cut crosswise
  // and it stops being clear whose address is whose — with a couple holding
  // two addresses that is wrongly enterable.
  people: [] as { name: string; email: string; phone: string }[],
  project_name: '',
  type: props.types[0].value,
  // Was „Sonstige" war. Project und Lead räumen den Wert beim Speichern weg,
  // sobald die Wahl daneben eine andere ist.
  type_other: '',
  source: null as string | null,
  source_other: '',
  captured_via: null as string | null,
  captured_via_other: '',
  date: props.date ?? '',
  call_time: '',
  end_time: '',
  venue_name: '',
  venue_city: '',
  inquiry_text: '',
  // Empty is now. Filled only when the call happened before this form was
  // opened — the funnel is counted on it, so today's default cannot be a
  // guess made silently.
  captured_at: '',
  // C-25: leer, bis der Typ Felder mitbringt und jemand sie ausfüllt.
  fields: {} as Record<string, string | number | boolean | string[] | null>,
})

// Before the watchers below, so restoring the type does not clear its fields.
if (restored) Object.assign(form, restored.data)

const search = useContactSearch(() => (contact.value || creating.value ? '' : term.value))

// "Neuen Kontakt anlegen" is reachable before any search, so the existing
// matches come to the new contact instead: portal access hangs off Contact,
// and a repeat client must resolve to the same row.
const byName = useContactSearch(() => (creating.value ? form.contact_name : ''))
const byEmail = useContactSearch(() => (creating.value && form.contact_email.includes('@') ? form.contact_email : ''))

const owner = computed(() => {
  const email = form.contact_email.trim().toLowerCase()

  return byEmail.results.value.find((hit) => hit.email?.toLowerCase() === email) ?? null
})

const similar = computed(() => {
  const seen = new Set(owner.value ? [owner.value.id] : [])

  return [...byEmail.results.value, ...byName.results.value].filter((hit) => !seen.has(hit.id) && seen.add(hit.id))
})

const typeFields = computed(() => props.fieldsByType[form.type] ?? [])

// The project name proposes itself from contact and type, so the "Betreff"
// costs nothing — but never overwrites a value the studio has typed.
const nameTouched = ref(restored?.nameTouched ?? false)

function proposeProjectName() {
  if (nameTouched.value) return

  const who = contact.value?.name ?? form.contact_name
  const label = props.types.find((type) => type.value === form.type)?.label ?? ''

  form.project_name = who && label ? `${who} — ${label}` : ''
}

watch(contact, (value) => {
  form.contact_id = value?.id ?? null
  proposeProjectName()
})

watch(() => form.contact_name, proposeProjectName)

// Ein Wert unter einem Schlüssel, den der neue Typ nicht kennt, lässt
// WriteProjectFieldValues die Erfassung ablehnen.
watch(() => form.type, () => {
  form.fields = {}
  proposeProjectName()
})

const body = ref<HTMLElement>()

function choose(hit: Contact) {
  contact.value = hit
  creating.value = false
  term.value = ''
  form.clearErrors('contact_name')
  void nextTick(() => body.value?.querySelector<HTMLButtonElement>('button')?.focus())
}

function startCreating() {
  creating.value = true
  if (!form.contact_name) form.contact_name = term.value
  form.clearErrors('contact_name')
  void nextTick(() => body.value?.querySelector<HTMLInputElement>('input')?.focus())
}

function searchExisting() {
  creating.value = false
  term.value = form.contact_name
  void nextTick(() => body.value?.querySelector<HTMLInputElement>('input')?.focus())
}

watch(
  () => form.date,
  async (date) => {
    if (!date) {
      conflicts.value = []
      return
    }

    const response = await fetch(`/verfuegbarkeit?datum=${date}`, {
      headers: { Accept: 'application/json' },
    })
    conflicts.value = (await response.json()).conflicts
  },
  { immediate: true },
)

type Person = (typeof form.people)[number]

// Field keeps its own validation message, so a row keyed by its index would
// hand that message to the next person after a removal.
const personKeys = new WeakMap<Person, number>()
let personKey = 0
const keyOf = (person: Person) => personKeys.get(person) ?? personKeys.set(person, ++personKey).get(person)!

const addPersonButton = ref<InstanceType<typeof Button>>()

function addPerson() {
  form.people.push({ name: '', email: '', phone: '' })
}

function removePerson(index: number) {
  const rows = Object.entries(form.errors as Record<string, string>)
    .map(([key, message]) => [/^people\.(\d+)\.(.+)$/.exec(key), key, message] as const)
    .filter(([match]) => match)

  form.clearErrors(...rows.map(([, key]) => key as keyof typeof form.errors))
  form.people.splice(index, 1)

  for (const [match, , message] of rows) {
    const row = Number(match![1])
    if (row !== index) form.setError(`people.${row > index ? row - 1 : row}.${match![2]}` as keyof typeof form.errors, message)
  }
  void nextTick(() => (addPersonButton.value?.$el as HTMLElement | undefined)?.focus())
}

// Zwei gerahmte Datumsfelder nebeneinander sind der Weg, auf dem der
// Haupttermin im Eingangsdatum landet: solange niemand das Eingangsdatum
// ändert, steht es als Text da.
const backdating = ref(restored?.backdating ?? false)

const capturedAtLabel = computed(() => dayWithWeekday(form.captured_at || isoDate(new Date())))

const typeLabel = computed(() =>
  form.type === CATCH_ALL && form.type_other ? form.type_other : props.types.find((type) => type.value === form.type)?.label,
)

const recap = computed(() =>
  [contact.value?.name ?? form.contact_name, typeLabel.value, form.date ? shortDate(form.date) : t('board.openDate')]
    .filter(Boolean)
    .join(' · '),
)

const STEPS = computed(() => [t('leads.contact'), t('leads.stepDate'), t('leads.stepInquiry')])

const hashStep = () => Number(/^#schritt-([23])$/.exec(location.hash)?.[1] ?? 1)
const reached = ref<Step>(restored?.reached ?? 1)
const step = ref<Step>(restored ? (Math.min(hashStep(), reached.value) as Step) : 1)
const heading = ref<HTMLElement>()
const headingId = useId()
let focusError = false

const hashOf = (n: Step) => (n === 1 ? '' : `#schritt-${n}`)
const urlOf = (n: Step) => `${location.pathname}${location.search}${hashOf(n)}`

function show(n: Step) {
  step.value = n

  void nextTick(() => {
    const invalid = focusError && body.value?.querySelector('[data-field][data-invalid]')?.querySelector<HTMLElement>('input, textarea, [role=combobox]')

    focusError = false
    ;(invalid || heading.value)?.focus()
  })
}

function valid(): boolean {
  if (step.value === 1 && !contact.value && !creating.value) {
    form.setError('contact_name', t('leads.contactMissing'))
    body.value?.querySelector<HTMLInputElement>('input')?.focus()
    return false
  }

  const invalid = [...(body.value?.querySelectorAll<HTMLInputElement>('input, textarea, select') ?? [])].filter((control) => !control.checkValidity())

  invalid[0]?.focus()

  return invalid.length === 0
}

// Every step forward is a history entry, so the browser's back button walks
// the steps; going back is history.go, which keeps the entries in step.
function next() {
  if (!valid()) return

  form.clearErrors(...(Object.keys(form.errors).filter((key) => stepOf(key) === step.value) as (keyof typeof form.errors)[]))

  const n = (step.value + 1) as Step

  reached.value = Math.max(reached.value, n) as Step
  history.pushState(history.state, '', urlOf(n))
  show(n)
}

function back(to: Step) {
  history.go(to - step.value)
}

let pathname = ''

function onPopState() {
  if (location.pathname === pathname) show(Math.min(hashStep(), reached.value) as Step)
}

onMounted(() => {
  pathname = location.pathname
  if (restored) show(step.value)
  else if (location.hash) history.replaceState(history.state, '', urlOf(1))
  window.addEventListener('popstate', onPopState)
})
onUnmounted(() => window.removeEventListener('popstate', onPopState))

// router.reload asks for window.location with its hash and Inertia writes that
// hash back: the live nav counts, refreshed by the inquiry just created, land
// after startNext and would put #schritt-3 on step 1.
onUnmounted(router.on('success', () => {
  if (location.pathname === pathname && location.hash !== hashOf(step.value)) history.replaceState(history.state, '', urlOf(step.value))
}))

const online = useOnline()
const again = ref(false)
const failed = ref(false)
const forbidden = ref(false)
const retryButton = ref<InstanceType<typeof Button>>()

function fail() {
  failed.value = true
  void nextTick(() => (retryButton.value?.$el as HTMLElement | undefined)?.focus())
}

function onSubmit() {
  if (step.value < 3) next()
  else create(false)
}

function onEnter(event: KeyboardEvent) {
  if (event.isComposing || (event.target as HTMLElement).closest('textarea, button, a')) return

  event.preventDefault()
  onSubmit()
}

function create(next: boolean) {
  if (form.processing || !valid()) return

  again.value = next
  failed.value = false

  form
    .transform((data) => ({
      ...data,
      ...(creating.value ? {} : { contact_name: '', contact_email: '', contact_phone: '', people: [] }),
      next,
    }))
    .post('/anfragen', {
      onSuccess: (page) => {
        if (next) startNext(String(page.flash.captured))
      },
      onError: (errors) => {
        const target = firstStepWithError(errors)

        if (target === null) return
        focusError = true
        history.replaceState(history.state, '', urlOf(target))
        show(target)
      },
      onHttpException: (response) => {
        if (response.status === 403) forbidden.value = true
        else fail()
        return false
      },
      onNetworkError: () => {
        fail()
        return false
      },
    })
}

function startNext(captured: string) {
  const kept = {
    source: form.source,
    source_other: form.source_other,
    captured_via: form.captured_via,
    captured_via_other: form.captured_via_other,
  }

  form.reset()
  Object.assign(form, kept, { date: '' })
  form.defaults()
  contact.value = null
  creating.value = false
  term.value = ''
  nameTouched.value = false
  backdating.value = false
  reached.value = 1
  history.replaceState(history.state, '', urlOf(1))
  show(1)

  toast.success(t('leads.captured'), {
    action: { label: t('leads.openCaptured'), onClick: () => router.visit(`/anfragen/${captured}`) },
  })
}

const dirty = computed(() => form.isDirty || contact.value !== null || creating.value)
const leaveOpen = ref(false)
let leaveTo = ''
let leaving = false

const stopGuard = router.on('before', (event) => {
  const visit = event.detail.visit

  if (leaving || !dirty.value || visit.method !== 'get' || visit.url.pathname === location.pathname) return true

  leaveTo = visit.url.href
  leaveOpen.value = true
  return false
})
onUnmounted(stopGuard)

onBeforeUnmount(() => {
  if (leaving || form.processing || !dirty.value || location.pathname !== pathname) return

  kept = {
    data: JSON.parse(JSON.stringify(form.data())),
    contact: contact.value,
    creating: creating.value,
    term: term.value,
    nameTouched: nameTouched.value,
    backdating: backdating.value,
    reached: reached.value,
  }
})

useEventListener(window, 'beforeunload', (event: BeforeUnloadEvent) => {
  if (dirty.value && !leaving) event.preventDefault()
})

function discard() {
  leaving = true
  router.visit(leaveTo)
}

const ROW = 'flex w-full cursor-pointer flex-col items-start border-0 border-t border-rule bg-transparent px-3 py-2 text-left text-inherit first:border-t-0 hover:bg-muted'
</script>

<template>
  <AdminLayout active="anfragen">
    <FormShell :kicker="$t('board.title')" kicker-href="/anfragen" :title="$t('leads.createTitle')">
      <form class="flex max-w-[640px] flex-col gap-4" novalidate @submit.prevent="onSubmit" @keydown.enter="onEnter">
        <ol class="m-0 flex list-none flex-wrap items-center gap-4 p-0 max-[640px]:hidden" :aria-label="$t('leads.steps')">
          <li
            v-for="(label, index) in STEPS"
            :key="label"
            class="flex items-center gap-2 text-small"
            :class="index + 1 === step ? 'font-semibold text-foreground' : 'text-ink-2'"
            :aria-current="index + 1 === step ? 'step' : undefined"
          >
            <component
              :is="index + 1 < step ? 'button' : 'span'"
              :type="index + 1 < step ? 'button' : undefined"
              class="flex items-center gap-2 border-0 bg-transparent p-0 text-inherit"
              :class="index + 1 < step && 'cursor-pointer hover:text-foreground'"
              @click="index + 1 < step && back((index + 1) as Step)"
            >
              <span
                class="flex size-6 flex-none items-center justify-center rounded-full"
                :class="index + 1 === step ? 'bg-foreground text-background' : 'bg-sunk-2'"
              >
                <Check v-if="index + 1 < step" class="size-[14px]" aria-hidden="true" />
                <template v-else>{{ index + 1 }}</template>
              </span>
              {{ label }}
              <span v-if="index + 1 < step" class="sr-only">{{ $t('leads.stepDone') }}</span>
            </component>
          </li>
        </ol>
        <p class="m-0 hidden text-small text-ink-2 max-[640px]:block">
          {{ $t('leads.stepOf', { n: step, total: STEPS.length, title: STEPS[step - 1] }) }}
        </p>

        <Alert v-if="!online" variant="destructive">{{ $t('leads.offline') }}</Alert>

        <section ref="body" class="surface-card px-6 pb-6 max-[640px]:px-4" :aria-labelledby="headingId">
          <h2 :id="headingId" ref="heading" tabindex="-1" class="m-0 py-4 text-body font-semibold outline-none">
            {{ STEPS[step - 1] }}
          </h2>

          <!-- Space for the sticky bar below: a field taking focus scrolls clear of it.
               scale-ok: scroll margin, not spacing -->
          <div class="flex flex-col [&_:is(input,textarea,button)]:scroll-mb-[96px]">
            <template v-if="step === 1">
              <ContactTypeahead v-if="contact" v-model="contact" />

              <template v-else-if="!creating">
                <Field v-slot="{ id }" :label="$t('leads.contactSearch')" :error="form.errors.contact_name">
                  <Input
                    :id="id"
                    v-model="term"
                    type="search"
                    autocomplete="off"
                    :placeholder="$t('leads.contactSearchPlaceholder')"
                  />
                </Field>

                <p v-if="search.state.value === 'loading'" class="mt-2 mb-0 text-small text-ink-2" role="status">
                  {{ $t('leads.contactSearching') }}
                </p>
                <Alert v-else-if="search.state.value === 'failed'" class="mt-2" variant="destructive">
                  {{ $t('leads.contactSearchFailed') }}
                  <Button class="ml-auto" variant="outline" type="button" @click="search.retry()">{{ $t('leads.retry') }}</Button>
                </Alert>
                <ul v-else-if="search.results.value.length" class="m-0 mt-2 list-none overflow-hidden rounded-[6px] border border-line-hover p-0">
                  <li v-for="hit in search.results.value" :key="hit.id">
                    <button :class="ROW" type="button" @click="choose(hit)">
                      <span class="text-small font-semibold">{{ hit.name }}</span>
                      <span class="text-small text-muted-foreground">{{ hit.email }}</span>
                    </button>
                  </li>
                </ul>
                <p v-else-if="search.state.value === 'done'" class="mt-2 mb-0 text-small text-ink-2" role="status">
                  {{ $t('leads.contactNone', { term }) }}
                </p>

                <Button class="mt-4 self-start" variant="outline" type="button" @click="startCreating">
                  {{ $t('leads.contactNew') }}
                </Button>
              </template>

              <template v-else>
                <div class="flex flex-wrap gap-2 [&>*]:min-w-[148px] [&>*]:flex-1">
                  <Field v-slot="{ id }" :label="$t('leads.name')" :error="form.errors.contact_name">
                    <Input :id="id" v-model="form.contact_name" type="text" required />
                  </Field>
                  <Field v-slot="{ id }" :label="$t('leads.email')" :error="form.errors.contact_email">
                    <Input :id="id" v-model="form.contact_email" type="email" />
                  </Field>
                  <Field v-slot="{ id }" :label="$t('leads.phone')" :error="form.errors.contact_phone">
                    <Input :id="id" v-model="form.contact_phone" type="tel" />
                  </Field>
                </div>

                <Alert v-if="owner" class="mt-4">
                  {{ $t('leads.contactEmailTaken', { name: owner.name }) }}
                  <Button class="ml-auto" variant="outline" type="button" @click="choose(owner)">{{ $t('leads.contactTake') }}</Button>
                </Alert>

                <div v-if="similar.length" class="mt-4 flex flex-col gap-2">
                  <span class="text-small font-semibold text-faint">{{ $t('leads.contactSimilar') }}</span>
                  <ul class="m-0 list-none overflow-hidden rounded-[6px] border border-line-hover p-0">
                    <li v-for="hit in similar" :key="hit.id">
                      <button :class="ROW" type="button" @click="choose(hit)">
                        <span class="text-small font-semibold">{{ hit.name }}</span>
                        <span class="text-small text-muted-foreground">{{ hit.email }}</span>
                      </button>
                    </li>
                  </ul>
                </div>

                <div v-for="(person, index) in form.people" :key="keyOf(person)" class="mt-4 flex flex-wrap items-end gap-2 [&>[data-field]]:min-w-[148px] [&>[data-field]]:flex-1">
                  <Field v-slot="{ id }" :label="$t('leads.name')" :error="form.errors[`people.${index}.name`]">
                    <Input :id="id" v-model="person.name" type="text" required />
                  </Field>
                  <Field v-slot="{ id }" :label="$t('leads.email')" :error="form.errors[`people.${index}.email`]">
                    <Input :id="id" v-model="person.email" type="email" />
                  </Field>
                  <Field v-slot="{ id }" :label="$t('leads.phone')" :error="form.errors[`people.${index}.phone`]">
                    <Input :id="id" v-model="person.phone" type="tel" />
                  </Field>
                  <Button
                    variant="ghost"
                    type="button"
                    class="max-[640px]:h-11"
                    :aria-label="person.name.trim() ? $t('leads.removePerson', { name: person.name.trim() }) : $t('leads.removePersonN', { n: index + 1 })"
                    @click="removePerson(index)"
                  >{{ $t('common.remove') }}</Button>
                </div>

                <div class="mt-4 flex flex-wrap gap-2">
                  <Button ref="addPersonButton" variant="outline" type="button" @click="addPerson">{{ $t('leads.addPerson') }}</Button>
                  <Button variant="ghost" type="button" @click="searchExisting">{{ $t('leads.contactSearchExisting') }}</Button>
                </div>
              </template>
            </template>

            <template v-else-if="step === 2">
              <Field v-slot="{ id }" :label="$t('leads.projectName')" :error="form.errors.project_name">
                <Input :id="id" v-model="form.project_name" type="text" required @input="nameTouched = true" />
              </Field>

              <!-- Button rows instead of dropdowns: three to five values are hit
                   faster than a menu is opened. -->
              <ChoiceGroup
                v-model="form.type"
                class="mt-4"
                :label="$t('leads.type')"
                :options="types"
              />

              <Field
                v-if="form.type === CATCH_ALL"
                v-slot="{ id }"
                class="mt-2 max-w-[320px]"
                :error="form.errors.type_other"
              >
                <Input :id="id" v-model="form.type_other" type="text" :aria-label="$t('leads.type')" list="type-presets" />
                <datalist id="type-presets">
                  <option v-for="value in presets.type" :key="value" :value="value" />
                </datalist>
              </Field>

              <!-- C-25: was dieser Typ über den Namen hinaus mitbringt. -->
              <ProjectFields
                v-if="typeFields.length"
                v-model="form.fields"
                class="mt-4"
                editing
                :errors="form.errors"
                :fields="typeFields"
              />

              <Field v-slot="{ id }" class="mt-4 max-w-[280px] max-[640px]:max-w-none" :label="$t('leads.mainDate')" :hint="$t('leads.mainDateHint')" :error="form.errors.date">
                <DatePicker :id="id" v-model="form.date" />
              </Field>
              <ConflictNote :conflicts="conflicts" />

              <div class="mt-4 flex gap-2">
                <Field v-slot="{ id }" :label="$t('project.callTime')" :error="form.errors.call_time">
                  <TimePicker :id="id" v-model="form.call_time" />
                </Field>
                <Field
                  v-slot="{ id }"
                  :label="$t('project.endTime')"
                  :hint="endsNextDay(form.call_time, form.end_time) ? $t('leads.nextDay') : undefined"
                  :error="form.errors.end_time"
                >
                  <TimePicker :id="id" v-model="form.end_time" />
                </Field>
              </div>

              <div class="mt-4 flex flex-wrap gap-2 [&>*]:min-w-[148px] [&>*]:flex-1">
                <Field v-slot="{ id }" :label="$t('leads.venue')" :error="form.errors.venue_name">
                  <Input :id="id" v-model="form.venue_name" type="text" :placeholder="$t('leads.venuePlaceholder')" />
                </Field>
                <Field v-slot="{ id }" :label="$t('project.venueCity')" :error="form.errors.venue_city">
                  <Input :id="id" v-model="form.venue_city" type="text" />
                </Field>
              </div>
            </template>

            <template v-else>
              <p class="m-0 mb-4 text-small text-ink-2">{{ recap }}</p>

              <Field v-slot="{ id }" :label="$t('leads.inquiryText')" :error="form.errors.inquiry_text">
                <Textarea :id="id" v-model="form.inquiry_text" rows="8" />
              </Field>

              <!-- Statistik, keine Arbeit (#457): zuletzt und ohne Vorauswahl. -->
              <ChoiceGroup
                v-model="form.source"
                class="mt-4"
                :label="$t('leads.source')"
                :options="sources"
              />

              <Field
                v-if="form.source === CATCH_ALL"
                v-slot="{ id }"
                class="mt-2 max-w-[320px]"
                :error="form.errors.source_other"
              >
                <Input :id="id" v-model="form.source_other" type="text" :aria-label="$t('leads.source')" list="source-presets" />
                <datalist id="source-presets">
                  <option v-for="value in presets.source" :key="value" :value="value" />
                </datalist>
              </Field>

              <!-- CaptureChannel without web_form: what somebody types in here did
                   not arrive through the form. The controller filters it. -->
              <ChoiceGroup
                v-model="form.captured_via"
                class="mt-4"
                :label="$t('leads.capturedVia')"
                :options="channels"
              />

              <Field
                v-if="form.captured_via === CATCH_ALL"
                v-slot="{ id }"
                class="mt-2 max-w-[320px]"
                :error="form.errors.captured_via_other"
              >
                <Input :id="id" v-model="form.captured_via_other" type="text" :aria-label="$t('leads.capturedVia')" list="channel-presets" />
                <datalist id="channel-presets">
                  <option v-for="value in presets.channel" :key="value" :value="value" />
                </datalist>
              </Field>

              <Field
                v-if="backdating"
                v-slot="{ id }"
                class="mt-4 max-w-[220px]"
                :label="$t('leads.capturedAt')"
                :error="form.errors.captured_at"
              >
                <DatePicker :id="id" v-model="form.captured_at" />
              </Field>

              <div v-else class="mt-4">
                <div class="text-small font-semibold text-faint">{{ $t('leads.capturedAt') }}</div>
                <div class="mt-2 flex items-center gap-2 text-body">
                  {{ capturedAtLabel }}
                  <Button variant="ghost" type="button" @click="backdating = true">{{ $t('common.edit') }}</Button>
                </div>
              </div>
            </template>
          </div>
        </section>

        <Alert v-if="failed" variant="destructive">
          {{ $t('leads.failed') }}
          <Button ref="retryButton" class="ml-auto" variant="outline" type="button" @click="create(again)">{{ $t('leads.retry') }}</Button>
        </Alert>
        <Alert v-if="forbidden" variant="destructive">
          {{ $t('leads.forbidden') }}
          <Button :as="Link" class="ml-auto" variant="outline" href="/anfragen">{{ $t('leads.toBoard') }}</Button>
        </Alert>

        <div
          class="sticky bottom-0 z-10 flex flex-wrap items-center gap-2 border-t border-rule bg-paper py-4 max-[640px]:bottom-[calc(3.5rem+env(safe-area-inset-bottom))]"
        >
          <Button :as="Link" variant="ghost" href="/anfragen">{{ $t('common.cancel') }}</Button>
          <div class="ml-auto flex flex-wrap justify-end gap-2">
            <Button v-if="step > 1" variant="outline" type="button" @click="back((step - 1) as Step)">{{ $t('common.back') }}</Button>
            <Button v-if="step < 3" type="submit">{{ $t('leads.next') }}</Button>
            <template v-else>
              <Button variant="secondary" type="button" :disabled="form.processing || !online" @click="create(true)">
                {{ form.processing && again ? $t('leads.submitting') : $t('leads.submitAndNext') }}
              </Button>
              <Button type="submit" :disabled="form.processing || !online">
                {{ form.processing && !again ? $t('leads.submitting') : $t('leads.submit') }}
              </Button>
            </template>
          </div>
        </div>
      </form>

      <AlertDialog v-model:open="leaveOpen">
        <AlertDialogContent>
          <AlertDialogHeader>
            <AlertDialogTitle>{{ $t('leads.leaveTitle') }}</AlertDialogTitle>
            <AlertDialogDescription>{{ $t('leads.leaveBody') }}</AlertDialogDescription>
          </AlertDialogHeader>
          <AlertDialogFooter>
            <AlertDialogAction tone="destructive" @click="discard">{{ $t('leads.discard') }}</AlertDialogAction>
            <AlertDialogCancel>{{ $t('leads.keepEditing') }}</AlertDialogCancel>
          </AlertDialogFooter>
        </AlertDialogContent>
      </AlertDialog>
    </FormShell>
  </AdminLayout>
</template>
