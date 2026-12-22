<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Link, router } from '@inertiajs/vue3'
import { Button } from '@/ui/button'
import { Input } from '@/ui/input'
import { ChoiceGroup } from '@/ui/choice-group'
import { FILTERS, filterEvents, groupByDay, type ActivityEvent, type ActivityFilter, type Photo } from '@/admin/lib/galleryActivity'
import { shortDate } from '@/admin/lib/dates'

export interface GalleryListRow {
  id: string
  name: string | null
  owner: string | null
  count: number
  isAlbum: boolean
  status: 'draft' | 'sent' | 'accepted'
  albumCount: number | null
  sentAt: string | null
  sentBy: string | null
  acceptedAt: string | null
  acceptedBy: string | null
}

export interface ActivityData {
  counts: { favorites: number; comments: number; hidden: number; downloads: number }
  events: ActivityEvent[]
  favorites: Photo[]
  hidden: { id: string; who: string; photo: Photo }[]
  task: { available: boolean; url: string | null }
}

const props = defineProps<{
  galleryId: string
  activity: ActivityData
  builds: { id: string; size: string; status: string; parts: number; bytes: number }[]
  lists: GalleryListRow[]
  versions: { version: number; publishedAt: string | null; assetCount: number }[]
  figures: { viewed: number; marked: number; downloaded: number }
}>()

const { t } = useI18n()

const filter = ref<ActivityFilter>('all')
const days = computed(() => groupByDay(filterEvents(props.activity.events, filter.value)))
const options = computed(() => FILTERS.map((value) => ({
  value,
  label: value === 'all'
    ? t('galleries.filterAll')
    : `${t(`galleryRecord.activity.${value}`)} (${props.activity.counts[value]})`,
})))

const tiles = computed(() => [
  { key: 'views', value: props.figures.viewed },
  { key: 'favoritesTotal', value: props.figures.marked },
  { key: 'downloadsTotal', value: props.figures.downloaded },
])

function day(iso: string) {
  return shortDate(iso)
}

function megabytes(bytes: number) {
  return `${Math.round(bytes / 1_000_000)} MB`
}

function accept(id: string) {
  router.post(`/galerien/${props.galleryId}/listen/${id}/uebernehmen`, {}, { preserveScroll: true })
}

function restore(id: string) {
  router.delete(`/galerien/${props.galleryId}/ausgeblendet/${id}`, { preserveScroll: true })
}

const replying = ref<string | null>(null)
const draft = ref('')

function reply(id: string) {
  router.post(`/galerien/${props.galleryId}/kommentare/${id}/antwort`, { body: draft.value }, {
    preserveScroll: true,
    onSuccess: () => {
      replying.value = null
      draft.value = ''
    },
  })
}

function createTask() {
  router.post(`/galerien/${props.galleryId}/favoriten-aufgabe`, {}, { preserveScroll: true })
}
</script>

