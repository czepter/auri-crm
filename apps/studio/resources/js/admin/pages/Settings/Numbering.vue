<script setup lang="ts">
import { computed } from 'vue'
import { useForm } from '@inertiajs/vue3'
import AdminLayout from '@/admin/layouts/AdminLayout.vue'
import FormShell from '@/ui/page/FormShell.vue'
import SettingsNav from '@/admin/components/settings/SettingsNav.vue'
import { Alert, AlertDescription, AlertTitle } from '@/ui/alert'
import { Button } from '@/ui/button'
import { Input } from '@/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/ui/select'
import { Label } from '@/ui/label'
import { saveState } from '@/admin/lib/autosave'
import { formatGermanList, liveNumberPreview, lockedRanges, orderNumberRanges } from '@/admin/lib/numberingPreview'

const props = defineProps<{ ranges: App.Settings.Data.NumberRangeData[] }>()

const orderedRanges = computed(() => orderNumberRanges(props.ranges))
const locked = computed(() => lockedRanges(orderedRanges.value))
const currentYear = new Date().getFullYear()
const nextYear = currentYear + 1

const forms = Object.fromEntries(
  props.ranges.map((range) => [
    range.id,
    useForm({
      prefix: range.prefix,
      reset_rule: range.resetRule,
      starting_counter: range.startingCounter,
    }),
  ]),
)

function previewFor(range: App.Settings.Data.NumberRangeData): string {
  const form = forms[range.id]
  return liveNumberPreview(range, {
    prefix: form.prefix,
    reset_rule: form.reset_rule,
    starting_counter: Number(form.starting_counter),
  }, currentYear)
}

const invoiceRange = computed(() => orderedRanges.value.find((range) => range.documentType === 'invoice'))
const hasYearlyLocked = computed(() => locked.value.some((range) => range.resetRule === 'yearly'))

function save(rangeId: string) {
  forms[rangeId].patch(`/einstellungen/nummernkreise/${rangeId}`, { preserveScroll: true })
}
</script>

