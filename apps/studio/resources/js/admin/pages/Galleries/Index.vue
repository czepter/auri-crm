<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { Link } from '@inertiajs/vue3'
import AdminLayout from '@/admin/layouts/AdminLayout.vue'
import Page from '@/ui/page/Page.vue'
import Empty from '@/ui/page/Empty.vue'
import GallerySettings from '@/admin/components/gallery/GallerySettings.vue'
import GalleryExtendDialog from '@/admin/components/gallery/GalleryExtendDialog.vue'
import Chip, { type ChipTone } from '@/ui/page/Chip.vue'
import { Button } from '@/ui/button'
import { SectionTabs, type SectionTab } from '@/ui/section-tabs'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/ui/select'
import { ChoiceGroup } from '@/ui/choice-group'
import {
  filterGalleries,
  galleryRowAction,
  galleryRowNote,
  groupGalleries,
  loadView,
  matchesFilter,
  saveView,
  type GalleryFilter,
  type GalleryListRow,
} from '@/admin/lib/galleryFilter'
import { shortDate } from '@/admin/lib/dates'
import { formatEurosRounded } from '@/lib/money'

const props = defineProps<{
  galleries: App.Gallery.Data.GalleryRowData[]
  settings: App.Settings.Data.GallerySettingsData | null
  presets: App.Gallery.Data.GalleryPresetData[]
  mailTemplates: { id: string; name: string }[]
  galleryHost: string
}>()

const { t } = useI18n()

const filter = ref<GalleryFilter>('all')
const view = ref(loadView())
watch(view, saveView)
const projectType = ref('all')

const filtered = computed(() => filterGalleries(props.galleries, filter.value, projectType.value))
const groups = computed(() => groupGalleries(filtered.value))
const studioCount = computed(() => props.galleries.filter((row) => row.actionGroup === 'studio').length)
const expiringCount = computed(() => props.galleries.filter((row) => row.actionGroup === 'expiring').length)

const heading = computed(() =>
  studioCount.value > 0
    ? t('galleries.waitingHeading', { count: studioCount.value }, studioCount.value)
    : t('galleries.title'),
)

const subtitle = computed(() =>
  expiringCount.value > 0
    ? t('galleries.expiringSummary', { count: expiringCount.value }, expiringCount.value)
    : null,
)

const projectTypes = computed(() => [...new Map(
  props.galleries.flatMap((row) => (row.projectType === null ? [] : [[row.projectType, row.projectTypeLabel ?? row.projectType] as [string, string]])),
)])

const typedRows = computed(() =>
  projectType.value === 'all' ? props.galleries : props.galleries.filter((row) => row.projectType === projectType.value),
)

const tabs = computed<SectionTab[]>(() => [
  { key: 'all', label: t('galleries.filterAll'), count: typedRows.value.length || null },
  { key: 'draft', label: t('galleries.filterDraft'), count: typedRows.value.filter((row) => matchesFilter(row, 'draft')).length || null },
  { key: 'published', label: t('galleries.filterOnline'), count: typedRows.value.filter((row) => matchesFilter(row, 'published')).length || null },
  { key: 'selection', label: t('galleries.filterSelection'), count: typedRows.value.filter((row) => matchesFilter(row, 'selection')).length || null },
  { key: 'expired', label: t('galleries.filterExpired'), count: typedRows.value.filter((row) => matchesFilter(row, 'expired')).length || null },
])

const views = computed(() => [
  { value: 'list', label: t('galleries.viewList') },
  { value: 'grid', label: t('galleries.viewGrid') },
])

const TONE: Record<string, ChipTone> = { draft: 'neutral', prerelease: 'info', published: 'success', withdrawn: 'neutral', expired: 'warn' }

const query = new URLSearchParams(window.location.search)
const section = query.get('einstellungen')
const settingsOpen = ref(props.settings !== null && section !== null)

function closeSettings() {
  settingsOpen.value = false
  window.history.replaceState({}, '', '/galerien')
}

const extending = ref<GalleryListRow | null>(null)
const extendOpen = ref(false)

function openExtend(row: GalleryListRow) {
  extending.value = row
  extendOpen.value = true
}

