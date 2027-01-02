<script setup lang="ts">
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import AdminLayout from '@/admin/layouts/AdminLayout.vue'
import Page from '@/ui/page/Page.vue'
import PageHead from '@/ui/page/PageHead.vue'
import { Alert, AlertDescription, AlertTitle } from '@/ui/alert'
import { Button } from '@/ui/button'

const props = withDefaults(defineProps<{
  status: number
  forbidden?: boolean
  area?: 'settings' | 'team' | string | null
}>(), {
  forbidden: false,
  area: null,
})

const isForbidden = computed(() => props.forbidden || props.status === 403)

const areaKickerKey = computed(() => {
  if (props.area === 'settings') return 'settings.kicker'
  if (props.area === 'team') return 'team.title'
  return 'adminError.forbiddenKicker'
})

const areaTitleKey = computed(() => {
  if (!isForbidden.value) return 'adminError.notFoundTitle'
  if (props.area === 'settings') return 'adminError.forbiddenSettingsTitle'
  if (props.area === 'team') return 'adminError.forbiddenTeamTitle'
  return 'adminError.forbiddenGenericTitle'
})
</script>

<template>
  <AdminLayout :active="area === 'settings' ? 'einstellungen' : area === 'team' ? 'team' : ''">
    <Page data-tokens>
      <div class="min-w-0 flex-1">
        <PageHead
          :kicker="isForbidden ? $t(areaKickerKey) : String(status)"
          :title="isForbidden ? $t('adminError.forbiddenHeading') : $t('adminError.notFoundHeading')"
        />

        <div class="max-w-[560px] px-6 pt-6 pb-8 max-[640px]:px-4">
          <div class="surface-card flex flex-col gap-4 rounded-[var(--r-lg)] p-6 max-[640px]:p-4">
            <Alert variant="neutral" role="status">
              <AlertTitle>{{ $t(areaTitleKey) }}</AlertTitle>
              <AlertDescription>
                {{ isForbidden ? $t('adminError.forbiddenHint') : $t('adminError.notFoundHint') }}
              </AlertDescription>
            </Alert>

            <div>
              <Button :as="Link" href="/" variant="secondary">
                {{ $t('adminError.backToOverview') }}
              </Button>
            </div>
          </div>
        </div>
      </div>
    </Page>
  </AdminLayout>
</template>