<template>
  <AdminLayout active="einstellungen">
    <FormShell
      :kicker="$t('settings.backToAll')"
      kicker-href="/einstellungen"
      :title="invoiceRange ? $t('settings.numberingNextInvoiceTitle', { number: previewFor(invoiceRange) }) : $t('settings.numberingTitle')"
      :state="saveState(Object.values(forms))"
      wide
    >
      <template #nav><SettingsNav active="numbering" /></template>

      <section class="surface-card rounded-[var(--r-lg)] p-6 max-[640px]:p-4">
        <div class="mb-4 flex flex-wrap items-baseline justify-between gap-2">
          <h2 class="text-body font-semibold">{{ $t('settings.numberingTitle') }}</h2>
          <span class="text-small text-muted-foreground">{{ $t('settings.numberingChangeWarning') }}</span>
        </div>

        <div class="overflow-x-auto max-[640px]:hidden">
          <table class="w-full border-collapse text-left">
            <thead>
              <tr class="border-b border-border text-small text-muted-foreground">
                <th class="py-3 pr-3 font-normal">{{ $t('settings.numberingDocument') }}</th>
                <th class="px-3 py-3 font-normal">{{ $t('settings.numberingPrefix') }}</th>
                <th class="px-3 py-3 font-normal">{{ $t('settings.numberingResetRule') }}</th>
                <th class="px-3 py-3 font-normal">{{ $t('settings.numberingStartingCounter') }}</th>
                <th class="py-3 pl-3 text-right font-normal">{{ $t('settings.numberingNextColumn') }}</th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="range in orderedRanges"
                :key="range.id"
                class="border-b border-border align-middle last:border-b-0"
              >
                <td class="py-3 pr-3 text-body font-semibold text-foreground whitespace-nowrap">
                  {{ range.documentTypeLabel }}
                </td>
                <td class="px-3 py-3">
                  <Input
                    :id="`prefix-${range.id}`"
                    v-model="forms[range.id].prefix"
                    class="w-[120px]"
                    type="text"
                    maxlength="8"
                    :aria-label="`${$t('settings.numberingPrefix')} ${range.documentTypeLabel}`"
                    @keydown.enter.prevent="save(range.id)"
                  />
                  <p v-if="forms[range.id].errors.prefix" class="mt-1 text-small text-destructive">
                    {{ forms[range.id].errors.prefix }}
                  </p>
                </td>
                <td class="px-3 py-3">
                  <Select
                    :model-value="forms[range.id].reset_rule"
                    @update:model-value="(value) => (forms[range.id].reset_rule = String(value))"
                  >
                    <SelectTrigger
                      :id="`reset-rule-${range.id}`"
                      class="w-[148px]"
                      :aria-label="`${$t('settings.numberingResetRule')} ${range.documentTypeLabel}`"
                    >
                      <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                      <SelectItem value="yearly">{{ $t('settings.numberingResetRuleYearly') }}</SelectItem>
                      <SelectItem value="continuous">{{ $t('settings.numberingResetRuleContinuous') }}</SelectItem>
                    </SelectContent>
                  </Select>
                  <p v-if="forms[range.id].errors.reset_rule" class="mt-1 text-small text-destructive">
                    {{ forms[range.id].errors.reset_rule }}
                  </p>
                </td>
                <td class="px-3 py-3">
                  <Input
                    :id="`starting-counter-${range.id}`"
                    v-model.number="forms[range.id].starting_counter"
                    class="w-[120px] tabular-nums"
                    type="number"
                    min="1"
                    :disabled="!range.canSetStartingCounter"
                    :aria-label="`${$t('settings.numberingStartingCounter')} ${range.documentTypeLabel}`"
                    @keydown.enter.prevent="save(range.id)"
                  />
                  <p v-if="forms[range.id].errors.starting_counter" class="mt-1 text-small text-destructive">
                    {{ forms[range.id].errors.starting_counter }}
                  </p>
                </td>
                <td class="py-3 pl-3 text-right whitespace-nowrap">
                  <div class="inline-flex items-center justify-end gap-4">
                    <span class="text-body font-semibold tabular-nums text-foreground">
                      {{ previewFor(range) }}
                    </span>
                    <Button
                      v-if="forms[range.id].isDirty"
                      size="sm"
                      type="button"
                      :disabled="forms[range.id].processing"
                      @click="save(range.id)"
                    >
                      {{ $t('settings.numberingSave') }}
                    </Button>
                  </div>
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <div class="hidden flex-col gap-4 max-[640px]:flex">
          <form
            v-for="range in orderedRanges"
            :key="range.id"
            class="flex flex-col gap-4 border-t border-border pt-4 first:border-t-0 first:pt-0"
            @submit.prevent="save(range.id)"
          >
            <div class="flex items-baseline justify-between gap-2">
              <span class="text-body font-semibold text-foreground">{{ range.documentTypeLabel }}</span>
              <span class="text-body font-semibold tabular-nums text-foreground">{{ previewFor(range) }}</span>
            </div>

            <div class="flex flex-col gap-2">
              <Label :for="`m-prefix-${range.id}`">{{ $t('settings.numberingPrefix') }}</Label>
              <Input :id="`m-prefix-${range.id}`" v-model="forms[range.id].prefix" type="text" maxlength="8" />
              <p v-if="forms[range.id].errors.prefix" class="text-small text-destructive">{{ forms[range.id].errors.prefix }}</p>
            </div>

            <div class="flex flex-col gap-2">
              <Label :for="`m-reset-${range.id}`">{{ $t('settings.numberingResetRule') }}</Label>
              <Select
                :model-value="forms[range.id].reset_rule"
                @update:model-value="(value) => (forms[range.id].reset_rule = String(value))"
              >
                <SelectTrigger :id="`m-reset-${range.id}`">
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="yearly">{{ $t('settings.numberingResetRuleYearly') }}</SelectItem>
                  <SelectItem value="continuous">{{ $t('settings.numberingResetRuleContinuous') }}</SelectItem>
                </SelectContent>
              </Select>
              <p v-if="forms[range.id].errors.reset_rule" class="text-small text-destructive">{{ forms[range.id].errors.reset_rule }}</p>
            </div>

            <div class="flex flex-col gap-2">
              <Label :for="`m-counter-${range.id}`">{{ $t('settings.numberingStartingCounter') }}</Label>
              <Input
                :id="`m-counter-${range.id}`"
                v-model.number="forms[range.id].starting_counter"
                class="tabular-nums"
                type="number"
                min="1"
                :disabled="!range.canSetStartingCounter"
              />
              <p v-if="forms[range.id].errors.starting_counter" class="text-small text-destructive">{{ forms[range.id].errors.starting_counter }}</p>
            </div>

            <Button v-if="forms[range.id].isDirty" type="submit" class="w-full" :disabled="forms[range.id].processing">
              {{ $t('settings.numberingSave') }}
            </Button>
          </form>
        </div>

        <Alert v-if="locked.length" variant="neutral" class="mt-4">
          <AlertTitle>
            {{ $t('settings.numberingLockedTitle', { names: formatGermanList(locked.map((range) => range.documentTypeLabel)) }) }}
          </AlertTitle>
          <AlertDescription>
            {{ hasYearlyLocked ? $t('settings.numberingLockedBodyYearly', { year: nextYear }) : $t('settings.numberingLockedBodyContinuous') }}
          </AlertDescription>
        </Alert>
      </section>
    </FormShell>
  </AdminLayout>
</template>
