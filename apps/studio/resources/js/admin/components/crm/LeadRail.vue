<script setup lang="ts">
import { computed } from "vue"
import { Link } from "@inertiajs/vue3"
import RailHistory from "@/admin/components/crm/RailHistory.vue"
import { dayWithWeekday as day } from "@/admin/lib/dates"
import { classifyDateConflicts } from "@/admin/lib/inquiryReply"
import RailSection from "@/ui/page/RailSection.vue"

const props = defineProps<{
    typeLabel: string
    sourceLabel: string | null
    dated: boolean
    week: { date: string; what: string; projectId: string }[]
    conflicts: App.Crm.Data.DateConflictData[]
    thread: App.Crm.Data.ThreadEntryData[]
}>()

const classified = computed(() => classifyDateConflicts("2000-01-01", props.conflicts))
</script>

<template>
    <RailSection :title="`${$t('leads.type')} · ${$t('leads.source')}`">
        <div class="text-small ">{{ [typeLabel, sourceLabel].filter(Boolean).join(" · ") }}</div>
    </RailSection>

    <RailSection v-if="dated" :title="$t('lead.week')">
        <template v-if="week.length">
            <Link
                v-for="entry in week"
                :key="`${entry.date}${entry.what}`"
                :href="`/auftraege/${entry.projectId}`"
                class="group -mx-2 flex gap-2 rounded-lg px-2 py-2 text-small  border-t border-rule transition-colors first:border-t-0 hover:bg-paper"
            >
                <span class="w-[62px] flex-none font-semibold tabular-nums">{{ day(entry.date) }}</span>
                <span class="text-ink-2 transition-colors group-hover:text-foreground">{{ entry.what }}</span>
            </Link>
        </template>
        <div v-else class="-mx-2 flex gap-2 rounded-lg bg-paper px-2 py-2 text-small ">
            <span class="font-semibold text-ok">{{ $t("lead.weekFree") }}</span>
        </div>
    </RailSection>

    <RailSection v-if="classified.blocking.length" :title="$t('lead.conflicts')">
        <div
            v-for="(conflict, index) in classified.blocking"
            :key="index"
            class="-mx-2 flex gap-2 rounded-lg bg-paper px-2 py-2 text-small "
        >
            <span class="font-semibold text-due">{{ conflict.label ?? conflict.projectName }}</span>
        </div>
    </RailSection>

    <RailSection v-if="classified.competing.length" :title="$t('lead.competingConflicts')">
        <div
            v-for="(conflict, index) in classified.competing"
            :key="index"
            class="-mx-2 flex gap-2 rounded-lg bg-paper px-2 py-2 text-small "
        >
            <span class="font-semibold text-due">{{ conflict.label ?? conflict.projectName }}</span>
        </div>
    </RailSection>

    <RailHistory :entries="thread" />
</template>
