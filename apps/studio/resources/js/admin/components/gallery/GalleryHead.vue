<script setup lang="ts">
import { computed, useTemplateRef } from 'vue'
import { useI18n } from 'vue-i18n'
import { Link } from '@inertiajs/vue3'
import { useOnline } from '@vueuse/core'
import { ArrowLeft, ChevronDown, Ellipsis, Eye } from 'lucide-vue-next'
import { Button } from '@/ui/button'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/ui/dropdown-menu'
import { Input } from '@/ui/input'
import Chip from '@/ui/page/Chip.vue'
import HelpButton from '@/ui/page/HelpButton.vue'
import { shortDate } from '@/admin/lib/dates'
import { stateKey, type PublishState } from '@/admin/lib/galleryPublish'

export type HeadAction =
  | 'share' | 'publish' | 'withdraw' | 'previewLink' | 'duplicate' | 'savePreset'
  | 'applyPreset' | 'startPrerelease' | 'stopPrerelease' | 'delete' | 'resumeCopy'

const props = defineProps<{
  gallery: {
    id: string
    title: string | null
    prerelease: boolean
    isExternal: boolean
    canPublish: boolean
    canDelete: boolean
    copy: { done: number; total: number } | null
  }
  state: PublishState
  expiresAt: string | null
  publishable: boolean
  withdrawable: boolean
  hasPresets: boolean
  status: { ok: boolean; message: string; url?: string } | null
}>()

const emit = defineEmits<{ action: [name: HeadAction, opener: HTMLElement | null] }>()

const { t } = useI18n()
const online = useOnline()

const csrf = typeof document !== 'undefined' ? (document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '') : ''
const previewForm = useTemplateRef<HTMLFormElement>('previewForm')
const stateButton = useTemplateRef<InstanceType<typeof Button>>('stateButton')
const moreButton = useTemplateRef<InstanceType<typeof Button>>('moreButton')

const key = computed(() => stateKey(props.state))
const empty = computed(() => props.state.assets === 0)
const subtitle = computed(() => {
  const count = empty.value ? t('galleryRecord.noImages') : t('galleryRecord.imageCount', { count: props.state.assets }, props.state.assets)
  const reach = key.value === 'expired'
    ? (props.expiresAt ? t('galleryRecord.headExpiredOn', { date: shortDate(props.expiresAt) }) : t('galleryRecord.headOffline'))
    : key.value !== 'online'
      ? t('galleryRecord.headOffline')
      : props.expiresAt === null
        ? t('galleryRecord.headOnline')
        : t('galleryRecord.headOnlineUntil', { date: shortDate(props.expiresAt) })
  const changed = key.value === 'online' && props.state.deviates ? [t('galleryRecord.headChanged')] : []

  return [count, reach, ...changed].join(' · ')
})
const stateWord = computed(() => t({
  online: 'galleryRecord.stateOnline',
  draft: 'galleryRecord.stateDraft',
  withdrawn: 'galleryRecord.stateWithdrawn',
  expired: 'galleryRecord.stateExpired',
}[key.value]))
const stateTone = computed(() => ({
  online: 'bg-ok-bg text-ok',
  expired: 'bg-due-bg text-due',
  draft: 'bg-sunk-2 text-ink-2',
  withdrawn: 'bg-sunk-2 text-ink-2',
}[key.value]))
const hasStateMenu = computed(() => props.gallery.canPublish && (props.publishable || props.withdrawable))

const CHIP = 'inline-flex h-8 flex-none items-center gap-2 border-0 px-3 text-body font-semibold max-[640px]:h-11'
const ITEM = 'max-[640px]:min-h-11'

const fromState = (name: HeadAction) => emit('action', name, stateButton.value?.$el as HTMLElement)
const fromMore = (name: HeadAction) => emit('action', name, moreButton.value?.$el as HTMLElement)
</script>

