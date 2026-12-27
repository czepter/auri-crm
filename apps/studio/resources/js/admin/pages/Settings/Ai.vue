<script setup lang="ts">
import { computed, ref } from 'vue'
import { router } from '@inertiajs/vue3'
import AdminLayout from '@/admin/layouts/AdminLayout.vue'
import FormSection from '@/ui/page/FormSection.vue'
import FormShell from '@/ui/page/FormShell.vue'
import SettingsNav from '@/admin/components/settings/SettingsNav.vue'
import { Button } from '@/ui/button'
import { ChoiceGroup } from '@/ui/choice-group'
import { Field } from '@/ui/field'
import { Input } from '@/ui/input'
import { Label } from '@/ui/label'
import { Switch } from '@/ui/switch'

type Provider = 'anthropic' | 'openai' | 'mistral'

const props = defineProps<{
  ai: {
    enabled: boolean
    active: boolean
    status: 'off' | 'connected' | 'error'
    last4: string | null
    config: { provider?: Provider; model?: string }
    error: string | null
  }
  configured: boolean
  canManage: boolean
  models: Record<Provider, string[]>
}>()

const PROVIDERS: { value: Provider; label: string }[] = [
  { value: 'anthropic', label: 'Anthropic' },
  { value: 'openai', label: 'OpenAI' },
  { value: 'mistral', label: 'Mistral' },
]

const enabled = ref(props.ai.enabled)
const provider = ref<Provider>(props.ai.config.provider ?? 'anthropic')
const model = ref(props.ai.config.model ?? '')
const secret = ref('')
const busy = ref<'save' | 'test' | 'remove' | null>(null)
const error = ref<string | null>(null)

const status = computed(() => (props.ai.enabled ? props.ai.status : 'off'))
const providerLabel = computed(() => PROVIDERS.find((entry) => entry.value === provider.value)?.label)

async function call(action: 'save' | 'test' | 'remove', method: string, url: string, body?: object) {
  busy.value = action
  error.value = null
  const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? ''

  try {
    const response = await fetch(url, {
      method,
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': token },
      body: body ? JSON.stringify(body) : undefined,
    })

    if (!response.ok) {
      error.value = (await response.json().catch(() => null))?.message ?? String(response.status)

      return
    }

    secret.value = ''
    router.reload({ only: ['ai'] })
  } finally {
    busy.value = null
  }
}

function save() {
  call('save', 'PUT', '/einstellungen/integrationen/ai', {
    enabled: enabled.value,
    config: { provider: provider.value, model: model.value || null },
    ...(secret.value ? { secret: secret.value } : {}),
  })
}
</script>

<template>
  <AdminLayout active="einstellungen">
    <FormShell :kicker="$t('settings.kicker')" :title="$t('settings.navAi')">
      <template #nav><SettingsNav active="ai" /></template>

      <template #status>
        <span
          class="rounded-[var(--r-sm)] px-2 py-1 text-small font-semibold"
          :class="{ 'bg-sunk text-ink-2': status === 'off', 'bg-late-bg text-destructive': status === 'error', 'bg-ok-bg text-ok': status === 'connected' }"
          data-testid="ai-status"
        >{{ $t(`settings.aiStatus.${status}`) }}</span>
      </template>

      <div v-if="!configured" class="flex flex-col gap-1">
        <p class="m-0 text-body">{{ $t('settings.aiNotConfigured') }}</p>
        <p class="m-0 text-small text-ink-2">{{ $t('settings.aiNotConfiguredHint') }}</p>
      </div>

      <form v-else-if="canManage" class="min-w-0" @submit.prevent="save">
        <FormSection :title="$t('settings.aiOn')">
          <div class="flex items-center gap-2">
            <Switch id="ai-on" v-model="enabled" />
            <Label for="ai-on">{{ $t('settings.aiOn') }}</Label>
          </div>
        </FormSection>

        <FormSection :title="$t('settings.aiProvider')">
          <div class="flex flex-col gap-4">
            <ChoiceGroup v-model="provider" :options="PROVIDERS" />
            <Field v-slot="{ id }" :label="$t('settings.aiModel')">
              <Input :id="id" v-model="model" type="text" list="ai-models" :placeholder="models[provider][0]" />
              <datalist id="ai-models">
                <option v-for="name in models[provider]" :key="name" :value="name" />
              </datalist>
            </Field>
            <Field v-slot="{ id }" :label="$t('settings.aiKey')" :error="error ?? undefined">
              <Input :id="id" v-model="secret" type="password" autocomplete="off" :placeholder="ai.last4 ? `••••${ai.last4}` : undefined" />
            </Field>
            <p v-if="ai.status === 'error' && ai.error" class="m-0 text-small text-destructive">{{ ai.error }}</p>
          </div>
        </FormSection>

        <FormSection :title="$t('settings.aiDpaTitle')">
          <p class="m-0 text-small text-ink-2">{{ $t('settings.aiDpa') }}</p>
        </FormSection>

        <div class="mt-6 flex items-center gap-2">
          <Button type="submit" :state="busy === 'save' ? 'loading' : 'idle'" :disabled="busy !== null">{{ $t('settings.numberingSave') }}</Button>
          <Button
            v-if="ai.last4"
            variant="outline"
            type="button"
            :state="busy === 'test' ? 'loading' : 'idle'"
            :disabled="busy !== null"
            @click="call('test', 'POST', '/einstellungen/integrationen/ai/test')"
          >{{ $t('settings.aiTest') }}</Button>
          <Button
            v-if="ai.last4"
            variant="ghost"
            type="button"
            class="ml-auto"
            :disabled="busy !== null"
            @click="call('remove', 'DELETE', '/einstellungen/integrationen/ai')"
          >{{ $t('settings.aiRemove') }}</Button>
        </div>
      </form>

      <dl v-else class="m-0 grid grid-cols-[168px_minmax(0,1fr)] gap-x-8 gap-y-2 text-body">
        <dt class="font-semibold">{{ $t('settings.aiProvider') }}</dt>
        <dd class="m-0">{{ providerLabel }}</dd>
        <dt class="font-semibold">{{ $t('settings.aiModel') }}</dt>
        <dd class="m-0">{{ ai.config.model || models[provider][0] }}</dd>
        <dt class="font-semibold">{{ $t('settings.aiKey') }}</dt>
        <dd class="m-0">{{ ai.last4 ? `••••${ai.last4}` : '—' }}</dd>
      </dl>
    </FormShell>
  </AdminLayout>
</template>
