<script setup lang="ts">
import { Link } from '@inertiajs/vue3'

defineProps<{ active: 'inbox' | 'drafts'; drafts: number }>()
</script>

<template>
  <nav class="mb-4 flex border-b border-rule text-small font-semibold">
    <Link
      v-for="tab in [
        { key: 'inbox', href: '/posteingang', label: $t('inbox.tabInbox'), count: 0 },
        { key: 'drafts', href: '/posteingang/entwuerfe', label: $t('inbox.draftsTitle'), count: drafts },
      ]"
      :key="tab.key"
      :href="tab.href"
      class="inline-flex min-h-10 items-center px-3 no-underline"
      :class="tab.key === active ? 'text-foreground [background:linear-gradient(var(--ink),var(--ink))_bottom/100%_2px_no-repeat]' : 'text-ink-2 hover:text-foreground'"
      :aria-current="tab.key === active ? 'page' : undefined"
    >
      {{ tab.label }}<span v-if="tab.count" class="ml-1">{{ tab.count }}</span>
    </Link>
  </nav>
</template>
