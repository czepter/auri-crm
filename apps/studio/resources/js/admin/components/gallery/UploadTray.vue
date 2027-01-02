<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { X } from 'lucide-vue-next'
import { Button } from '@/ui/button'

export interface TrayRow {
  key: string
  file: File
  name: string
  size: number
  loaded: number
  status: 'queued' | 'uploading' | 'done' | 'error'
  percent: number
  /** Set only when a resumed session landed in a different set than the one open — see multipartUpload.ts's own doc comment. */
  redirectedTo?: string
  /** Readable failure reason when the server gave one; the generic "Nicht hochgeladen" otherwise. */
  error?: string
}

const props = defineProps<{ rows: TrayRow[]; precheck?: { cause?: string } | null }>()
const emit = defineEmits<{ cancel: []; retry: []; retryOne: [key: string]; recheck: []; close: [] }>()
const { t } = useI18n()

const done = computed(() => props.rows.filter((row) => row.status === 'done').length)
const failed = computed(() => props.rows.filter((row) => row.status === 'error'))
const alerting = computed(() => state.value === 'partial' || Boolean(props.precheck))

const state = computed(() => {
  if (props.rows.some((row) => row.status === 'uploading' || row.status === 'queued')) return 'uploading'

  return failed.value.length > 0 ? 'partial' : 'done'
})

// ponytail: bytes arrive per part (fetch has no upload progress), so the bar steps by whole parts.
const percent = computed(() => {
  const total = props.rows.reduce((sum, row) => sum + row.size, 0)
  const loaded = props.rows.reduce((sum, row) => sum + (row.status === 'done' ? row.size : row.loaded), 0)

  return total === 0 ? 0 : Math.round((loaded / total) * 100)
})

const precheckText = computed(() =>
  props.precheck?.cause ??
  [t('media.precheckFailed'), done.value === 0 ? t('media.nothingTransferred') : null, t('media.tryAgain')].filter(Boolean).join(' '),
)

const touch = 'text-body max-[640px]:h-11'
</script>

<template>
  <div
    v-if="rows.length > 0 || precheck"
    :key="alerting ? 'alert' : 'status'"
    :role="alerting ? 'alert' : 'status'"
    class="fixed right-6 bottom-6 z-40 w-[400px] rounded-lg border border-input bg-background p-4 text-body max-[640px]:right-2 max-[640px]:bottom-[calc(3.5rem+env(safe-area-inset-bottom)+8px)] max-[640px]:left-2 max-[640px]:w-auto"
  >
    <div class="flex items-center justify-between gap-2">
      <b v-if="rows.length > 0" class="font-semibold tabular-nums">
        {{ state === 'done' ? $t('media.uploadDone', done) : $t('media.uploadProgress', { done, total: rows.length }) }}
      </b>
      <p v-else class="m-0">{{ precheckText }}</p>
      <Button
        v-if="state !== 'uploading'"
        type="button"
        variant="ghost"
        size="icon"
        class="shrink-0 max-[640px]:size-11"
        :aria-label="$t('common.close')"
        @click="emit('close')"
      >
        <X />
      </Button>
    </div>

    <template v-if="state === 'uploading'">
      <div
        class="my-2 h-2 overflow-hidden rounded-full bg-sunk-2"
        role="progressbar"
        :aria-label="$t('media.progressLabel')"
        :aria-valuenow="percent"
        aria-valuemin="0"
        aria-valuemax="100"
      >
        <i class="block h-full bg-ring" :style="{ width: `${percent}%` }" />
      </div>
      <div class="flex justify-end">
        <Button type="button" variant="ghost" :class="[touch, 'px-4']" @click="emit('cancel')">{{ $t('common.cancel') }}</Button>
      </div>
    </template>

    <ul v-if="rows.length > 0" class="m-0 mt-2 max-h-56 list-none overflow-y-auto p-0">
      <li
        v-for="row in rows"
        :key="row.key"
        :data-upload-row="row.name"
        :data-upload-status="row.status"
        class="flex flex-col gap-1 border-t border-border py-2 text-small"
      >
        <div class="flex items-center justify-between gap-2">
          <span class="min-w-0 truncate text-foreground">{{ row.name }}</span>
          <span v-if="row.status === 'done'" class="shrink-0 text-ok">
            {{ row.redirectedTo ? $t('media.landedIn', { set: row.redirectedTo }) : $t('media.fileDone') }}
          </span>
          <span v-else-if="row.status === 'uploading'" class="shrink-0 tabular-nums text-ink-2">{{ row.percent }} %</span>
          <span v-else-if="row.status === 'queued'" class="shrink-0 text-ink-2">{{ $t('media.fileQueued') }}</span>
          <Button
            v-else
            type="button"
            variant="outline"
            size="sm"
            data-upload-retry
            class="shrink-0 max-[640px]:h-11"
            :aria-label="$t('media.retryOne', { name: row.name })"
            @click="emit('retryOne', row.key)"
          >
            {{ $t('media.retryFile') }}
          </Button>
        </div>

        <div
          v-if="row.status === 'uploading'"
          class="h-1 overflow-hidden rounded-full bg-sunk-2"
          role="progressbar"
          :aria-label="row.name"
          :aria-valuenow="row.percent"
          aria-valuemin="0"
          aria-valuemax="100"
        >
          <i class="block h-full bg-ring" :style="{ width: `${row.percent}%` }" />
        </div>

        <p v-if="row.status === 'error'" class="m-0 text-small text-late">{{ row.error ?? $t('media.failed') }}</p>
      </li>
    </ul>

    <Button
      v-if="state === 'partial' && failed.length > 1"
      type="button"
      :class="[touch, 'mt-2 w-full']"
      @click="emit('retry')"
    >
      {{ $t('media.retryMany', { count: failed.length }) }}
    </Button>

    <p v-if="precheck && rows.length > 0" class="m-0 mt-2 border-t border-border pt-2">{{ precheckText }}</p>
    <Button v-if="precheck" type="button" :class="[touch, 'mt-2 px-4']" @click="emit('recheck')">{{ $t('media.recheck') }}</Button>
  </div>
</template>
