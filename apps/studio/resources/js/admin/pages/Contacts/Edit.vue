<script setup lang="ts">
import { computed, onUnmounted, reactive, ref, watch } from 'vue'
import { Link, router, useForm } from '@inertiajs/vue3'
import AdminLayout from '@/admin/layouts/AdminLayout.vue'
import ContactQueue from '@/admin/components/crm/ContactQueue.vue'
import ContactMergeDialog from '@/admin/components/crm/ContactMergeDialog.vue'
import ContactPortalFields from '@/admin/components/crm/ContactPortalFields.vue'
import ContactSocialProfiles from '@/admin/components/crm/ContactSocialProfiles.vue'
import Page from '@/ui/page/Page.vue'
import PageHead from '@/ui/page/PageHead.vue'
import SaveState from '@/ui/page/SaveState.vue'
import { changedKeys, debounced, saveState } from '@/admin/lib/autosave'
import Panel from '@/admin/components/crm/Panel.vue'
import Metric from '@/admin/components/crm/Metric.vue'
import { Button } from '@/ui/button'
import { Checkbox } from '@/ui/checkbox'
import { completeTask } from '@/admin/lib/undoable'
import { Field } from '@/ui/field'
import { Input } from '@/ui/input'
import { Textarea } from '@/ui/textarea'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/ui/select'
import { AlertDialog, AlertDialogAction, AlertDialogCancel, AlertDialogContent, AlertDialogDescription, AlertDialogFooter, AlertDialogHeader, AlertDialogTitle, AlertDialogTrigger } from '@/ui/alert-dialog'
import { formatEuros, formatEurosRounded } from '@/lib/money'
import { useI18n } from 'vue-i18n'
import { MAX_DOTS, type Tone } from '@/admin/lib/metricDots'
import { filledProfiles, withOpenRow } from '@/admin/lib/socialProfile'
import { Mail, Phone } from 'lucide-vue-next'
import { toast } from 'vue-sonner'
import { shortDate } from '@/admin/lib/dates'
import { roleLabel } from '@/admin/lib/roles'
import LegacyDocumentSection from '@/admin/components/document/LegacyDocumentSection.vue'

const csrf = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? ''

/*
 * Vier Reiter statt eines langen Blatts. Der Zustand liegt hier und nicht in
 * der URL: alle vier lesen aus derselben Antwort, ein Wechsel ist keine neue
 * Frage an den Server.
 */
/*
 * Der einzelne Vorschlag. Das Regal am Paket sieht jeder Bestandskunde
 * gleich; hier steht, was jemand über diese eine Kundenbeziehung geschrieben
 * hat. Ein Paket höchstens einmal — der Server macht daraus ein
 * updateOrCreate, das Formular trägt deshalb auch das Ändern.
 */
const suggestion = useForm({ package: '', note: '' })

function editSuggestion(row: { package: string; note: string | null }) {
  suggestion.package = row.package
  suggestion.note = row.note ?? ''
}

function saveSuggestion() {
  suggestion.post(`/kontakte/${props.contact.id}/leistungen`, {
    preserveScroll: true,
    onSuccess: () => suggestion.reset(),
  })
}

function recordConsent(purpose: string, status: string) {
  router.post(`/kontakte/${props.contact.id}/einwilligungen`, { purpose, status }, { preserveScroll: true })
}

function removeSuggestion(id: string) {
  router.delete(`/kontakte/${props.contact.id}/leistungen/${id}`, { preserveScroll: true })
}

const TABS = ['overview', 'bookings', 'correspondence', 'portal'] as const

const openInquiries = computed(() => props.projects.filter((project) => project.open))
const tab = ref<(typeof TABS)[number]>('overview')

const props = defineProps<{
  contacts: App.Crm.Data.ContactRowData[]
  contact: App.Crm.Data.ContactSuggestionData
  billingAddress: { street: string | null; postcode: string | null; city: string | null }
  socialProfiles: { platform: string; value: string }[]
  consents: { purpose: string; label: string; status: string | null; line: string | null }[]
  socialPlatforms: { value: string; label: string }[]
  correspondence: App.Engagement.Data.MessageData[]
  uploads: App.Documents.Data.LegacyDocumentData[] | null
  imports: App.Payments.Data.InvoiceRowData[] | null
  openInvoices: App.Payments.Data.InvoiceRowData[]
  openTasks: App.Crm.Data.TaskRowData[]
  nextShoot: { date: string; title: string; projectId: string; projectName: string } | null
  projects: { id: string; name: string; role: string; date: string | null; value: number | null; booked: boolean; open: boolean; quote: { status: string; total: number } | null }[]
  galleries: {
    id: string
    title: string | null
    expiresAt: string | null
    assetCount: number
    openedOn: string | null
  }[]
  connected: { id: string; name: string; role: string | null }[]
  portalAccessRevokedAt: string | null
  canRevokePortalAccess: boolean
  usableDeepLinks: number
  canSendPortalAccess: boolean
  dsgvoErasedAt: string | null
  canManageDsgvo: boolean
  keptTitles: { id: string; name: string }[]
  dsgvoRequests: { id: string; kind: string; requestedAt: string }[]
  portalDefaults: Record<string, string | boolean | null>
  portalOverrides: Record<string, string | boolean>
  canPreviewPortal: boolean
  suggestions: {
    id: string
    package: string
    name: string
    note: string | null
    author: string | null
    suggestedOn: string | null
    live: boolean
  }[]
  offerablePackages: { id: string; name: string; price: number | null; priceMode: string; requiresDate: boolean }[]
  portalLogins: { count: number; firstAt: string | null; lastAt: string | null }
}>()

