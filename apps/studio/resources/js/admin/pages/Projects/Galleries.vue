<script setup lang="ts">
import { computed } from 'vue'
import { Link, router } from '@inertiajs/vue3'
import AdminLayout from '@/admin/layouts/AdminLayout.vue'
import ProjectShell from '@/admin/components/crm/ProjectShell.vue'
import Card from '@/ui/page/Card.vue'
import { Button } from '@/ui/button'
import { dayWithWeekday as day } from '@/admin/lib/dates'
import { dayAndMonth, weekday } from '@/admin/lib/shoots'
import Chip, { type ChipTone } from '@/ui/page/Chip.vue'

const props = defineProps<{
  header: App.Crm.Screens.CaseHeaderData
  galleries: App.Crm.Screens.CaseGalleryData[]
  shoots: App.Crm.Data.ShootData[]
}>()

const TONE: Record<string, ChipTone> = { draft: 'neutral', prerelease: 'warn', published: 'success', withdrawn: 'neutral', expired: 'warn' }

// Eine Galerie ohne Shooting gehört dem ganzen Auftrag und deckt jedes Shooting ab.
const withoutGallery = computed(() => {
  if (props.galleries.some((gallery) => gallery.shootId === null)) return []

  const taken = new Set(props.galleries.map((gallery) => gallery.shootId))

  return props.shoots.filter((shoot) => !shoot.isCancelled && !taken.has(shoot.id))
})

function create(shootId?: string) {
  router.post(`/auftraege/${props.header.id}/galerien`, shootId ? { shoot_id: shootId } : {})
}

const gallerySummary = computed(() => props.galleries.map((gallery) => gallery.title ?? '—').join(', '))

const missingSummary = computed(() =>
  withoutGallery.value.map((shoot) => shoot.label ?? shoot.kind).join(', ')
)

</script>

<template>
  <AdminLayout :active="header.isBooked ? 'projekte' : 'anfragen'">
    <ProjectShell :header="header" active="galleries">
      <div class="flex flex-col gap-2">
        <div v-if="header.canManageShoots" class="flex items-center justify-end gap-2">
          <Button type="button" variant="outline" @click="create()">{{ $t('galleries.create') }}</Button>
        </div>

        <Card :title="$t('galleries.title')" :summary="gallerySummary">
          <div
            v-for="gallery in galleries"
            :key="gallery.id"
            class="flex items-baseline gap-2 py-2 border-t border-rule first:border-t-0"
          >
            <div class="min-w-0 flex-1">
              <Link :href="`/galerien/${gallery.id}`" class="text-small  font-semibold ">
                {{ gallery.title ?? '—' }}
              </Link>
              <span class="mt-1 block text-small  text-muted-foreground">
                {{
                  [
                    $t('project.galleryImages', gallery.assetCount),
                    gallery.version ? $t('galleryRecord.version', { version: gallery.version }) : null,
                    gallery.expiresAt ? $t('project.galleryExpires', { date: day(gallery.expiresAt) }) : $t('project.galleryNoExpiry'),
                    gallery.inPortal ? $t('project.galleryInPortal') : $t('project.galleryNotInPortal'),
                  ].filter(Boolean).join(' · ')
                }}
              </span>
            </div>
            <Chip :tone="TONE[gallery.state]">
              {{ $t(`project.galleryState.${gallery.state}`) }}
            </Chip>
          </div>
        </Card>

        <!-- Der Platz für das Shooting, das noch keine Galerie hat: kein leerer
             Text, sondern der Knopf, der sie anlegt. -->
        <Card v-if="withoutGallery.length" :title="$t('project.galleriesMissing')" :summary="missingSummary">
          <div
            v-for="shoot in withoutGallery"
            :key="shoot.id"
            class="flex items-center gap-2 py-2 border-t border-rule first:border-t-0"
          >
            <div class="w-[88px] flex-none text-small  font-semibold tabular-nums">
              {{ dayAndMonth(shoot.date) ?? '—' }}
              <em class="mt-1 block text-small  font-normal not-italic text-faint">
                {{ weekday(shoot.date) ?? $t('board.openDate') }}
              </em>
            </div>
            <span class="min-w-0 flex-1 text-small  font-semibold ">{{ shoot.label ?? shoot.kind }}</span>
            <Button v-if="header.canManageShoots" type="button" variant="outline" @click="create(shoot.id)">{{ $t('galleries.create') }}</Button>
          </div>
        </Card>
      </div>
    </ProjectShell>
  </AdminLayout>
</template>
