<script setup lang="ts">
import type { Stand } from '@/admin/lib/documentState'

defineProps<{ stand?: Stand | null; subjectTitle?: string }>()
</script>

<template>
  <div class="@container">
    <div class="grid items-start gap-8 @[900px]:grid-cols-[minmax(0,1fr)_400px]">
      <div class="order-2 min-w-0 @[900px]:order-none">
        <slot />
      </div>

      <div class="contents @[900px]:flex @[900px]:flex-col @[900px]:gap-4">
        <section v-if="stand || $slots.status" class="surface-card order-1 p-6 max-[640px]:p-4 @[900px]:order-none">
          <h2 class="m-0 mb-4 text-small font-semibold text-ink-2">{{ $t('documentLayout.status') }}</h2>
          <p v-if="stand" class="m-0" :class="stand.tone === 'danger' && 'text-destructive'">{{ stand.text }}</p>
          <div v-if="$slots.status" :class="stand && 'mt-4'"><slot name="status" /></div>
        </section>

        <section v-if="$slots.subject" class="surface-card order-3 p-6 max-[640px]:p-4 @[900px]:order-none">
          <h2 class="m-0 mb-4 text-small font-semibold text-ink-2">{{ subjectTitle }}</h2>
          <slot name="subject" />
        </section>

        <section v-if="$slots.history" class="surface-card order-4 p-6 max-[640px]:p-4 @[900px]:order-none">
          <h2 class="m-0 mb-4 text-small font-semibold text-ink-2">{{ $t('documentLayout.history') }}</h2>
          <slot name="history" />
        </section>

        <div v-if="$slots.danger" class="order-5 @[900px]:order-none">
          <slot name="danger" />
        </div>
      </div>
    </div>
  </div>
</template>