const { t } = useI18n()

const serverValues = (): Record<string, unknown> => ({
  name: props.contact.name,
  email: props.contact.email ?? '',
  phone: props.contact.phone ?? '',
  street: props.billingAddress.street ?? '',
  postcode: props.billingAddress.postcode ?? '',
  city: props.billingAddress.city ?? '',
  social_profiles: props.socialProfiles.map((profile) => ({ ...profile })),
})

const saved = reactive(serverValues())

const form = useForm({
  ...(serverValues() as { name: string; email: string; phone: string; street: string; postcode: string; city: string }),
  social_profiles: withOpenRow(props.socialProfiles.map((profile) => ({ ...profile }))),
})

// The confirm is worded to the one thing this button changes: every project
// this contact can reach in the portal, not one of them — the opposite scope
// from a project's own "hide from portal" control. It lives in the template
// now as an AlertDialog, which is the same guard the native confirm() was,
// minus a browser chrome nobody could style or translate.
function revokePortalAccess() {
  router.post(`/kontakte/${props.contact.id}/portal-zugang/widerruf`)
}

function revokeDeepLinks() {
  router.post(`/kontakte/${props.contact.id}/mail-links/sperren`)
}

// Irreversible, and named as such — the same worded-to-the-scope guard
// revokePortalAccess uses above, and the only one that takes the accent
// button, because it is the only one that cannot be undone.
const PORTAL_BOOLEAN_KEYS = new Set([
  'portal_visible',
  'accept_quotes',
  'sign_contracts',
  'payment_status',
  'gallery_downloads',
  'gallery_lists',
  'gallery_comments',
  'offers',
])

const PORTAL_CONTROL_KEYS = [
  'portal_visible',
  'accept_quotes',
  'sign_contracts',
  'payment_status',
  'messaging_mode',
  'gallery_downloads',
  'gallery_lists',
  'gallery_comments',
  'offers',
] as const

type PortalControlKey = (typeof PORTAL_CONTROL_KEYS)[number]

const portalValues = () => ({
  // On means every booking captured for this contact is born visible; the
  // switch on a single project still overrides it afterwards.
  portal_visible: asChoice(props.portalOverrides.portal_visible),
  accept_quotes: asChoice(props.portalOverrides.accept_quotes),
  sign_contracts: asChoice(props.portalOverrides.sign_contracts),
  payment_status: asChoice(props.portalOverrides.payment_status),
  messaging_mode: (props.portalOverrides.messaging_mode as string) ?? '',
  gallery_downloads: asChoice(props.portalOverrides.gallery_downloads),
  gallery_lists: asChoice(props.portalOverrides.gallery_lists),
  gallery_comments: asChoice(props.portalOverrides.gallery_comments),
  offers: asChoice(props.portalOverrides.offers),
  welcome_inquiry: (props.portalOverrides.welcome_inquiry as string) ?? '',
  welcome_active: (props.portalOverrides.welcome_active as string) ?? '',
  welcome_done: (props.portalOverrides.welcome_done as string) ?? '',
})

const confirmedPortal = ref(portalValues())
const portal = useForm(portalValues())
const portalSaveError = ref<string | null>(null)
const failedPortalControls = ref<Partial<Record<PortalControlKey, string>> | null>(null)

function asChoice(value: string | boolean | undefined) {
  return value === undefined ? '' : value ? '1' : '0'
}

function failPortal(attempted: ReturnType<typeof portalValues>, message: string) {
  failedPortalControls.value = Object.fromEntries(
    PORTAL_CONTROL_KEYS.map((key) => [key, attempted[key]]),
  ) as Record<PortalControlKey, string>

  for (const key of PORTAL_CONTROL_KEYS) {
    portal[key] = confirmedPortal.value[key]
  }

  portalSaveError.value = message
}

function savePortal() {
  const attempted = { ...portal.data() }
  portalSaveError.value = null
  portal.clearErrors()

  portal
    .transform((data) => Object.fromEntries(
      Object.entries(data).map(([key, value]) => [
        key,
        value === ''
          ? null
          : PORTAL_BOOLEAN_KEYS.has(key)
            ? value === '1'
            : value,
      ]),
    ))
    .patch(`/kontakte/${props.contact.id}/portal`, {
      preserveScroll: true,
      onSuccess: () => {
        portalSaveError.value = null
        failedPortalControls.value = null
        confirmedPortal.value = Object.fromEntries(
          Object.entries(attempted).map(([key, value]) => [key, value.trim()]),
        ) as ReturnType<typeof portalValues>
      },
      onError: (errors) => {
        failPortal(attempted, Object.values(errors)[0] ?? t('contacts.portalSaveFailed'))
      },
      onHttpException: () => {
        failPortal(attempted, t('contacts.portalSaveFailed'))

        return false
      },
      onNetworkError: () => {
        failPortal(attempted, t('contacts.portalSaveOffline'))

        return false
      },
    })
}

