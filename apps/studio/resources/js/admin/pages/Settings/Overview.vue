<script setup lang="ts">
import { computed, ref } from 'vue'
import { Link, usePage } from '@inertiajs/vue3'
import { ChevronRight } from 'lucide-vue-next'
import AdminLayout from '@/admin/layouts/AdminLayout.vue'
import Page from '@/ui/page/Page.vue'
import PageHead from '@/ui/page/PageHead.vue'
import Chip from '@/ui/page/Chip.vue'
import { Button } from '@/ui/button'
import { Input } from '@/ui/input'
import {
  buildSettingsOverviewGroups,
  filterSettingsOverview,
  missingHeadlineKey,
  type OverviewAreas,
  type OverviewMissingItem,
  type OverviewTeamSummary,
} from '@/admin/lib/settingsOverview'

const props = defineProps<{
  missing: OverviewMissingItem[]
  missingForQuote: string[]
  missingForInvoice: string[]
  areas: OverviewAreas
  team: OverviewTeamSummary
}>()

const page = usePage()
const search = ref('')

const groups = computed(() =>
  buildSettingsOverviewGroups(props.areas, props.team, page.props.settingsLinks),
)

const filtered = computed(() =>
  filterSettingsOverview(props.missing, groups.value, search.value),
)

const hasQuery = computed(() => search.value.trim().length > 0)

const MISSING_COPY: Record<string, { title: string; body: string; action: string }> = {
  bank: {
    title: 'settings.missingBankTitle',
    body: 'settings.missingBankBody',
    action: 'settings.missingBankAction',
  },
  widerruf: {
    title: 'settings.missingWiderrufTitle',
    body: 'settings.missingWiderrufBody',
    action: 'settings.missingWiderrufAction',
  },
  legal_entity: {
    title: 'settings.missingLegalEntityTitle',
    body: 'settings.missingLegalEntityBody',
    action: 'settings.missingLegalEntityAction',
  },
  tax: {
    title: 'settings.missingTaxTitle',
    body: 'settings.missingTaxBody',
    action: 'settings.missingTaxAction',
  },
  register: {
    title: 'settings.missingRegisterTitle',
    body: 'settings.missingRegisterBody',
    action: 'settings.missingRegisterAction',
  },
}

function copyFor(key: string) {
  return MISSING_COPY[key] ?? {
    title: 'settings.missingLegalEntityTitle',
    body: 'settings.missingLegalEntityBody',
    action: 'settings.missingLegalEntityAction',
  }
}
</script>

<template>
  <AdminLayout active="einstellungen">
    <Page data-tokens wide>
      <div class="min-w-0 flex-1">
        <div class="mx-auto w-full max-w-[1480px]">
          <PageHead
            :kicker="$t('settings.kicker')"
            :title="missingHeadlineKey(missing) === 'missing'
              ? $t('settings.overviewMissingTitle', missing.length)
              : $t('settings.overviewCompleteTitle')"
          >
            <Input
              v-model="search"
              type="search"
              class="ml-auto w-[340px] max-[640px]:ml-0 max-[640px]:w-full"
              :aria-label="$t('settings.overviewSearchLabel')"
              :placeholder="$t('settings.overviewSearchPlaceholder')"
            />
          </PageHead>

          <div class="flex flex-col gap-4 px-6 pt-6 pb-8 max-[640px]:px-4">
            <section
              v-if="filtered.missing.length"
              class="surface-card rounded-[var(--r-lg)] p-6 max-[640px]:border-0 max-[640px]:bg-transparent max-[640px]:p-0"
            >
              <h2 class="mb-4 text-body font-semibold max-[640px]:sr-only">
                {{ $t('settings.overviewMissingHeading') }}
              </h2>

              <div
                v-for="(item, index) in filtered.missing"
                :key="item.key"
                class="flex items-center justify-between gap-4 border-t border-border py-3 first-of-type:border-t-0 max-[640px]:flex-col max-[640px]:items-stretch max-[640px]:gap-2 max-[640px]:py-4"
              >
                <div class="min-w-0">
                  <div class="text-body font-semibold text-foreground">{{ $t(copyFor(item.key).title) }}</div>
                  <p class="mt-1 text-small text-muted-foreground">{{ $t(copyFor(item.key).body) }}</p>
                </div>
                <Button
                  :as="Link"
                  :href="item.href"
                  :variant="index === 0 ? 'default' : 'secondary'"
                  class="max-[640px]:w-full"
                >
                  {{ $t(copyFor(item.key).action) }}
                </Button>
              </div>
            </section>

            <div
              v-if="filtered.groups.length"
              class="grid grid-cols-3 items-start gap-4 max-[1100px]:grid-cols-2 max-[640px]:grid-cols-1 max-[640px]:gap-6"
            >
              <section
                v-for="group in filtered.groups"
                :key="group.key"
                class="surface-card rounded-[var(--r-lg)] p-6 max-[640px]:rounded-none max-[640px]:border-0 max-[640px]:border-t max-[640px]:bg-transparent max-[640px]:px-0 max-[640px]:py-0"
              >
                <h2 class="mb-2 text-body font-semibold max-[640px]:sr-only">
                  {{ group.title }}
                </h2>

                <Link
                  v-for="row in group.rows"
                  :key="row.key"
                  :href="row.href"
                  class="group flex min-h-16 items-center gap-2 border-t border-border py-2 text-foreground no-underline transition-colors duration-[120ms] ease-out first-of-type:border-t-0 hover:bg-sunk max-[640px]:px-0"
                >
                  <div class="min-w-0 flex-1">
                    <div class="flex items-center gap-2">
                      <span class="text-body font-semibold text-foreground">{{ row.title }}</span>
                      <Chip v-if="row.badge" class="ml-auto" :tone="row.badge.tone">{{ row.badge.label }}</Chip>
                    </div>
                    <div v-if="row.summary" class="text-small text-muted-foreground">
                      {{ row.summary }}
                    </div>
                  </div>
                  <ChevronRight class="size-4 flex-none text-muted-foreground" aria-hidden="true" />
                </Link>
              </section>
            </div>

            <div
              v-else-if="hasQuery"
              class="surface-card flex flex-col items-start gap-4 rounded-[var(--r-lg)] p-6"
            >
              <p class="text-body text-muted-foreground">{{ $t('settings.overviewSearchEmpty') }}</p>
              <Button type="button" variant="secondary" @click="search = ''">
                {{ $t('settings.overviewSearchReset') }}
              </Button>
            </div>
          </div>
        </div>
      </div>
    </Page>
  </AdminLayout>
</template>
