<script setup lang="ts">
import { computed, useTemplateRef } from 'vue'
import { useI18n } from 'vue-i18n'
import { Link } from '@inertiajs/vue3'
import { useOnline } from '@vueuse/core'
import { ChevronLeft, Ellipsis } from 'lucide-vue-next'
import { Button } from '@/ui/button'
import { CopyButton } from '@/ui/copy-button'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/ui/dropdown-menu'
import { Input } from '@/ui/input'
import Chip from '@/ui/page/Chip.vue'
import HelpButton from '@/ui/page/HelpButton.vue'
import { shortDate } from '@/admin/lib/dates'
import { stateKey, type PublishState } from '@/admin/lib/galleryPublish'
import { formatEuros } from '@/lib/money'
import type { AlbumSelectionData } from '@/admin/pages/Galleries/panes/Selection.vue'

export type HeadAction =
  | 'share' | 'publish' | 'withdraw' | 'previewLink' | 'duplicate' | 'savePreset'
  | 'applyPreset' | 'startPrerelease' | 'stopPrerelease' | 'delete' | 'resumeCopy'
  | 'upload' | 'changeCover' | 'resetDesign' | 'saveDesign'
  | 'acceptSelection' | 'reopenSelection' | 'downloadSelection'

const props = defineProps<{
  gallery: {
    id: string
    title: string | null
    prerelease: boolean
    isExternal: boolean
    isExpired?: boolean
    canPublish: boolean
    canDelete: boolean
    copy: { done: number; total: number } | null
  }
  area: 'bilder' | 'auswahl' | 'gestaltung' | 'einstellungen' | 'aktivitaet'
  state: PublishState
  expiresAt: string | null
  publishable: boolean
  withdrawable: boolean
  hasPresets: boolean
  designDirty?: boolean
  designProcessing?: boolean
  albumSelection?: AlbumSelectionData | null
  status: { ok: boolean; message: string; url?: string } | null
}>()

const emit = defineEmits<{ action: [name: HeadAction, opener: HTMLElement | null] }>()

const { t } = useI18n()
const online = useOnline()

const csrf = typeof document !== 'undefined' ? (document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '') : ''
const previewForm = useTemplateRef<HTMLFormElement>('previewForm')
const moreButton = useTemplateRef<InstanceType<typeof Button>>('moreButton')

const key = computed(() => stateKey(props.state))
const empty = computed(() => props.state.assets === 0)
const selectionList = computed(() => (props.area === 'auswahl' ? props.albumSelection?.list ?? null : null))
const hasSelection = computed(() => !!selectionList.value && (selectionList.value.count > 0 || selectionList.value.locked))

const filenamesText = computed(() =>
  (selectionList.value?.items ?? []).map((item) => item.filename).join('\n'),
)

const heading = computed(() => {
  if (!hasSelection.value || !selectionList.value) return props.gallery.title ?? '—'

  const list = selectionList.value
  if (list.status === 'sent') return t('galleryRecord.albumPane.headingSent', { count: list.count }, list.count)
  if (list.status === 'accepted') return t('galleryRecord.albumPane.headingAccepted', { count: list.count }, list.count)

  if (props.albumSelection?.limit) {
    return t('galleryRecord.albumPane.headingDraft', { count: list.count, limit: props.albumSelection.limit })
  }

  return t('galleryRecord.albumPane.headingDraftOpen', { count: list.count }, list.count)
})

const subtitle = computed(() => {
  if (hasSelection.value && selectionList.value) {
    const list = selectionList.value
    const parts: string[] = []

    if (list.status === 'sent' && list.sentAt) {
      parts.push(
        list.sentBy
          ? t('galleryRecord.albumPane.sentBy', { who: list.sentBy, date: shortDate(list.sentAt) })
          : t('galleryRecord.albumPane.sentOn', { date: shortDate(list.sentAt) }),
      )
    } else if (list.status === 'accepted' && list.acceptedAt) {
      parts.push(t('galleryRecord.albumPane.acceptedOn', { date: shortDate(list.acceptedAt) }))
    } else if (props.albumSelection?.deadlineOn) {
      parts.push(
        props.albumSelection.deadlinePassed
          ? t('galleryRecord.albumPane.deadlineExpired')
          : t('galleryRecord.albumPane.deadline', { date: shortDate(props.albumSelection.deadlineOn) }),
      )
    }

    if (list.commentCount > 0) {
      parts.push(t('galleryRecord.albumPane.comments', { count: list.commentCount }, list.commentCount))
    }

    if (list.surchargeCents > 0 && list.extraCount > 0) {
      parts.push(
        t(
          'galleryRecord.albumPane.surcharge',
          { count: list.extraCount, amount: formatEuros(list.surchargeCents) },
          list.extraCount,
        ),
      )
    }

    return parts.join(', ')
  }

  if (props.area === 'einstellungen') {
    return t('galleryRecord.settingsAutosave')
  }

  const parts: string[] = []

  if ((props.gallery.isExpired || key.value === 'expired') && props.expiresAt) {
    parts.push(t('galleryRecord.headExpiredOn', { date: shortDate(props.expiresAt) }))
  } else if (key.value === 'online') {
    parts.push(t('galleryRecord.headPublished'))
    if (props.expiresAt) parts.push(t('galleryRecord.headOnlineUntil', { date: shortDate(props.expiresAt) }))
  } else if (key.value === 'withdrawn') {
    parts.push(t('galleryRecord.stateWithdrawn'))
  } else {
    parts.push(t('galleryRecord.stateDraft'))
    parts.push(empty.value ? t('galleryRecord.noImages') : t('galleryRecord.imageCount', { count: props.state.assets }, props.state.assets))
  }

  if (key.value === 'online' && props.state.deviates) {
    parts.push(t('galleryRecord.headChanged'))
  }

  return parts.join(', ')
})