function retryPortalSave() {
  if (failedPortalControls.value) {
    for (const key of PORTAL_CONTROL_KEYS) {
      if (failedPortalControls.value[key] !== undefined) {
        portal[key] = failedPortalControls.value[key]!
      }
    }
  }

  savePortal()
}

watch(() => props.portalOverrides, () => {
  const next = portalValues()
  const dirty = changedKeys<Record<string, string>>(confirmedPortal.value, portalPayload())

  for (const key of Object.keys(next) as (keyof ReturnType<typeof portalValues>)[]) {
    if (!dirty.includes(key)) {
      portal[key] = next[key]
    }
  }

  confirmedPortal.value = next
})

function day(iso: string | null) {
  return iso ? shortDate(iso) : '—'
}

function time(iso: string) {
  return new Date(iso).toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' })
}

function lastSeenDay(iso: string) {
  const seen = new Date(iso)

  return seen.toDateString() === new Date().toDateString() ? t('contacts.portalToday') : day(iso)
}

// Was dieser Kunde unter „Weitere Leistungen" vorfindet: das Regal des
// Studios, und dazu, wo einer hängt, der Satz, den jemand für ihn
// geschrieben hat. Ein Vorschlag auf eine zurückgezogene Leistung steht
// unten weiter — sonst verschwände er, ohne entfernt worden zu sein.
const offerRows = computed(() => {
  const shelf = props.offerablePackages.map((one) => ({
    id: one.id,
    name: one.name,
    terms: [priceLabel(one), one.requiresDate ? t('packages.portalWithDate') : t('packages.portalWithoutDate')].join(' · '),
    suggestion: props.suggestions.find((row) => row.package === one.id) ?? null,
  }))

  const withdrawn = props.suggestions
    .filter((row) => !row.live)
    .map((row) => ({ id: row.package, name: row.name, terms: '', suggestion: row }))

  return [...shelf, ...withdrawn]
})

// Ein Punkt ist eine Anmeldung. Die genaue Zahl steht darunter im Satz, also
// braucht die Reihe die Überzähligen nicht auch noch anzuschreiben.
const loginDots = computed<Tone[]>(() => Array(Math.min(props.portalLogins.count, MAX_DOTS)).fill('on'))

function priceLabel(one: { price: number | null; priceMode: string }) {
  if (one.priceMode === 'on_request') {
    return t('packages.priceOnRequest')
  }

  const price = formatEurosRounded(one.price ?? 0)

  return one.priceMode === 'from' ? t('packages.priceFromValue', { price }) : price
}

const merging = ref(false)
const fields = form as unknown as Record<string, unknown>
const payload = (): Record<string, unknown> => ({ ...form.data(), social_profiles: filledProfiles(form.social_profiles) })

// Keys the person edited since they were last sent. A key that failed
// validation drops out, so it cannot block the next field's save.
const edited = new Set<string>()
let focused: string | null = null

// The server trims what it stores, so an untrimmed greeting is not a change.
const portalPayload = () => Object.fromEntries(Object.entries(portal.data()).map(([key, value]) => [key, value.trim()]))

const state = computed(() => saveState([{
  processing: form.processing,
  hasErrors: form.hasErrors,
  isDirty: changedKeys(saved, payload()).length > 0,
}, {
  processing: portal.processing,
  hasErrors: portal.hasErrors || portalSaveError.value !== null,
  isDirty: changedKeys<Record<string, string>>(confirmedPortal.value, portalPayload()).length > 0,
}]))

function take(withEmail: boolean) {
  const now = payload()
  const keys = changedKeys(saved, now).filter((key) => edited.has(key) && (withEmail || key !== 'email'))
  keys.forEach((key) => edited.delete(key))

  return Object.fromEntries(keys.map((key) => [key, now[key]]))
}

// Email waits for blur or Enter: every prefix of an address would otherwise
// write an audit row and can hit the unique index.
function save(withEmail = false) {
  autosave.cancel()
  const data = take(withEmail)

  if (Object.keys(data).length === 0) return

  form.transform(() => data).patch(`/kontakte/${props.contact.id}`, {
    preserveScroll: true,
    preserveState: true,
    only: ['contact', 'contacts', 'billingAddress', 'socialProfiles'],
  })
}

const autosave = debounced(save, 600)

// An Inertia visit would be cancelled by the navigation it precedes.
function leave() {
  autosave.cancel()
  const data = take(true)

  if (Object.keys(data).length === 0) return

  fetch(`/kontakte/${props.contact.id}`, {
    method: 'PATCH',
    keepalive: true,
    redirect: 'manual',
    credentials: 'same-origin',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf },
    body: JSON.stringify(data),
  })
}

