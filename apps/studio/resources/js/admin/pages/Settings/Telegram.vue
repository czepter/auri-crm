<script setup lang="ts">
import { computed, watch } from 'vue'
import { router, useForm } from '@inertiajs/vue3'
import AdminLayout from '@/admin/layouts/AdminLayout.vue'
import FormSection from '@/ui/page/FormSection.vue'
import FormShell from '@/ui/page/FormShell.vue'
import SettingsNav from '@/admin/components/settings/SettingsNav.vue'
import Chip from '@/ui/page/Chip.vue'
import { Button } from '@/ui/button'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/ui/select'
import { Switch } from '@/ui/switch'
import { saveState } from '@/admin/lib/autosave'

type When = 'immediate' | 'hourly'
type EventKey = 'tasks' | 'drafts' | 'reply' | 'escalation'
type Person = { id: string; name: string; roleLabel: string; username: string | null; self: boolean; status: 'connected' | 'pending' | 'none' }

const props = defineProps<{
  enabled: boolean
  link: string | null
  canEdit: boolean
  people: Person[]
  events: { key: EventKey; on: boolean; when: When }[]
}>()

const form = useForm({ events: Object.fromEntries(props.events.map(({ key, on, when }) => [key, { on, when }])) as Record<EventKey, { on: boolean; when: When }> })

const anyConnected = computed(() => props.people.some((person) => person.status === 'connected'))
const live = computed(() => props.enabled && anyConnected.value)

const TONE = { connected: 'success', pending: 'warn', none: 'neutral' } as const

const initials = (name: string) =>
  name.trim().split(/\s+/).filter(Boolean).slice(0, 2).map((word) => word[0]).join('').toUpperCase()

const connect = () => router.post('/einstellungen/telegram/verbinden', {}, { preserveScroll: true })
const disconnect = () => router.delete('/einstellungen/telegram', { preserveScroll: true })
const save = () => form.patch('/einstellungen/telegram', { preserveScroll: true })

watch(() => props.link, (link) => link && window.open(link, '_blank', 'noopener'))
</script>

<template>
  <AdminLayout active="einstellungen">
    <FormShell :kicker="$t('settings.kicker')" :title="$t('settings.telegramTitle')" :state="canEdit ? saveState([form]) : undefined">
      <template #nav><SettingsNav active="telegram" /></template>

      <div v-if="!enabled" class="flex flex-col gap-1">
        <p class="m-0 text-body">{{ $t('settings.telegramNotConfigured') }}</p>
        <p class="m-0 text-small text-ink-2">
          {{ $t('settings.telegramNotConfiguredHint') }}
          <a class="text-ink underline" href="https://t.me/BotFather" target="_blank" rel="noopener">{{ $t('settings.telegramBotFather') }}</a>
        </p>
      </div>

      <div v-else class="min-w-0">
        <FormSection :title="$t('settings.telegramLink')">
          <div
            v-for="person in people"
            :key="person.id"
            class="flex items-center gap-2 py-2 border-t border-rule first:border-t-0"
          >
            <span class="flex size-8 flex-none items-center justify-center rounded-full bg-sunk-2 text-small font-semibold text-ink-2">{{ initials(person.name) }}</span>
            <span class="min-w-0 flex-1">
              <span class="block truncate text-body font-semibold">{{ person.name }}</span>
              <span class="block text-small text-ink-2">{{ person.roleLabel }}</span>
            </span>

            <Chip :tone="TONE[person.status]">
              <template v-if="person.status === 'connected'">{{ $t('settings.telegramConnected') }}<template v-if="person.username"> @{{ person.username }}</template></template>
              <template v-else-if="person.status === 'pending'">{{ $t('settings.telegramPending') }}</template>
              <template v-else>{{ $t('settings.telegramNone') }}</template>
            </Chip>

            <template v-if="person.self">
              <Button v-if="person.status === 'connected'" variant="ghost" @click="disconnect">{{ $t('settings.telegramDisconnect') }}</Button>
              <template v-else>
                <Button v-if="link" as="a" :href="link" target="_blank" rel="noopener" variant="secondary">{{ $t('settings.telegramOpen') }}</Button>
                <Button v-else-if="person.status === 'pending'" variant="ghost" @click="connect">{{ $t('settings.telegramRenew') }}</Button>
                <Button v-else variant="secondary" @click="connect">{{ $t('settings.telegramConnect') }}</Button>
              </template>
            </template>
          </div>
        </FormSection>

        <FormSection :title="$t('settings.telegramEvents')">
          <div class="flex justify-end pb-2 text-small font-semibold text-ink-2">
            <span class="w-[200px]">{{ $t('settings.telegramWhen') }}</span>
          </div>
          <div
            v-for="event in events"
            :key="event.key"
            class="flex items-center gap-4 py-2 border-t border-rule first:border-t-0"
          >
            <template v-if="canEdit">
              <Switch v-if="live" :id="`telegram-${event.key}`" v-model="form.events[event.key].on" @update:model-value="save" />
              <Switch v-else :id="`telegram-${event.key}`" :model-value="false" disabled />
              <label class="min-w-0 flex-1 text-body" :for="`telegram-${event.key}`">{{ $t(`settings.telegramEvent${event.key[0].toUpperCase()}${event.key.slice(1)}`) }}</label>
              <Select v-model="form.events[event.key].when" @update:model-value="save">
                <SelectTrigger class="w-[200px]" :disabled="!live || !form.events[event.key].on">
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="immediate">{{ $t('settings.telegramImmediate') }}</SelectItem>
                  <SelectItem value="hourly">{{ $t('settings.telegramHourly') }}</SelectItem>
                </SelectContent>
              </Select>
            </template>
            <template v-else>
              <span class="min-w-0 flex-1 text-body">{{ $t(`settings.telegramEvent${event.key[0].toUpperCase()}${event.key.slice(1)}`) }}</span>
              <span class="w-[200px] text-body text-ink-2">{{ live && event.on ? $t(event.when === 'hourly' ? 'settings.telegramHourly' : 'settings.telegramImmediate') : $t('settings.telegramOff') }}</span>
            </template>
          </div>
        </FormSection>
      </div>
    </FormShell>
  </AdminLayout>
</template>
