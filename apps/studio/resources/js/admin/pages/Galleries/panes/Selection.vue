<script setup lang="ts">
import { Link } from '@inertiajs/vue3'
import { Button } from '@/ui/button'
import { shortDate } from '@/admin/lib/dates'

export interface AlbumSelectionItem {
  key: string
  filename: string
  src: string | null
  comments: { author: string | null; body: string }[]
}

export interface AlbumSelectionZipBuild {
  id: string
  status: 'building' | 'ready' | 'failed' | string
  parts: { number: number; bytes: number; url: string }[]
}

export interface AlbumSelectionList {
  id: string
  status: 'draft' | 'sent' | 'accepted'
  locked: boolean
  count: number
  extraCount: number
  surchargeCents: number
  sentAt: string | null
  sentBy: string | null
  acceptedAt: string | null
  acceptedBy: string | null
  submittedNote: string | null
  commentCount: number
  filenamesUrl: string
  downloadUrl: string
  acceptUrl: string
  reopenUrl: string
  zipBuild: AlbumSelectionZipBuild | null
  items: AlbumSelectionItem[]
}

export interface AlbumSelectionData {
  limit: number | null
  deadlineOn: string | null
  deadlinePassed: boolean
  extraPriceCents: number | null
  reminderAfterDays: number | null
  reminderSentAt: string | null
  list: AlbumSelectionList | null
}

defineProps<{
  galleryId: string
  selection: AlbumSelectionData
}>()

function megabytes(bytes: number) {
  return `${Math.max(1, Math.round(bytes / 1_000_000))} MB`
}
</script>

<template>
  <div class="flex min-w-0 flex-1 flex-col gap-6 px-8 pt-6 pb-12 max-[640px]:px-4 max-[640px]:pt-4">
    <template v-if="selection.list && selection.list.items.length">
      <div
        v-if="selection.list.submittedNote"
        class="max-w-[68ch] rounded-lg border border-border bg-sunk p-4"
      >
        <p class="m-0 text-small font-semibold text-ink-2">{{ $t('galleryRecord.albumPane.noteLabel') }}</p>
        <p class="m-0 mt-1 text-body whitespace-pre-line text-foreground">{{ selection.list.submittedNote }}</p>
      </div>

      <div
        v-if="selection.list.zipBuild"
        class="flex flex-wrap items-center gap-4 rounded-lg border border-border px-4 py-3 text-small"
        role="status"
      >
        <span class="font-semibold text-foreground">
          {{ $t(`galleryRecord.buildStatus.${selection.list.zipBuild.status}`) }}
        </span>
        <template v-if="selection.list.zipBuild.status === 'ready'">
          <a
            v-for="part in selection.list.zipBuild.parts"
            :key="part.number"
            :href="part.url"
            class="inline-flex min-h-8 items-center font-semibold text-ring no-underline hover:underline"
          >
            {{
              selection.list.zipBuild.parts.length > 1
                ? `${$t('galleryRecord.albumPane.downloadPart', { number: part.number })} (${megabytes(part.bytes)})`
                : `${$t('galleryRecord.albumPane.downloadReady')} (${megabytes(part.bytes)})`
            }}
          </a>
        </template>
      </div>

      <div class="grid grid-cols-5 gap-4 max-[1100px]:grid-cols-3 max-[640px]:grid-cols-2">
        <figure v-for="item in selection.list.items" :key="item.key" class="m-0 flex min-w-0 flex-col gap-2">
          <div class="aspect-[3/2] overflow-hidden rounded-lg bg-sunk">
            <img
              v-if="item.src"
              :src="`${item.src}?w=400&fmt=jpeg`"
              :alt="item.filename"
              class="block size-full object-cover"
              loading="lazy"
            />
          </div>
          <figcaption class="min-w-0 text-small text-ink-2">
            <span class="block truncate">{{ item.filename }}</span>
            <span
              v-for="(comment, index) in item.comments"
              :key="index"
              class="mt-1 block break-words text-foreground"
            >
              „{{ comment.body }}“
            </span>
          </figcaption>
        </figure>
      </div>

      <div class="flex flex-wrap items-center justify-between gap-4">
        <p class="m-0 text-small tabular-nums text-ink-2">
          {{ $t('galleryRecord.albumPane.shownCount', selection.list.count) }}
        </p>
        <a
          :href="selection.list.filenamesUrl"
          class="text-small text-ring no-underline hover:underline"
        >
          {{ $t('galleryRecord.albumPane.downloadTxt') }}
        </a>
      </div>
    </template>

    <div v-else class="flex flex-col items-start gap-4 py-8">
      <p v-if="selection.limit" class="m-0 text-body text-foreground">
        {{ $t('galleryRecord.albumPane.emptyLimit', { limit: selection.limit }) }}
      </p>
      <p v-if="selection.deadlineOn" class="m-0 text-small text-ink-2">
        {{
          selection.deadlinePassed
            ? $t('galleryRecord.albumPane.deadlineExpired')
            : $t('galleryRecord.albumPane.deadline', { date: shortDate(selection.deadlineOn) })
        }}
      </p>
      <Button
        :as="Link"
        variant="secondary"
        :href="`/galerien/${galleryId}/einstellungen/ablauf`"
      >
        {{ $t('galleryRecord.albumPane.emptySettingsLink') }}
      </Button>
    </div>
  </div>
</template>