function rowMeta(row: GalleryListRow): string {
  if (row.status === 'draft' || row.status === 'prerelease') {
    if (row.projectTypeLabel && row.eventDate) return t('galleries.meta.typeOn', { type: row.projectTypeLabel, date: shortDate(row.eventDate) })
    if (row.eventDate) return t('galleries.meta.dateOn', { date: shortDate(row.eventDate) })
    return row.projectName ?? t(`project.galleryState.${row.status}`)
  }

  if (row.status === 'published') {
    return row.expiresAt ? t('galleries.meta.onlineUntil', { date: shortDate(row.expiresAt) }) : t('galleries.meta.online')
  }

  if (row.status === 'expired') {
    return row.expiresAt ? t('galleries.meta.expiredOn', { date: shortDate(row.expiresAt) }) : t('galleries.note.expired')
  }

  return t('galleries.meta.withdrawn')
}

function rowNoteText(row: GalleryListRow): string {
  const note = galleryRowNote(row)

  switch (note.kind) {
    case 'draftAssets':
      return t('galleries.note.draftAssets', { count: note.count }, note.count)
    case 'albumSubmitted':
      return t('galleries.note.albumSubmitted', { count: note.count }, note.count)
    case 'paymentBlocked':
      return note.openAmount
        ? t('galleries.note.paymentBlocked', { amount: formatEurosRounded(note.openAmount) })
        : t('galleries.note.paymentBlockedUnknown')
    case 'neverDownloaded':
      return t('galleries.note.neverDownloaded')
    case 'neverViewed':
      return t('galleries.note.neverViewed')
    case 'albumWaiting':
      return note.limit
        ? t('galleries.note.albumWaitingCount', { selected: note.selected, limit: note.limit })
        : t('galleries.note.albumWaiting')
    case 'expired':
      return t('galleries.note.expired')
    case 'withdrawn':
      return t('galleries.note.withdrawn')
    case 'assets':
      return t('galleryRecord.imageCount', { count: note.count }, note.count)
  }
}

function noteClass(row: GalleryListRow): string {
  const note = galleryRowNote(row)
  if (note.kind === 'expired') return 'text-late'
  return 'text-ink-2'
}
</script>

