<script setup lang="ts">
import { computed } from "vue";
import { Link, usePage } from "@inertiajs/vue3";
import { dayWithWeekday as day } from "@/admin/lib/dates";
import { groupEntries } from "@/admin/lib/groupEntries";

const props = defineProps<{
    entries: App.Crm.Data.ThreadEntryData[];
}>();

// Notes have their own thread on the page; the rail is what the system recorded.
const events = computed(() => groupEntries(props.entries.filter((entry) => entry.system)));

// The trace runs oldest first (BuildThread); the rail reads it the other way
// and keeps the first entry, because where the project came from stays the
// one line that does not scroll out.
const recent = computed(() => events.value.slice(-4).reverse());
const origin = computed(() => (events.value.length > 4 ? events.value[0] : null));

const page = usePage();
const byline = (author: string | null) =>
    page.props.soloStudio && author === page.props.auth.user?.name ? null : author;
</script>

<template>
    <!-- Der Verlauf steht am Fuß der Rail: er wird gelesen, wenn die
         Gruppen darüber eine Frage offen lassen. -->
    <div v-if="events.length" class="mt-6">
        <h3
            class="m-0 mb-2 text-small  font-semibold text-ink-2"
        >
            {{ $t("project.history") }}
        </h3>
        <div
            v-for="entry in recent"
            :key="entry.key"
            class="flex gap-2 py-1 text-small "
        >
            <span class="w-24 flex-none text-ink-2">{{ entry.at ? day(entry.at) : "" }}</span>
            <span class="min-w-0 flex-1">
                <Link v-if="entry.href" :href="entry.href" class="text-ring no-underline hover:underline">{{ entry.count > 1 ? $t("project.historyCount", { body: entry.body, count: entry.count }) : entry.body }}</Link>
                <template v-else>{{ entry.count > 1 ? $t("project.historyCount", { body: entry.body, count: entry.count }) : entry.body }}</template>
                <span v-if="byline(entry.author)" class="block text-ink-2">{{ entry.author }}</span>
            </span>
        </div>
        <template v-if="origin">
            <div class="py-1 text-small  text-faint">⋯</div>
            <div class="flex gap-2 py-1 text-small ">
                <span class="w-24 flex-none text-ink-2">{{ origin.at ? day(origin.at) : "" }}</span>
                <span class="min-w-0 flex-1">
                    <Link v-if="origin.href" :href="origin.href" class="text-ring no-underline hover:underline">{{ origin.count > 1 ? $t("project.historyCount", { body: origin.body, count: origin.count }) : origin.body }}</Link>
                <template v-else>{{ origin.count > 1 ? $t("project.historyCount", { body: origin.body, count: origin.count }) : origin.body }}</template>
                    <span v-if="byline(origin.author)" class="block text-ink-2">{{ origin.author }}</span>
                </span>
            </div>
        </template>
    </div>
</template>