<template>
  <div class="flex min-w-0 flex-1 flex-col gap-8 min-[1280px]:flex-row">
    <div class="min-w-0 flex-1">
      <h2 class="m-0 text-title font-semibold">{{ $t('galleryRecord.tab.aktivitaet') }}</h2>
      <ul class="m-0 mt-6 mb-8 grid list-none grid-cols-3 gap-4 p-0 max-[640px]:gap-2">
        <li v-for="tile in tiles" :key="tile.key" class="min-w-0 rounded-lg bg-sunk p-4 text-body max-[640px]:p-2">
          <strong class="block text-title font-semibold tabular-nums">{{ tile.value }}</strong>
          {{ $t(`galleryRecord.${tile.key}`, tile.value) }}
        </li>
      </ul>

      <ChoiceGroup v-model="filter" :options="options" />

      <section v-for="group in days" :key="group.day" class="mt-4">
        <h3 class="m-0 mb-1 text-small font-semibold text-ink-2">{{ day(group.day) }}</h3>
        <ul class="m-0 list-none p-0">
          <li
            v-for="(event, index) in group.events"
            :key="index"
            class="flex items-start gap-2 py-3 border-t border-rule first:border-t-0"
          >
            <template v-if="event.type === 'comment'">
              <img :src="event.photo.src" alt="" class="size-12 flex-none rounded-[var(--r-sm)] bg-sunk object-cover" loading="lazy">
              <div class="min-w-0 flex-1">
                <div class="text-body font-semibold">{{ $t(event.studio ? 'galleryRecord.activity.replied' : 'galleryRecord.activity.commented', { who: event.who ?? $t('galleryRecord.guest'), n: event.photo.n }) }}</div>
                <p class="m-0 mt-1 text-small break-words text-ink-2">{{ event.text }}</p>
                <form v-if="replying === event.id" class="mt-2 flex gap-2" @submit.prevent="reply(event.id)">
                  <Input v-model="draft" required maxlength="2000" :aria-label="$t('galleryRecord.activity.reply')" />
                  <Button class="ml-auto" type="submit">{{ $t('galleryRecord.activity.send') }}</Button>
                </form>
              </div>
              <Button v-if="!event.studio && replying !== event.id" type="button" variant="outline" @click="replying = event.id; draft = ''">{{ $t('galleryRecord.activity.reply') }}</Button>
            </template>

            <template v-else-if="event.type === 'favorites'">
              <div class="min-w-0 flex-1">
                <div class="text-body font-semibold">{{ $t('galleryRecord.activity.marked', { who: event.who ?? $t('galleryRecord.guest') }, event.photos.length) }}</div>
                <ul class="m-0 mt-2 flex list-none flex-wrap gap-2 p-0">
                  <li v-for="photo in event.photos" :key="photo.n" class="text-center text-small text-ink-2 tabular-nums">
                    <img :src="photo.src" alt="" class="size-10 rounded-[var(--r-sm)] bg-sunk object-cover" loading="lazy">
                    {{ photo.n }}
                  </li>
                </ul>
              </div>
            </template>

            <template v-else-if="event.type === 'hide'">
              <img :src="event.photo.src" alt="" class="size-12 flex-none rounded-[var(--r-sm)] bg-sunk object-cover" loading="lazy">
              <div class="min-w-0 flex-1 text-body font-semibold">{{ $t('galleryRecord.activity.hid', { who: event.who, n: event.photo.n }) }}</div>
              <Button type="button" variant="outline" @click="restore(event.id)">{{ $t('galleryRecord.activity.restore') }}</Button>
            </template>

            <template v-else-if="event.type === 'download'">
              <div class="min-w-0 flex-1">
                <div class="text-body font-semibold">{{ $t('galleryRecord.activity.downloaded') }}</div>
                <p class="m-0 mt-1 text-small text-ink-2">{{ event.what ?? $t('gallery.everything') }} · {{ $t(`gallery.size.${event.size}`) }}</p>
              </div>
            </template>

            <template v-else>
              <div class="min-w-0 flex-1 text-body font-semibold">{{ $t('galleryRecord.activity.opened') }}</div>
              <span class="text-small text-ink-2 tabular-nums">{{ $t('galleryRecord.activity.views', event.count) }}</span>
            </template>
          </li>
        </ul>
      </section>

      <h2 class="mt-8">{{ $t('galleryRecord.downloadsHeading') }}</h2>
      <table v-if="builds.length" class="w-full border-collapse max-[640px]:block max-[640px]:overflow-x-auto">
        <thead>
          <tr>
            <th scope="col" class="px-6 pb-2 text-left text-small  font-semibold text-ink-2">{{ $t('gallery.sizeLabel') }}</th>
            <th scope="col" class="px-6 pb-2 text-left text-small  font-semibold text-ink-2">{{ $t('galleryRecord.parts') }}</th>
            <th scope="col" class="px-6 pb-2 text-right text-small  font-semibold text-ink-2">{{ $t('galleryRecord.size') }}</th>
            <th scope="col" class="px-6 pb-2 text-left text-small  font-semibold text-ink-2">{{ $t('galleryRecord.state') }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="build in builds" :key="build.id">
            <td class="px-6 py-2 align-baseline text-body font-semibold  border-t border-rule">{{ $t(`gallery.size.${build.size}`) }}</td>
            <td class="px-6 py-2 align-baseline text-small text-ink-2 border-t border-rule">{{ build.parts }}</td>
            <td class="px-6 py-2 text-right align-baseline text-small tabular-nums border-t border-rule">{{ megabytes(build.bytes) }}</td>
            <td class="px-6 py-2 align-baseline text-small text-ink-2 border-t border-rule">{{ $t(`galleryRecord.buildStatus.${build.status}`) }}</td>
          </tr>
        </tbody>
      </table>
      <p v-else class="text-small  text-faint">{{ $t('galleryRecord.noBuilds') }}</p>

      <template v-if="lists.length">
        <h2 class="mt-8">{{ $t('galleryRecord.settingsNav.listen') }}</h2>
        <div>
          <div v-for="list in lists" :id="`liste-${list.id}`" :key="list.id" class="flex flex-wrap items-baseline gap-2 py-2 border-t border-rule first:border-t-0">
            <span class="text-small font-semibold ">{{ list.name ?? $t('gallery.heart') }}</span>
            <span class="w-14 flex-none text-small text-ink-2">{{ list.owner ?? $t('galleryRecord.guest') }}</span>
            <span v-if="list.status === 'sent'" class="text-small text-ink-2">{{ $t('galleryRecord.listSent', { date: day(list.sentAt!), who: list.sentBy ?? '—' }) }}</span>
            <span v-else-if="list.status === 'accepted'" class="text-small text-ink-2">{{ $t('galleryRecord.listAccepted', { date: day(list.acceptedAt!), who: list.acceptedBy ?? '—' }) }}</span>
            <span class="ml-auto text-small whitespace-nowrap text-ink-2">{{ $t('contacts.assetCount', list.albumCount ?? list.count) }}</span>
            <Button v-if="list.status === 'sent'" type="button" variant="outline" @click="accept(list.id)">{{ $t('galleryRecord.listAccept') }}</Button>
          </div>
        </div>
      </template>

      <template v-if="versions.length">
        <h2 class="mt-8">{{ $t('galleryRecord.versions') }}</h2>
        <div v-for="version in versions" :key="version.version" class="flex items-baseline gap-2 py-2 border-t border-rule first:border-t-0">
          <span class="w-[62px] flex-none text-small font-semibold  tabular-nums">{{ $t('galleryRecord.version', { version: version.version }) }}</span>
          <span class="text-small font-semibold ">{{ $t('contacts.assetCount', version.assetCount) }}</span>
          <span class="ml-auto text-small whitespace-nowrap text-ink-2">{{ version.publishedAt ? day(version.publishedAt) : '—' }}</span>
        </div>
      </template>
    </div>

    <aside v-if="activity.favorites.length || activity.hidden.length" class="flex flex-none flex-col gap-6 min-[1280px]:w-[280px]">
      <section v-if="activity.favorites.length">
        <h3 class="m-0 mb-2 text-body font-semibold">{{ $t('galleryRecord.activity.favorites') }}</h3>
        <ul class="m-0 flex list-none flex-wrap gap-2 p-0">
          <li v-for="photo in activity.favorites" :key="photo.n" class="text-center text-small text-ink-2 tabular-nums">
            <img :src="photo.src" alt="" class="size-12 rounded-[var(--r-sm)] bg-sunk object-cover" loading="lazy">
            {{ photo.n }}
          </li>
        </ul>
        <div class="mt-4 flex flex-wrap gap-2">
          <Button v-if="activity.task.url" :as="Link" variant="outline" :href="activity.task.url">{{ $t('galleryRecord.activity.openTask') }}</Button>
          <Button v-else-if="activity.task.available" type="button" variant="outline" @click="createTask">{{ $t('galleryRecord.activity.createTask') }}</Button>
          <Button :as="Link" variant="outline" :href="`/galerien/${galleryId}/bilder?favoriten=1`">{{ $t('galleryRecord.activity.onlyFavorites') }}</Button>
        </div>
      </section>

      <section v-if="activity.hidden.length">
        <h3 class="m-0 mb-2 text-body font-semibold">{{ $t('galleryRecord.activity.hidden') }}</h3>
        <ul class="m-0 list-none p-0">
          <li v-for="row in activity.hidden" :key="row.id" class="flex items-center gap-2 py-2 border-t border-rule first:border-t-0">
            <img :src="row.photo.src" alt="" class="size-10 flex-none rounded-[var(--r-sm)] bg-sunk object-cover" loading="lazy">
            <span class="min-w-0 flex-1 text-small">{{ $t('galleryRecord.activity.photo', { n: row.photo.n }) }}</span>
            <Button type="button" variant="ghost" @click="restore(row.id)">{{ $t('galleryRecord.activity.restore') }}</Button>
          </li>
        </ul>
      </section>
    </aside>
  </div>
</template>
