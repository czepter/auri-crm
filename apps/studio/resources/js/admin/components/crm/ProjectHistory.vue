<script setup lang="ts">
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { Link, usePage } from '@inertiajs/vue3'
import { Banknote, Calendar, ClipboardList, Dot, FileText, Gift, Image, Receipt } from 'lucide-vue-next'
import Panel from '@/admin/components/crm/Panel.vue'
import { clockTime, dayHeading, todayIn } from '@/admin/lib/dates'
import { groupBy } from '@/admin/lib/projectOverview'
import { Button } from '@/ui/button'

const props = defineProps<{
    projectId: string
    // A reload of the page's trace means something happened.
    refresh?: unknown
}>()

const ICONS = {
    quote: FileText,
    invoice: Receipt,
    payment: Banknote,
    shoot: Calendar,
    form: ClipboardList,
    gallery: Image,
    voucher: Gift,
    other: Dot,
}

const { t } = useI18n()
const page = usePage()
const root = ref<HTMLElement>()

const rows = ref<App.Crm.Data.CaseHistoryRowData[]>([])
const next = ref<string | null>(null)
const state = ref<'loading' | 'failed' | 'ready'>('loading')
const loadingMore = ref(false)
const moreError = ref<'history.moreFailed' | 'history.offline' | null>(null)
const open = ref(new Set<string>())
let request = 0

async function fetchPage(cursor: string | null): Promise<App.Crm.Data.CaseHistoryData> {
    const query = cursor ? `?cursor=${encodeURIComponent(cursor)}` : ''
    const response = await fetch(`/auftraege/${props.projectId}/verlauf/eintraege${query}`, {
        headers: { Accept: 'application/json' },
        credentials: 'same-origin',
    })
    if (!response.ok) throw new Error(String(response.status))

    return response.json()
}

async function load() {
    const current = ++request
    if (!rows.value.length) state.value = 'loading'
    try {
        const data = await fetchPage(null)
        if (current !== request) return
        rows.value = data.rows
        next.value = data.next
        moreError.value = null
        state.value = 'ready'
    } catch {
        if (current === request && !rows.value.length) state.value = 'failed'
    }
}

async function more() {
    if (!navigator.onLine) {
        moreError.value = 'history.offline'
        return
    }
    const current = ++request
    loadingMore.value = true
    moreError.value = null
    try {
        const data = await fetchPage(next.value)
        if (current !== request) return
        rows.value.push(...data.rows)
        next.value = data.next
        await nextTick()
        const row = root.value?.querySelector<HTMLElement>(`[data-row="${data.rows[0]?.key}"]`)
        ;(row?.querySelector<HTMLElement>('a, button') ?? row)?.focus()
    } catch {
        if (current === request) moreError.value = navigator.onLine ? 'history.moreFailed' : 'history.offline'
    } finally {
        loadingMore.value = false
    }
}

onMounted(load)
watch(() => props.refresh, load)

const today = () => todayIn(page.props.studioTimezone)
const days = computed(() => groupBy(rows.value, (row) => row.day))

function meta(row: App.Crm.Data.CaseHistoryRowData) {
    const actor = row.actor ?? t('history.automatic')

    return [
        page.props.soloStudio && actor === page.props.auth.user?.name ? null : actor,
        row.hasTime ? clockTime(row.at, page.props.studioTimezone) : null,
    ].filter(Boolean).join(' · ')
}

function toggle(key: string) {
    if (!open.value.delete(key)) open.value.add(key)
}
</script>

<template>
    <Panel :title="$t('project.history')">
        <div ref="root">
            <div v-if="state === 'loading'" aria-hidden="true">
                <div v-for="width in ['w-full', 'w-4/5', 'w-3/5']" :key="width" class="flex min-h-11 items-center">
                    <div class="h-4 rounded-sm bg-sunk" :class="width" />
                </div>
            </div>

            <div v-else-if="state === 'failed'" role="alert">
                <p class="mt-0 mb-2">{{ $t('history.failed') }}</p>
                <Button variant="secondary" type="button" class="max-[640px]:min-h-11" @click="load">{{ $t('history.retry') }}</Button>
            </div>

            <p v-else-if="!rows.length" class="m-0 text-ink-2">{{ $t('history.empty') }}</p>

            <template v-else>
                <section v-for="day in days" :key="day.key">
                    <h3 class="m-0 pt-4 pb-1 text-small font-semibold text-ink-2">{{ dayHeading(day.key, today()) }}</h3>
                    <ul class="m-0 list-none p-0">
                        <li
                            v-for="row in day.items"
                            :key="row.key"
                            :data-row="row.key"
                            tabindex="-1"
                            class="border-t border-rule first:border-t-0"
                        >
                            <div class="flex min-h-11 items-center gap-2 py-1">
                                <component :is="ICONS[row.kind as keyof typeof ICONS] ?? Dot" class="size-4 flex-none text-ink-2" aria-hidden="true" />
                                <div class="flex min-w-0 flex-1 items-center gap-2 max-[640px]:flex-col max-[640px]:items-start max-[640px]:gap-0">
                                    <button
                                        v-if="row.items.length"
                                        type="button"
                                        class="min-h-8 min-w-0 flex-1 cursor-pointer border-0 bg-transparent p-0 text-left font-semibold max-[640px]:min-h-11"
                                        :aria-expanded="open.has(row.key)"
                                        @click="toggle(row.key)"
                                    >{{ row.label }}</button>
                                    <Link
                                        v-else-if="row.href"
                                        :href="row.href"
                                        class="flex min-w-0 flex-1 items-center font-semibold break-words text-ring no-underline hover:underline max-[640px]:min-h-11"
                                    >{{ row.label }}</Link>
                                    <span v-else class="min-w-0 flex-1 break-words">{{ row.label }}</span>
                                    <span class="text-small tabular-nums text-ink-2">{{ meta(row) }}</span>
                                </div>
                            </div>
                            <ul v-if="row.items.length && open.has(row.key)" class="m-0 list-none p-0 pl-6">
                                <li v-for="item in row.items" :key="item.key" class="flex min-h-8 items-center gap-2">
                                    <Link
                                        v-if="item.href"
                                        :href="item.href"
                                        class="flex min-w-0 flex-1 items-center break-words text-ring no-underline hover:underline max-[640px]:min-h-11"
                                    >{{ item.label }}</Link>
                                    <span v-else class="min-w-0 flex-1 break-words">{{ item.label }}</span>
                                    <span v-if="item.hasTime" class="text-small tabular-nums text-ink-2">{{ clockTime(item.at, $page.props.studioTimezone) }}</span>
                                </li>
                            </ul>
                        </li>
                    </ul>
                </section>

                <div v-if="moreError" role="alert" class="pt-2">
                    <p class="mt-0 mb-2">{{ $t(moreError) }}</p>
                    <Button variant="secondary" type="button" class="max-[640px]:min-h-11" @click="more">{{ $t('history.retry') }}</Button>
                </div>
                <Button
                    v-else-if="next"
                    variant="ghost"
                    type="button"
                    class="mt-2 max-[640px]:min-h-11"
                    :disabled="loadingMore"
                    @click="more"
                >{{ $t('history.more') }}</Button>
            </template>
        </div>
    </Panel>
</template>