<template>
  <header class="flex flex-none flex-wrap items-center gap-4 border-b border-border px-6 py-4 max-[640px]:gap-2 max-[640px]:px-4 max-[640px]:py-2">
    <Button as-child variant="ghost" size="icon" class="max-[640px]:size-11">
      <Link href="/galerien" :aria-label="$t('galleryRecord.back')"><ArrowLeft /></Link>
    </Button>

    <div class="min-w-0 max-[640px]:flex-1 max-[640px]:basis-0">
      <h1 class="m-0 truncate text-title font-semibold max-[640px]:text-body">{{ gallery.title ?? '—' }}</h1>
      <p class="m-0 truncate text-small text-ink-2">{{ subtitle }}</p>
    </div>

    <div class="flex flex-wrap items-center gap-2 max-[640px]:order-last max-[640px]:basis-full max-[640px]:pl-12">
      <DropdownMenu v-if="hasStateMenu" :modal="false">
        <DropdownMenuTrigger as-child>
          <Button ref="stateButton" type="button" variant="secondary" class="rounded-full" :class="[CHIP, stateTone]">
            <span class="size-2 rounded-full bg-current" />{{ stateWord }}<ChevronDown />
          </Button>
        </DropdownMenuTrigger>
        <DropdownMenuContent force-mount class="data-[state=closed]:hidden">
          <DropdownMenuItem v-if="publishable" :class="ITEM" @select="fromState('publish')">
            {{ $t(key === 'online' ? 'galleryRecord.republish' : 'galleryRecord.goOnline') }}
          </DropdownMenuItem>
          <DropdownMenuItem v-if="withdrawable" :class="ITEM" @select="fromState('withdraw')">{{ $t('galleryRecord.goOffline') }}</DropdownMenuItem>
        </DropdownMenuContent>
      </DropdownMenu>
      <span v-else class="rounded-full" :class="[CHIP, stateTone]"><span class="size-2 rounded-full bg-current" />{{ stateWord }}</span>

      <Chip v-if="gallery.prerelease" tone="warn">{{ $t('galleryRecord.prerelease') }}</Chip>
      <template v-if="gallery.copy">
        <Chip tone="warn">{{ $t('galleryRecord.copying', gallery.copy) }}</Chip>
        <Button type="button" variant="outline" class="text-body max-[640px]:h-11" @click="emit('action', 'resumeCopy', null)">{{ $t('galleryRecord.copyResume') }}</Button>
      </template>
      <span v-if="status" class="flex items-center gap-2" role="status">
        <span class="text-small" :class="status.ok ? 'text-ink-2' : 'text-destructive'">{{ status.message }}</span>
        <Input
          v-if="status.url"
          :model-value="status.url"
          readonly
          type="text"
          class="w-[220px] text-small max-[640px]:h-11"
          @focus="($event.target as HTMLInputElement).select()"
        />
      </span>
    </div>

    <div class="ml-auto flex items-center gap-2">
      <HelpButton />
      <form
        ref="previewForm"
        :action="`/galerien/${gallery.id}/vorschau`"
        method="post"
        target="_blank"
        class="inline-flex max-[640px]:hidden"
      >
        <input type="hidden" name="_token" :value="csrf">
        <Button type="submit" variant="secondary" class="text-body" :disabled="empty"><Eye aria-hidden="true" />{{ $t('galleryRecord.preview') }}</Button>
      </form>

      <!-- R36: modal (reka-ui's default) runs useHideOthers() the moment
           force-mount mounts the content, aria-hiding #app from page load. -->
      <DropdownMenu :modal="false">
        <DropdownMenuTrigger as-child>
          <Button ref="moreButton" type="button" variant="secondary" size="icon" class="max-[640px]:size-11" :aria-label="$t('galleryRecord.more')">
            <Ellipsis />
          </Button>
        </DropdownMenuTrigger>
        <!-- force-mount: Record.test.ts SSR-renders the page, and an unmounted
             menu would leave its rules untestable. -->
        <DropdownMenuContent force-mount align="end" class="data-[state=closed]:hidden">
          <DropdownMenuItem class="min-[641px]:hidden" :class="ITEM" :disabled="empty" @select="previewForm?.submit()">{{ $t('galleryRecord.preview') }}</DropdownMenuItem>
          <DropdownMenuItem v-if="gallery.canPublish && !gallery.isExternal" :class="ITEM" @select="fromMore('previewLink')">{{ $t('galleryRecord.createPreviewLink') }}</DropdownMenuItem>
          <DropdownMenuItem v-if="!gallery.isExternal" :class="ITEM" @select="fromMore('duplicate')">{{ $t('galleryRecord.duplicate') }}</DropdownMenuItem>
          <DropdownMenuItem :class="ITEM" @select="fromMore('savePreset')">{{ $t('galleryRecord.saveAsPreset') }}</DropdownMenuItem>
          <DropdownMenuItem v-if="hasPresets" :class="ITEM" @select="fromMore('applyPreset')">{{ $t('galleryRecord.applyPreset') }}</DropdownMenuItem>
          <!-- R39: only offerable before the first publish — the same state
               GalleryPrereleaseController guards server-side. -->
          <DropdownMenuItem v-if="gallery.canPublish && !gallery.isExternal && !gallery.prerelease && state.published === null" :class="ITEM" @select="fromMore('startPrerelease')">{{ $t('galleryRecord.prerelease') }}</DropdownMenuItem>
          <DropdownMenuItem v-if="gallery.canPublish && gallery.prerelease" :class="ITEM" @select="fromMore('stopPrerelease')">{{ $t('galleryRecord.prereleaseStop') }}</DropdownMenuItem>
          <DropdownMenuItem v-if="withdrawable" :class="ITEM" @select="fromMore('withdraw')">{{ $t('galleryRecord.withdraw') }}</DropdownMenuItem>
          <DropdownMenuItem v-if="gallery.canDelete" class="text-destructive" :class="ITEM" @select="fromMore('delete')">{{ $t('common.delete') }}</DropdownMenuItem>
        </DropdownMenuContent>
      </DropdownMenu>

      <Button type="button" :variant="empty ? 'secondary' : 'default'" class="text-body max-[640px]:h-11" :disabled="empty || !online" @click="emit('action', 'share', $event.currentTarget as HTMLElement)">
        {{ $t('galleryRecord.share') }}
      </Button>
    </div>
  </header>
</template>
