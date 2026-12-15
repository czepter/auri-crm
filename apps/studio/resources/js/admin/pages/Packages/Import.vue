<script setup lang="ts">
import { ref } from 'vue'
import { router } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import AdminLayout from '@/admin/layouts/AdminLayout.vue'
import FormShell from '@/ui/page/FormShell.vue'
import Card from '@/ui/page/Card.vue'
import { Button } from '@/ui/button'
import { Field } from '@/ui/field'
import { Input } from '@/ui/input'
import { formatEurosRounded } from '@/lib/money'

type Proposal = {
  name: string
  description: string | null
  price: number
  items: { title: string; quantity: number; unit_price: number | null }[]
}

const { t } = useI18n()

const url = ref('')
const proposals = ref<(Proposal & { accepted?: boolean })[] | null>(null)
const error = ref<string>()
const loading = ref(false)
const saving = ref(false)

async function load() {
  loading.value = true
  error.value = undefined
  proposals.value = null

  try {
    const response = await fetch('/pakete/import/vorschau', {
      method: 'POST',
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '',
      },
      body: JSON.stringify({ url: url.value }),
    })
    const data = await response.json()

    if (response.ok) proposals.value = data.proposals
    else error.value = data.errors?.url?.[0] ?? t('packages.importFailed')
  } catch {
    error.value = t('packages.importFailed')
  } finally {
    loading.value = false
  }
}

function accept(proposal: Proposal & { accepted?: boolean }) {
  const { name, description, items } = proposal

  saving.value = true
  router.post('/pakete/import', { name, description, items }, {
    preserveState: true,
    preserveScroll: true,
    onSuccess: () => { proposal.accepted = true },
    onError: (errors) => { error.value = Object.values(errors)[0] },
    onFinish: () => { saving.value = false },
  })
}
</script>

<template>
  <AdminLayout active="pakete">
    <FormShell :kicker="$t('packages.title')" kicker-href="/pakete" :title="$t('packages.import')">
      <div class="flex flex-col gap-2">
        <form class="mb-6 flex items-end gap-2" @submit.prevent="load">
          <Field id="website" class="min-w-0 flex-1" :label="$t('packages.importUrl')" :error="error">
            <Input id="website" v-model="url" inputmode="url" required />
          </Field>
          <Button type="submit" :variant="proposals?.length ? 'outline' : 'default'" :disabled="loading">{{ $t('packages.importLoad') }}</Button>
        </form>

        <p v-if="proposals && !proposals.length" class="text-body text-ink-2">{{ $t('packages.importEmpty') }}</p>

        <Card v-for="(proposal, index) in proposals" :key="index" :title="proposal.name">
          <template #meta>
            <span class="tabular-nums text-ink-2">{{ formatEurosRounded(proposal.price) }}</span>
          </template>
          <template #action>
            <Button variant="outline" type="button" :disabled="saving || proposal.accepted" @click.stop="accept(proposal)">
              {{ proposal.accepted ? $t('packages.importAccepted') : $t('packages.importAccept') }}
            </Button>
          </template>
          <p v-if="proposal.description" class="mb-2 text-body">{{ proposal.description }}</p>
          <ul class="text-body text-ink-2">
            <li v-for="(item, position) in proposal.items.slice(1)" :key="position">{{ item.title }}</li>
          </ul>
        </Card>
      </div>
    </FormShell>
  </AdminLayout>
</template>
