<script setup lang="ts">
import { ref } from 'vue'
import PaperSheet from '@/admin/components/quote/PaperSheet.vue'
import { Button } from '@/ui/button'
import { ChoiceGroup } from '@/ui/choice-group'

const props = defineProps<{ url: string }>()

const html = ref('')
const pages = ref(0)
const failed = ref(false)
const fit = ref(true)

async function load() {
  failed.value = false
  pages.value = 0

  try {
    const response = await fetch(props.url, { headers: { Accept: 'text/html' } })

    // An expired session answers with a redirect to the login page.
    if (!response.ok || response.redirected) failed.value = true
    else if (response.headers.get('content-type')?.includes('application/json')) pages.value = (await response.json()).pages
    else html.value = await response.text()
  } catch {
    failed.value = true
  }
}

function imageFailed() {
  pages.value = 0
  failed.value = true
}

load()
</script>

<template>
  <section class="flex min-w-0 flex-col">
    <div class="flex items-center gap-2 border-b border-border pb-2">
      <span class="mb-1 text-small font-semibold text-faint">{{ $t('quotes.preview') }}</span>

      <ChoiceGroup
        v-if="html || pages"
        :model-value="fit ? 'fit' : 'full'"
        :options="[{ value: 'fit', label: $t('quotes.zoomFit') }, { value: 'full', label: $t('quotes.zoomFull') }]"
        class="ml-auto"
        @update:model-value="(value) => (fit = value === 'fit')"
      />
    </div>

    <PaperSheet v-if="html" :html="html" :fit="fit" />

    <div v-else-if="pages" class="mt-6 shrink-0 overflow-x-auto overflow-y-hidden bg-sunk p-4 [scrollbar-width:none]">
      <div class="mx-auto flex flex-col gap-4" :class="fit ? 'w-full max-w-[794px]' : 'w-[794px]'">
        <img
          v-for="page in pages"
          :key="page"
          class="block aspect-[auto_210/297] h-auto w-full bg-white ring-1 ring-rule"
          :loading="page > 1 ? 'lazy' : 'eager'"
          :src="`${url}/${page}`"
          :alt="page > 1 ? `${$t('quotes.preview')} ${page}` : $t('quotes.preview')"
          @error="imageFailed"
        />
      </div>
    </div>

    <div v-else-if="failed" role="alert" class="mt-6 flex flex-col items-start gap-2">
      <p class="m-0">{{ $t('quotes.previewFailed') }}</p>
      <Button variant="outline" type="button" @click="load">{{ $t('help.retry') }}</Button>
    </div>

    <div v-else aria-busy="true" class="mx-auto mt-6 aspect-[210/297] w-full max-w-[794px] animate-pulse bg-sunk motion-reduce:animate-none"></div>
  </section>
</template>
