<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3'
import AdminLayout from '@/admin/layouts/AdminLayout.vue'
import { shortDate } from '@/admin/lib/dates'
import FormShell from '@/ui/page/FormShell.vue'
import { Button } from '@/ui/button'
import { DatePicker } from '@/ui/date-picker'
import { Input } from '@/ui/input'
import { Label } from '@/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/ui/select'

defineProps<{
  campaigns: { id: string; name: string; date: string; projectType: string | null; activeWithinMonths: number | null }[]
  projectTypes: { key: string; name: string }[]
}>()

const ANY = 'alle'
const form = useForm({ name: '', date: '', project_type_key: ANY, active_within_months: '' })

function add() {
  form
    .transform((data) => ({
      ...data,
      project_type_key: data.project_type_key === ANY ? null : data.project_type_key,
      active_within_months: data.active_within_months === '' ? null : Number(data.active_within_months),
    }))
    .post('/aktionen', { preserveScroll: true, onSuccess: () => form.reset() })
}
</script>

<template>
  <AdminLayout active="aktionen">
    <FormShell :title="$t('settings.campaignsLabel')" wide>
      <div class="flex items-start gap-8 max-[900px]:flex-col">
        <div v-if="campaigns.length" class="min-w-0 max-w-[780px] flex-1">
          <div v-for="campaign in campaigns" :key="campaign.id" class="flex items-center gap-2 py-3 border-t border-rule first:border-t-0 text-body">
            <span class="min-w-0 flex-1 truncate">{{ campaign.name }}</span>
            <span class="w-28 tabular-nums">{{ shortDate(campaign.date) }}</span>
            <span class="w-36 truncate text-ink-2">{{ campaign.projectType ?? $t('settings.campaignAnyType') }}</span>
            <Button variant="secondary" type="button" @click="router.delete(`/aktionen/${campaign.id}`, { preserveScroll: true })">
              {{ $t('settings.campaignDelete') }}
            </Button>
          </div>
        </div>

        <form class="sticky top-6 grid w-[320px] flex-none gap-4 max-[900px]:w-full" @submit.prevent="add">
          <h2 class="text-body font-semibold">{{ $t('settings.campaignAdd') }}</h2>
          <div class="flex min-w-0 flex-col gap-2">
            <Label for="campaign-name">{{ $t('settings.campaignName') }}</Label>
            <Input id="campaign-name" v-model="form.name" type="text" maxlength="255" />
            <p v-if="form.errors.name" class="text-small text-destructive">{{ form.errors.name }}</p>
          </div>
          <div class="flex min-w-0 flex-col gap-2">
            <Label for="campaign-date">{{ $t('settings.campaignDate') }}</Label>
            <DatePicker id="campaign-date" v-model="form.date" />
            <p v-if="form.errors.date" class="text-small text-destructive">{{ form.errors.date }}</p>
          </div>
          <div class="flex min-w-0 flex-col gap-2">
            <Label for="campaign-type">{{ $t('settings.campaignProjectType') }}</Label>
            <Select v-model="form.project_type_key">
              <SelectTrigger id="campaign-type"><SelectValue /></SelectTrigger>
              <SelectContent>
                <SelectItem :value="ANY">{{ $t('settings.campaignAnyType') }}</SelectItem>
                <SelectItem v-for="type in projectTypes" :key="type.key" :value="type.key">{{ type.name }}</SelectItem>
              </SelectContent>
            </Select>
          </div>
          <div class="flex min-w-0 flex-col gap-2">
            <Label for="campaign-active">{{ $t('settings.campaignActiveWithin') }} <em>{{ $t('settings.optional') }}</em></Label>
            <Input id="campaign-active" v-model="form.active_within_months" type="number" min="1" max="120" />
            <p v-if="form.errors.active_within_months" class="text-small text-destructive">{{ form.errors.active_within_months }}</p>
          </div>
          <div>
            <Button type="submit" :disabled="form.processing">{{ $t('settings.campaignAdd') }}</Button>
          </div>
        </form>
      </div>
    </FormShell>
  </AdminLayout>
</template>