const stopBefore = router.on('before', (event) => {
  if (event.detail.visit.url.pathname !== window.location.pathname) leave()
})
window.addEventListener('pagehide', leave)
onUnmounted(() => {
  stopBefore()
  window.removeEventListener('pagehide', leave)
})

for (const key of Object.keys(saved)) {
  watch(() => JSON.stringify(payload()[key]), () => {
    if (!changedKeys(saved, payload()).includes(key)) return

    edited.add(key)

    if (key !== 'email') autosave()
  })
}

// Concurrent changes reach the form through the live props; a field with
// unsent edits or focus keeps what the person sees.
watch(() => [props.contact, props.billingAddress, props.socialProfiles], () => {
  const next = serverValues()
  const dirty = changedKeys(saved, payload())

  for (const key of Object.keys(next)) {
    if (key === focused) continue

    if (!dirty.includes(key)) {
      fields[key] = key === 'social_profiles' ? withOpenRow(next[key] as { platform: string; value: string }[]) : next[key]
    }

    saved[key] = next[key]
  }
})

function focusIn(event: FocusEvent) {
  const id = (event.target as HTMLElement).id

  focused = id.startsWith('c-profile') ? 'social_profiles' : id.slice(2)
}

function focusOut(event: FocusEvent) {
  focused = null

  if ((event.target as HTMLElement).id === 'c-email') save(true)
}

function eraseDsgvoData() {
  router.post(`/kontakte/${props.contact.id}/dsgvo/loeschen`, {}, { onError: (errors) => void toast.error(errors.erase) })
}
</script>