const ITEM = 'max-[640px]:min-h-11'
const fromMore = (name: HeadAction) => emit('action', name, moreButton.value?.$el as HTMLElement)
</script>

<template>
  <header class="flex flex-none flex-wrap items-start justify-between gap-4 px-8 pt-6 pb-4 max-[640px]:flex-col max-[640px]:items-stretch max-[640px]:px-4 max-[640px]:pt-4">
    <div class="min-w-[360px] flex-1 max-[640px]:min-w-0">
      <Link
        href="/galerien"
        class="inline-flex items-center gap-1 text-small text-ink-2 no-underline hover:text-foreground hover:underline"
      >
        <ChevronLeft aria-hidden="true" class="size-4" />
        {{ $t('galleryRecord.backShort') }}
      </Link>
      <div class="mt-1 flex flex-wrap items-center gap-2">
        <h1 class="m-0 text-heading font-semibold text-foreground max-[640px]:text-title">
          {{ heading }}
        </h1>
        <Chip v-if="gallery.prerelease" tone="warn">{{ $t('galleryRecord.prerelease') }}</Chip>
        <template v-if="gallery.copy">
          <Chip tone="warn">{{ $t('galleryRecord.copying', gallery.copy) }}</Chip>
          <Button type="button" variant="outline" class="max-[640px]:h-11" @click="emit('action', 'resumeCopy', null)">
            {{ $t('galleryRecord.copyResume') }}
          </Button>
        </template>
      </div>
      <p v-if="subtitle" class="m-0 mt-1 text-small text-ink-2">{{ subtitle }}</p>
      <div v-if="status" class="mt-2 flex flex-wrap items-center gap-2" role="status">
        <span class="text-small" :class="status.ok ? 'text-ink-2' : 'text-destructive'">{{ status.message }}</span>
        <Input
          v-if="status.url"
          :model-value="status.url"
          readonly
          type="text"
          class="w-[240px] text-small max-[640px]:h-11"
          @focus="($event.target as HTMLInputElement).select()"
        />
      </div>
    </div>

    <div class="flex flex-wrap items-center gap-2">
      <template v-if="area === 'gestaltung'">
        <HelpButton />
        <Button
          type="button"
          variant="secondary"
          class="max-[640px]:h-11"
          :disabled="!designDirty || designProcessing"
          @click="emit('action', 'resetDesign', $event.currentTarget as HTMLElement)"
        >
          {{ $t('galleryDesign.reset') }}
        </Button>
        <Button
          type="button"
          variant="default"
          class="max-[640px]:h-11"
          :disabled="!designDirty || designProcessing"
          @click="emit('action', 'saveDesign', $event.currentTarget as HTMLElement)"
        >
          {{ $t('common.save') }}
        </Button>
      </template>

      <template v-else-if="hasSelection && selectionList">
        <CopyButton
          v-if="selectionList.count > 0"
          :value="filenamesText"
          :label="$t('galleryRecord.albumPane.copyFilenames')"
          variant="secondary"
          class="max-[640px]:h-11"
        />

        <Button
          v-if="selectionList.count > 0"
          type="button"
          variant="secondary"
          class="max-[640px]:h-11"
          :disabled="!online || selectionList.zipBuild?.status === 'building'"
          @click="emit('action', 'downloadSelection', $event.currentTarget as HTMLElement)"
        >
          {{
            selectionList.zipBuild?.status === 'building'
              ? $t('galleryRecord.albumPane.downloadBuilding')
              : $t('galleryRecord.albumPane.downloadZip')
          }}
        </Button>

        <Button
          v-if="selectionList.locked"
          type="button"
          variant="secondary"
          class="max-[640px]:h-11"
          :disabled="!online"
          @click="emit('action', 'reopenSelection', $event.currentTarget as HTMLElement)"
        >
          {{ $t('galleryRecord.albumPane.reopen') }}
        </Button>

        <Button
          v-if="selectionList.status === 'sent'"
          type="button"
          class="max-[640px]:h-11"
          :disabled="!online"
          @click="emit('action', 'acceptSelection', $event.currentTarget as HTMLElement)"
        >
          {{ $t('galleryRecord.albumPane.markDone') }}
        </Button>
      </template>

      <template v-else>
        <HelpButton />
        <form
          ref="previewForm"
          :action="`/galerien/${gallery.id}/vorschau`"
          method="post"
          target="_blank"
          class="inline-flex"
        >
          <input type="hidden" name="_token" :value="csrf">
          <Button type="submit" variant="secondary" class="max-[640px]:h-11" :disabled="empty && !gallery.isExternal">
            {{ $t('galleryRecord.preview') }}
          </Button>
        </form>

        <Button
          v-if="area === 'bilder' && !gallery.isExternal"
          type="button"
          variant="secondary"
          class="max-[640px]:h-11"
          :disabled="!online"
          @click="emit('action', 'upload', $event.currentTarget as HTMLElement)"
        >
          {{ $t('media.upload') }}
        </Button>

        <Button
          v-if="area !== 'einstellungen'"
          type="button"
          :variant="empty ? 'secondary' : 'default'"
          class="max-[640px]:h-11"
          :disabled="empty || !online"
          @click="emit('action', 'share', $event.currentTarget as HTMLElement)"
        >
          {{ $t('galleryRecord.sendToCouple') }}
        </Button>
      </template>

      <!-- R36: modal (reka-ui's default) runs useHideOthers() the moment
           force-mount mounts the content, aria-hiding #app from page load. -->
      <DropdownMenu :modal="false">
        <DropdownMenuTrigger as-child>
          <Button ref="moreButton" type="button" variant="secondary" size="icon" class="max-[640px]:size-11" :aria-label="$t('galleryRecord.more')">
            <Ellipsis />
          </Button>
        </DropdownMenuTrigger>
        <DropdownMenuContent force-mount align="end" class="data-[state=closed]:hidden">
          <DropdownMenuItem v-if="publishable" :class="ITEM" @select="fromMore('publish')">
            {{ $t(key === 'online' ? 'galleryRecord.republish' : 'galleryRecord.goOnline') }}
          </DropdownMenuItem>
          <DropdownMenuItem as-child :class="ITEM">
            <Link :href="`/galerien/${gallery.id}/aktivitaet`">{{ $t('galleryRecord.tab.aktivitaet') }}</Link>
          </DropdownMenuItem>
          <DropdownMenuItem v-if="!gallery.isExternal && !empty" :class="ITEM" @select="fromMore('changeCover')">
            {{ $t('galleryRecord.changeCover') }}
          </DropdownMenuItem>
          <DropdownMenuItem v-if="gallery.canPublish && !gallery.isExternal" :class="ITEM" @select="fromMore('previewLink')">
            {{ $t('galleryRecord.createPreviewLink') }}
          </DropdownMenuItem>
          <DropdownMenuItem v-if="!gallery.isExternal" :class="ITEM" @select="fromMore('duplicate')">
            {{ $t('galleryRecord.duplicate') }}
          </DropdownMenuItem>
          <DropdownMenuItem :class="ITEM" @select="fromMore('savePreset')">
            {{ $t('galleryRecord.saveAsPreset') }}
          </DropdownMenuItem>
          <DropdownMenuItem v-if="hasPresets" :class="ITEM" @select="fromMore('applyPreset')">
            {{ $t('galleryRecord.applyPreset') }}
          </DropdownMenuItem>
          <DropdownMenuItem v-if="gallery.canPublish && !gallery.isExternal && !gallery.prerelease && state.published === null" :class="ITEM" @select="fromMore('startPrerelease')">
            {{ $t('galleryRecord.prerelease') }}
          </DropdownMenuItem>
          <DropdownMenuItem v-if="gallery.canPublish && gallery.prerelease" :class="ITEM" @select="fromMore('stopPrerelease')">
            {{ $t('galleryRecord.prereleaseStop') }}
          </DropdownMenuItem>
          <DropdownMenuItem v-if="withdrawable" :class="ITEM" @select="fromMore('withdraw')">
            {{ $t('galleryRecord.withdraw') }}
          </DropdownMenuItem>
          <DropdownMenuItem v-if="gallery.canDelete" class="text-destructive" :class="ITEM" @select="fromMore('delete')">
            {{ $t('common.delete') }}
          </DropdownMenuItem>
        </DropdownMenuContent>
      </DropdownMenu>
    </div>
  </header>
</template>