<template>
  <AdminLayout active="galerien">
    <Page data-tokens wide>
      <div class="min-w-0 flex-1 px-8 py-6 max-[640px]:px-4 max-[640px]:py-4">
        <header class="flex flex-wrap items-start justify-between gap-4">
          <div class="min-w-0">
            <h1 class="m-0 text-heading font-semibold text-foreground max-[640px]:text-title">{{ heading }}</h1>
            <p v-if="subtitle" class="m-0 mt-1 text-small text-ink-2">{{ subtitle }}</p>
          </div>

          <div class="flex flex-wrap items-center gap-2">
            <Button v-if="settings" type="button" variant="secondary" class="max-[640px]:h-11" @click="settingsOpen = true">
              {{ $t('stages.entry') }}
            </Button>
            <Button :as="Link" variant="default" class="max-[640px]:h-11" href="/galerien/neu">
              {{ $t('galleries.create') }}
            </Button>
          </div>
        </header>

        <Empty v-if="!galleries.length" :text="$t('galleries.empty')" class="mt-8">
          <Button :as="Link" variant="secondary" href="/galerien/neu">{{ $t('galleries.create') }}</Button>
        </Empty>

        <div v-else class="mt-6">
          <div class="flex flex-wrap items-center justify-between gap-4 max-[768px]:flex-col max-[768px]:items-stretch">
            <SectionTabs
              v-model="filter"
              :tabs="tabs"
              :aria-label="$t('galleries.title')"
              class="min-w-0 flex-1 max-[768px]:flex-none"
            />
            <div class="flex flex-wrap items-center gap-2">
              <Select v-if="projectTypes.length > 1" v-model="projectType">
                <SelectTrigger class="w-auto min-w-40" :aria-label="$t('galleries.projectTypeField')">
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="all">{{ $t('galleries.filterAllTypes') }}</SelectItem>
                  <SelectItem v-for="[key, label] in projectTypes" :key="key" :value="key">{{ label }}</SelectItem>
                </SelectContent>
              </Select>
              <ChoiceGroup v-model="view" :options="views" />
            </div>
          </div>

          <div v-if="!filtered.length" class="mt-8 flex flex-col items-start gap-4">
            <p class="m-0 text-body text-ink-2">{{ $t('galleries.filteredEmpty') }}</p>
            <Button type="button" variant="secondary" @click="filter = 'all'; projectType = 'all'">
              {{ $t('galleries.showAll') }}
            </Button>
          </div>

          <div v-else-if="view === 'list'" class="mt-6 flex flex-col gap-8">
            <section
              v-for="group in (filter === 'all' ? groups : [{ key: 'filtered', rows: filtered }])"
              :key="group.key"
              class="flex flex-col"
            >
              <h2 v-if="filter === 'all'" class="m-0 mb-2 text-title font-semibold text-foreground max-[640px]:text-body">
                {{ $t(`galleries.group.${group.key}`) }}
              </h2>

              <div class="flex flex-col">
                <article
                  v-for="row in group.rows"
                  :key="row.id"
                  class="grid grid-cols-[96px_minmax(0,320px)_minmax(0,1fr)_176px] items-center gap-4 border-b border-border py-3 max-[900px]:grid-cols-[80px_minmax(0,1fr)_auto] max-[640px]:grid-cols-[72px_minmax(0,1fr)]"
                >
                  <Link :href="`/galerien/${row.id}`" class="block aspect-3/2 w-full overflow-hidden rounded-lg bg-sunk">
                    <img
                      v-if="row.cover"
                      :src="row.cover"
                      alt=""
                      class="size-full object-cover"
                      loading="lazy"
                      @error="(event: Event) => (event.target as HTMLElement).classList.add('invisible')"
                    >
                  </Link>

                  <div class="min-w-0">
                    <Link
                      :href="`/galerien/${row.id}`"
                      class="block truncate text-body font-semibold text-foreground no-underline hover:underline"
                    >
                      {{ row.title ?? '—' }}
                    </Link>
                    <p class="m-0 truncate text-small text-ink-2">{{ rowMeta(row) }}</p>
                  </div>

                  <p
                    class="m-0 min-w-0 text-body max-[900px]:col-span-2 max-[640px]:col-span-2"
                    :class="noteClass(row)"
                  >
                    {{ rowNoteText(row) }}
                  </p>

                  <div class="flex justify-end max-[640px]:col-span-2 max-[640px]:justify-start">
                    <template v-for="action in [galleryRowAction(row)]" :key="action.kind">
                      <Button
                        v-if="action.kind === 'extend'"
                        type="button"
                        variant="secondary"
                        class="w-full justify-center max-[640px]:h-11 max-[640px]:w-auto"
                        @click="openExtend(row)"
                      >
                        {{ $t('galleries.action.extend') }}
                      </Button>
                      <Button
                        v-else
                        :as="Link"
                        :href="action.href"
                        :variant="action.primary ? 'default' : 'secondary'"
                        class="w-full justify-center max-[640px]:h-11 max-[640px]:w-auto"
                      >
                        {{ $t(`galleries.action.${action.kind}`) }}
                      </Button>
                    </template>
                  </div>
                </article>
              </div>
            </section>
          </div>

          <div v-else class="mt-6 grid grid-cols-4 gap-4 max-[1100px]:grid-cols-3 max-[800px]:grid-cols-2 max-[480px]:grid-cols-1">
            <Link v-for="row in filtered" :key="row.id" :href="`/galerien/${row.id}`" class="group block no-underline">
              <span class="relative block aspect-[4/3] overflow-hidden rounded-lg bg-sunk">
                <img
                  v-if="row.cover"
                  :src="row.cover"
                  alt=""
                  class="size-full object-cover"
                  loading="lazy"
                  @error="(event: Event) => (event.target as HTMLElement).classList.add('invisible')"
                >
                <Chip class="absolute top-2 left-2 bg-paper" :tone="TONE[row.status] ?? 'neutral'">
                  {{ $t(`project.galleryState.${row.status}`) }}
                </Chip>
              </span>
              <span class="mt-2 block truncate text-body font-semibold text-foreground">{{ row.title ?? '—' }}</span>
              <span class="block truncate text-small text-ink-2">{{ rowMeta(row) }}</span>
              <span class="block truncate text-small" :class="noteClass(row)">{{ rowNoteText(row) }}</span>
            </Link>
          </div>
        </div>

        <GallerySettings
          v-if="settingsOpen && settings"
          :gallery-host="galleryHost"
          :presets="presets"
          :mail-templates="mailTemplates"
          :preset-id="query.get('vorlage')"
          :preview-title="galleries[0]?.title ?? $page.props.brand"
          :section="section === 'gestaltung' || section === 'vorlagen' || section === 'startseite' ? section : 'standardwerte'"
          :settings="settings"
          @close="closeSettings"
        />

        <GalleryExtendDialog v-model:open="extendOpen" :gallery="extending" />
      </div>
    </Page>
  </AdminLayout>
</template>