<template>
  <AdminLayout active="kontakte">
    <!-- C-18 (#254): built like a contact card. The sheet holds what the
         person is, each field saved where it stands; the trace holds what the
         studio has switched on for them. -->
    <Page>
      <template #left>
        <ContactQueue :contacts="contacts" :active-id="contact.id" />
      </template>

      <main data-tokens class="min-w-0 flex-1 overflow-y-auto pb-8">
        <PageHead :kicker="$t('contacts.title')" kicker-href="/kontakte" :title="contact.name">
          <div class="ml-auto flex items-center gap-2">
            <Button v-if="canManageDsgvo && !dsgvoErasedAt" type="button" variant="outline" @click="merging = true">
              {{ $t('contacts.merge') }}
            </Button>
            <SaveState :state="state" />
          </div>
        </PageHead>

        <ContactMergeDialog
          v-model:open="merging"
          :id="contact.id"
          :sheet="{ name: contact.name, email: contact.email, phone: contact.phone, ...billingAddress }"
        />

        <!-- Dieselbe Reiterspur wie im Auftrag (ProjectShell). -->
        <div class="mx-6 mt-4 flex max-w-full overflow-x-auto text-small font-semibold border-b border-rule [scrollbar-width:none]">
          <button
            v-for="key in TABS"
            :key="key"
            class="min-h-10 flex-none cursor-pointer border-0 bg-transparent px-3 whitespace-nowrap"
            :class="tab === key ? 'font-semibold text-foreground [background:linear-gradient(var(--ink),var(--ink))_bottom/100%_2px_no-repeat]' : 'text-ink-2 hover:text-foreground'"
            :aria-current="tab === key ? 'page' : undefined"
            type="button"
            @click="tab = key"
          >
            {{ $t(`contacts.tab.${key}`) }}
          </button>
        </div>

        <div class="px-6 pt-6">
          <!-- Nur der Portal-Reiter hat eine zweite Spalte und braucht das
               volle Maß der Fallseite; die übrigen bleiben auf Lesebreite. -->
          <div :class="tab === 'portal' ? 'max-w-[1100px]' : 'max-w-[760px]'">
            <div v-if="tab === 'overview'">
              <div class="mb-6 flex gap-2">
                <a
                  v-if="contact.phone"
                  class="inline-flex items-center gap-2 rounded-[var(--r-sm)] bg-action px-4 py-2 text-small text-action-foreground no-underline"
                  :href="`tel:${contact.phone}`"
                >
                  {{ $t('contacts.call') }}
                </a>
                <a
                  v-if="contact.email"
                  class="inline-flex items-center gap-2 rounded-[var(--r-sm)] bg-sunk px-4 py-2 text-small text-foreground no-underline hover:bg-sunk-2"
                  :href="`mailto:${contact.email}`"
                >
                  {{ $t('contacts.email') }}
                </a>
              </div>

              <section v-if="openInvoices.length" class="mb-6">
                <h2 class="mt-0 mb-4 text-small  font-semibold text-ink-2">
                  {{ $t('contacts.openInvoices') }}
                </h2>
                <div
                  v-for="invoice in openInvoices"
                  :key="invoice.id"
                  class="flex items-center gap-4 py-2 border-t border-rule first-of-type:border-t-0"
                >
                  <Link class="text-body font-semibold no-underline hover:underline" :href="`/rechnungen/${invoice.id}`">{{ invoice.number }}</Link>
                  <span class="text-small tabular-nums" :class="invoice.status === 'overdue' ? 'text-destructive' : 'text-ink-2'">{{ day(invoice.dueOn) }}</span>
                  <span class="ml-auto text-body tabular-nums">{{ formatEuros(invoice.openAmount) }}</span>
                </div>
              </section>

              <section v-if="openTasks.length" class="mb-6">
                <h2 class="mt-0 mb-4 text-small  font-semibold text-ink-2">
                  {{ $t('contacts.openTasks') }}
                </h2>
                <div
                  v-for="task in openTasks"
                  :key="task.id"
                  class="flex items-center gap-4 py-2 border-t border-rule first-of-type:border-t-0"
                >
                  <Checkbox :model-value="false" :aria-label="$t('project.taskComplete')" @update:model-value="completeTask(task, { done: $t('common.done'), undo: $t('common.undo') })" />
                  <span class="min-w-0 flex-1 truncate text-body">{{ task.title }}</span>
                  <span class="text-small tabular-nums" :class="task.isOverdue ? 'text-destructive' : 'text-ink-2'">{{ task.dueOn ? day(task.dueOn) : task.dueAnchorLabel }}</span>
                </div>
              </section>

              <section v-if="nextShoot" class="mb-6">
                <h2 class="mt-0 mb-4 text-small  font-semibold text-ink-2">
                  {{ $t('contacts.nextShoot') }}
                </h2>
                <div class="flex items-center gap-4">
                  <span class="text-body tabular-nums">{{ day(nextShoot.date) }}</span>
                  <span class="text-body">{{ nextShoot.title }}</span>
                  <Link class="ml-auto text-small no-underline hover:underline" :href="`/auftraege/${nextShoot.projectId}`">{{ nextShoot.projectName }}</Link>
                </div>
              </section>

              <form class="mb-6 flex flex-col gap-4" @focusin="focusIn" @focusout="focusOut" @submit.prevent="save(true)">
                <Field id="c-name" :label="$t('contacts.name')" :error="form.errors.name">
                  <Input id="c-name" v-model="form.name" type="text" />
                </Field>
                <Field id="c-phone" :label="$t('contacts.phone')" :error="form.errors.phone">
                  <div class="flex items-center gap-2">
                    <Input id="c-phone" v-model="form.phone" class="flex-1" type="tel" autocomplete="tel" />
                    <a v-if="saved.phone" class="inline-flex p-2 text-ink-2 hover:text-foreground" :href="`tel:${saved.phone}`" :aria-label="$t('contacts.call')"><Phone class="size-4" /></a>
                  </div>
                </Field>
                <Field id="c-email" :label="$t('contacts.email')" :error="form.errors.email">
                  <div class="flex items-center gap-2">
                    <Input id="c-email" v-model="form.email" class="flex-1" type="email" autocomplete="email" />
                    <a v-if="saved.email" class="inline-flex p-2 text-ink-2 hover:text-foreground" :href="`mailto:${saved.email}`" :aria-label="$t('contacts.email')"><Mail class="size-4" /></a>
                  </div>
                </Field>
                <Field id="c-street" :label="$t('contacts.street')" :error="form.errors.street">
                  <Input id="c-street" v-model="form.street" type="text" autocomplete="street-address" />
                </Field>
                <Field id="c-postcode" :label="$t('contacts.postcode')" :error="form.errors.postcode">
                  <Input id="c-postcode" v-model="form.postcode" type="text" autocomplete="postal-code" />
                </Field>
                <Field id="c-city" :label="$t('contacts.city')" :error="form.errors.city">
                  <Input id="c-city" v-model="form.city" type="text" autocomplete="address-level2" />
                </Field>
                <ContactSocialProfiles :profiles="form.social_profiles" :platforms="socialPlatforms" :errors="form.errors" />
              </form>

              <section v-if="openInquiries.length" class="mb-6">
                <h2 class="mt-0 mb-4 text-small  font-semibold text-ink-2">
                  {{ $t('contacts.openInquiries') }}
                </h2>
                <div
                  v-for="project in openInquiries"
                  :key="project.id"
                  class="flex items-center gap-4 py-2 border-t border-rule first-of-type:border-t-0"
                >
                  <div>
                    <div class="text-body  font-semibold  tabular-nums">
                      <Link class="no-underline hover:underline" :href="`/anfragen/${project.id}`">{{ project.name }}</Link>
                    </div>
                    <div v-if="project.quote" class="mt-px text-small text-ink-2">
                      {{ $t(`contacts.quoteStatus.${project.quote.status}`) }} · {{ formatEurosRounded(project.quote.total) }}
                    </div>
                  </div>
                </div>
              </section>

              <section v-if="connected.length" class="mb-6">
                <h2 class="mt-0 mb-4 text-small  font-semibold text-ink-2">
                  {{ $t('contacts.connected') }}
                </h2>

              <div
                v-for="person in connected"
                :key="person.id"
                class="py-2 border-t border-rule first:border-t-0"
              >
                <Link class="text-small font-semibold " :href="`/kontakte/${person.id}`">
                  {{ person.name }}
                </Link>
                <div v-if="person.role" class="mt-px text-small text-ink-2">
                  {{ roleLabel(person.role) }}
                </div>
              </div>
              </section>
              <section class="mb-6">
                <h2 class="mt-0 mb-4 text-small  font-semibold text-ink-2">
                  {{ $t('contacts.consents') }}
                </h2>
                <div v-for="consent in consents" :key="consent.purpose" class="flex items-center gap-4 py-2 border-t border-rule first:border-t-0">
                  <div class="min-w-0 flex-1">
                    <div class="text-body">{{ consent.label }}</div>
                    <div v-if="consent.line" class="mt-px text-small text-ink-2">{{ consent.line }}</div>
                  </div>
                  <Select :model-value="consent.status ?? undefined" @update:model-value="(v) => recordConsent(consent.purpose, String(v))">
                    <SelectTrigger class="w-48" :aria-label="consent.label"><SelectValue :placeholder="$t('contacts.consentRecord')" /></SelectTrigger>
                    <SelectContent>
                      <SelectItem v-for="status in ['granted', 'objected']" :key="status" :value="status">{{ $t(`contacts.consentStatus.${status}`) }}</SelectItem>
                    </SelectContent>
                  </Select>
                </div>
              </section>
              <section v-if="canManageDsgvo" class="mb-6">
                <h2 class="mt-0 mb-4 text-small  font-semibold text-ink-2">
                  {{ $t('contacts.dsgvo') }}
                </h2>

              <!-- P-05 (#224): what the client asked for from the portal, beside
                   the two actions that answer it. -->
              <div
                v-for="request in dsgvoRequests"
                :key="request.id"
                class="py-2 border-t border-rule first:border-t-0"
              >
                <div class="mt-px text-small text-due">
                  {{ $t(`contacts.dsgvoRequested.${request.kind}`, { date: day(request.requestedAt) }) }}
                </div>
              </div>

              <p v-if="dsgvoErasedAt" class="mt-px text-small text-ink-2">
                {{ $t('contacts.dsgvoErased', { date: day(dsgvoErasedAt) }) }}
              </p>
              <template v-else>
                <Button
                  as="a"
                  :href="`/kontakte/${contact.id}/dsgvo/export`"
                  variant="secondary"
                >
                  {{ $t('contacts.dsgvoExport') }}
                </Button>

                <AlertDialog>
                  <AlertDialogTrigger as-child>
                    <Button class="ml-2" type="button" variant="secondary">
                      {{ $t('contacts.dsgvoErase') }}
                    </Button>
                  </AlertDialogTrigger>
                  <AlertDialogContent>
                    <AlertDialogHeader>
                      <AlertDialogTitle>{{ $t('contacts.dsgvoEraseConfirm', { name: contact.name }) }}</AlertDialogTitle>
                      <!-- connected: somebody else shares a project, so that project stays -->
                      <AlertDialogDescription v-if="connected.length" as="div">
                        {{ $t('contacts.shareAddressesEnd') }}
                        <div v-if="keptTitles.length" class="mt-4">
                          {{ $t('contacts.dsgvoKeptTitles', { name: contact.name }) }}
                          <ul class="mt-2">
                            <li v-for="project in keptTitles" :key="project.id">{{ project.name }}</li>
                          </ul>
                        </div>
                      </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                      <!-- the accent fill is reserved for the one action here
                           that cannot be taken back -->
                      <AlertDialogAction tone="destructive" @click="eraseDsgvoData">
                        {{ $t('contacts.dsgvoErase') }}
                      </AlertDialogAction>
                      <AlertDialogCancel>{{ $t('common.cancel') }}</AlertDialogCancel>
                    </AlertDialogFooter>
                  </AlertDialogContent>
                </AlertDialog>
              </template>
              </section>
            </div>

            <div v-else-if="tab === 'bookings'">
              <!-- Two sections, never one list: a project is an order with money
                   and dates, a gallery a delivery with an expiry. -->
              <section v-if="projects.length" class="mb-6">
                <h2 class="mt-0 mb-4 text-small  font-semibold text-ink-2">
                  {{ $t('contacts.projects') }}
                </h2>
                <div
                  v-for="project in projects"
                  :key="project.id"
                  class="flex items-center gap-4 py-2 border-t border-rule first-of-type:border-t-0"
                >
                  <div>
                    <div class="text-body  font-semibold  tabular-nums">
                      <Link class="no-underline hover:underline" :href="`/auftraege/${project.id}`">{{ project.name }}</Link>
                    </div>
                    <div class="mt-px text-small text-ink-2">
                      {{ roleLabel(project.role) }}
                      <template v-if="project.date"> · {{ day(project.date) }}</template>
                    </div>
                  </div>
                  <span v-if="project.value" class="ml-auto text-small text-ink-2">
                    {{ formatEurosRounded(project.value) }}
                  </span>
                </div>
              </section>

              <section v-if="galleries.length" class="mb-6">
                <h2 class="mt-0 mb-4 text-small  font-semibold text-ink-2">
                  {{ $t('contacts.galleries') }}
                </h2>
                <div
                  v-for="gallery in galleries"
                  :key="gallery.id"
                  class="flex items-center gap-4 py-2 border-t border-rule first-of-type:border-t-0"
                >
                  <div>
                    <div class="text-body  font-semibold  tabular-nums">
                      <Link class="no-underline hover:underline" :href="`/galerien/${gallery.id}`">{{ gallery.title ?? '—' }}</Link>
                    </div>
                    <div class="mt-px text-small text-ink-2">
                      {{ $t('contacts.assetCount', gallery.assetCount) }}
                      ·
                      {{ gallery.openedOn ? $t('contacts.openedOn', { date: day(gallery.openedOn) }) : $t('contacts.notOpened') }}
                    </div>
                  </div>
                  <span v-if="gallery.expiresAt" class="ml-auto text-small text-ink-2">
                    {{ $t('contacts.expiresOn', { date: day(gallery.expiresAt) }) }}
                  </span>
                </div>
              </section>

              <LegacyDocumentSection v-if="uploads && imports" :uploads="uploads" :imports="imports" :contact-id="contact.id" :projects="projects" />
            </div>

            <div v-else-if="tab === 'correspondence'">
              <!-- E-11: what the studio has actually said to this person, across
                   every project. A thread only ever knows its own project, so this
                   is the one screen that can answer the question at all. -->
              <section v-if="correspondence.length" class="mb-6">
                <h2 class="mt-0 mb-4 text-small  font-semibold text-ink-2">
                  {{ $t('contacts.correspondence') }}
                </h2>
                <div
                  v-for="message in correspondence"
                  :key="message.id"
                  class="py-3 border-t border-rule first-of-type:border-t-0"
                >
                  <div class="flex items-baseline gap-2">
                    <span class="text-small font-semibold ">{{ message.author }}</span>
                    <span class="ml-auto text-small tabular-nums text-ink-2">
                      {{ day(message.sentAt) }}
                      <template v-if="message.projectName">
                        ·
                        <Link class="no-underline hover:underline" :href="`/auftraege/${message.projectId}/nachrichten`">{{ message.projectName }}</Link>
                      </template>
                      <template v-if="message.deliveryState === 'failed'"> · {{ $t('contacts.deliveryFailed') }}</template>
                    </span>
                  </div>
                  <div class="mt-1 max-w-[68ch] text-body">{{ message.body }}</div>
                </div>
              </section>
            </div>

            <div v-else-if="tab === 'portal'" class="flex items-start gap-6 max-[1180px]:flex-col">
              <div class="min-w-0 flex-1 space-y-6">
                <div
                  v-if="portalSaveError"
                  role="alert"
                  class="flex items-center justify-between gap-4 rounded-[var(--r-sm)] border border-destructive/30 bg-late-bg px-4 py-2 text-small text-destructive"
                >
                  <span>{{ portalSaveError }}</span>
                  <Button type="button" variant="outline" :disabled="portal.processing" @click="retryPortalSave">
                    {{ $t('contacts.portalSaveRetry') }}
                  </Button>
                </div>

                <Panel :title="$t('portalSettings.welcomeSection')">
                  <ContactPortalFields group="welcome" :portal="portal" :defaults="portalDefaults" @change="savePortal" />
                </Panel>

                <Panel :title="$t('contacts.portalPermissions')">
                  <ContactPortalFields group="permissions" :portal="portal" :defaults="portalDefaults" @change="savePortal" />
                </Panel>

                <Panel :title="$t('contacts.portalGallery')">
                  <ContactPortalFields group="gallery" :portal="portal" :defaults="portalDefaults" @change="savePortal" />
                </Panel>

                <!-- Jede Leistung eine Zeile, auch die, die alle Kunden sehen: was
                     dieser Kunde im Portal vorfindet, steht hier einzeln und nicht
                     als Zahl. Rechts steht, warum sie dort steht. -->
                <Panel :title="$t('contacts.suggestionsSection')">
                  <template #action>
                    <Link class="ml-auto text-small text-ring no-underline hover:underline" href="/pakete">
                      {{ $t('contacts.changeInPackages') }}
                    </Link>
                  </template>

                  <ContactPortalFields group="offers" :portal="portal" :defaults="portalDefaults" @change="savePortal" />

                  <template v-for="row in offerRows" :key="row.id">
                    <div class="flex items-center gap-4 py-2 border-t border-rule">
                      <div class="min-w-0">
                        <div class="text-body  font-semibold ">{{ row.name }}</div>
                        <div class="mt-px text-small text-ink-2">{{ row.terms }}</div>
                      </div>
                      <span class="ml-auto flex-none text-small" :class="row.suggestion ? 'text-ring' : 'text-ink-2'">
                        {{ row.suggestion ? $t('contacts.offerSuggested', { name: contact.name }) : $t('contacts.offerForAll') }}
                      </span>
                    </div>

                    <div v-if="row.suggestion" class="flex items-start gap-4 pb-2">
                      <p class="m-0 max-w-[62ch] flex-1 text-body ">
                        {{ row.suggestion.note }}
                        <span class="text-small text-ink-2">
                          <template v-if="row.suggestion.author">{{ row.suggestion.author }}</template>
                          <template v-if="row.suggestion.suggestedOn"> {{ $t('contacts.suggestedOn', { date: day(row.suggestion.suggestedOn) }) }}</template>
                          <template v-if="!row.suggestion.live"> · {{ $t('contacts.suggestionWithdrawn') }}</template>
                        </span>
                      </p>
                      <span class="flex flex-none gap-2">
                        <Button type="button" variant="secondary" @click="editSuggestion(row.suggestion)">{{ $t('common.edit') }}</Button>
                        <Button type="button" variant="secondary" @click="removeSuggestion(row.suggestion.id)">{{ $t('contacts.suggestionRemove') }}</Button>
                      </span>
                    </div>
                  </template>

                  <form v-if="offerablePackages.length" class="mt-4 flex flex-col gap-2" @submit.prevent="saveSuggestion">
                    <Field id="s-package" :label="$t('contacts.suggestionPackage')" :error="suggestion.errors.package">
                      <Select
                        required
                        :model-value="suggestion.package || undefined"
                        @update:model-value="(v) => (suggestion.package = String(v))"
                      >
                        <SelectTrigger id="s-package"><SelectValue /></SelectTrigger>
                        <SelectContent>
                          <SelectItem v-for="one in offerablePackages" :key="one.id" :value="one.id">{{ one.name }}</SelectItem>
                        </SelectContent>
                      </Select>
                    </Field>
                    <Field id="s-note" :label="$t('contacts.suggestionNote')" :error="suggestion.errors.note">
                      <Textarea id="s-note" v-model="suggestion.note" rows="3" />
                    </Field>
                    <div>
                      <Button type="submit" variant="default" :disabled="suggestion.processing">
                        {{ $t('contacts.suggest') }}
                      </Button>
                    </div>
                  </form>
                </Panel>
              </div>

              <!-- Zugang ist Zustand, keine Einstellung: nachsehen, nicht
                   bedienen. Deshalb rechts und in Karten wie die Übersicht,
                   nicht in einer grauen Randspalte. -->
              <aside class="w-[280px] flex-none max-[1180px]:w-full">
                <h2 class="mt-0 mb-2 text-small  font-semibold text-ink-2">
                  {{ $t('contacts.portalAccess') }}
                </h2>

                <Metric
                  :label="$t('contacts.portalLastSeen')"
                  :value="portalLogins.lastAt ? lastSeenDay(portalLogins.lastAt) : '—'"
                  :unit="portalLogins.lastAt ? time(portalLogins.lastAt) : undefined"
                  :dots="loginDots"
                >
                  <p v-if="portalLogins.count">
                    {{ $t('contacts.portalLoginCount', { count: portalLogins.count, date: day(portalLogins.firstAt) }) }}
                  </p>
                  <p v-if="portalAccessRevokedAt">
                    {{ $t('contacts.portalAccessRevoked', { date: day(portalAccessRevokedAt) }) }}
                  </p>
                </Metric>

                <div class="mt-4 flex flex-wrap gap-2">
                  <!-- A plain form, not router.post(): the preview belongs in a
                       second tab, and target only works on a real navigation.
                       Without X-Inertia the controller's Inertia::location is a
                       302, which the new tab follows to the portal. -->
                  <form
                    v-if="canPreviewPortal"
                    :action="`/kontakte/${contact.id}/portal-vorschau`"
                    method="post"
                    target="_blank"
                  >
                    <input type="hidden" name="_token" :value="csrf">
                    <Button type="submit" variant="secondary">{{ $t('contacts.portalPreview') }}</Button>
                  </form>

                  <Button
                    v-if="canSendPortalAccess && !portalAccessRevokedAt"
                    type="button"
                    variant="secondary"
                    @click="router.visit(`/kontakte/${contact.id}/portal-zugang/senden`)"
                  >
                    {{ $t('contacts.sendPortalAccess') }}
                  </Button>

                  <Button
                    v-if="canRevokePortalAccess && usableDeepLinks > 0"
                    type="button"
                    variant="secondary"
                    @click="revokeDeepLinks"
                  >
                    {{ $t('contacts.revokeDeepLinks') }}
                  </Button>

                  <AlertDialog v-if="canRevokePortalAccess && !portalAccessRevokedAt">
                    <AlertDialogTrigger as-child>
                      <Button type="button" variant="secondary">{{ $t('contacts.revokePortalAccess') }}</Button>
                    </AlertDialogTrigger>
                    <AlertDialogContent>
                      <AlertDialogHeader>
                        <AlertDialogTitle>
                          {{ $t('contacts.revokePortalAccessConfirm', { name: contact.name }) }}
                        </AlertDialogTitle>
                      </AlertDialogHeader>
                      <AlertDialogFooter>
                        <AlertDialogAction @click="revokePortalAccess">{{ $t('contacts.revokePortalAccess') }}</AlertDialogAction>
                        <AlertDialogCancel>{{ $t('common.cancel') }}</AlertDialogCancel>
                      </AlertDialogFooter>
                    </AlertDialogContent>
                  </AlertDialog>
                </div>
              </aside>
            </div>
          </div>
        </div>
      </main>

    </Page>
  </AdminLayout>
</template>
