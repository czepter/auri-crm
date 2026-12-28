<script setup lang="ts">
import { shortDate as formatDate } from "@/admin/lib/dates";
import { computed, ref, watch } from "vue";
import { Link, router, useForm, usePage } from "@inertiajs/vue3";
import { useI18n } from "vue-i18n";
import AdminLayout from "@/admin/layouts/AdminLayout.vue";
import Page from "@/ui/page/Page.vue";
import Empty from "@/ui/page/Empty.vue";
import Chip from "@/ui/page/Chip.vue";
import ProjectSettings from "@/admin/components/crm/ProjectSettings.vue";
import { SectionTabs, type SectionTab } from "@/ui/section-tabs";
import {
    Table,
    TableCell,
    TableHead,
    TableRow,
} from "@/ui/table";
import {
    AlertDialog,
    AlertDialogAction,
    AlertDialogBody,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from "@/ui/alert-dialog";
import { formatEurosRounded } from "@/lib/money";
import { daysAgo, TYPE_DOT } from "@/admin/lib/boardCard";
import {
    classifyDateConflicts,
    deriveListNextStep,
    waitingDaysLabel,
    waitingTone,
} from "@/admin/lib/inquiryReply";
import { Button } from "@/ui/button";
import {
    ContextMenu,
    ContextMenuContent,
    ContextMenuItem,
    ContextMenuSeparator,
    ContextMenuTrigger,
} from "@/ui/context-menu";
import { Field } from "@/ui/field";
import { Input } from "@/ui/input";
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from "@/ui/select";

type Card = App.Crm.Data.LeadCardData;
type Column = { stage: string; label: string; cards: Card[]; total: number };
type Group = { key: string; rows: Card[] };
type TabKey = "du_bist_dran" | "kunde_ist_dran" | "gebucht" | "alle";

const props = withDefaults(
    defineProps<{
        columns: Column[];
        groups: Group[];
        queue: { key: string; rows: App.Crm.Data.LeadQueueRowData[] }[];
        tab?: string;
        tabCounts?: Record<TabKey, number>;
        rows?: Card[];
        view: string;
        stageSettings: Omit<
            InstanceType<typeof ProjectSettings>["$props"],
            "workflow" | "canManageTasks" | "selection" | "returnTo"
        > | null;
        workflow?: Record<string, unknown> | null;
        settingsSelection: InstanceType<typeof ProjectSettings>["$props"]["selection"] | null;
        returnTo: string | null;
    }>(),
    {
        tab: "du_bist_dran",
        tabCounts: () => ({ du_bist_dran: 0, kunde_ist_dran: 0, gebucht: 0, alle: 0 }),
        rows: () => [],
    },
);

const { t } = useI18n();
const page = usePage();
const can = computed(() => page.props.auth.can ?? []);
const canManageLeads = computed(() => can.value.includes("manage_leads"));
const canManageQuotes = computed(() => can.value.includes("manage_quotes"));
const workflowAllowed = computed(() => can.value.includes("manage_tasks"));

const view = ref(props.view);
watch(
    () => props.view,
    (next) => {
        view.value = next;
    },
);

function choose(next: string) {
    view.value = next;

    const url = new URL(window.location.href);
    url.searchParams.set("ansicht", next);
    history.replaceState(history.state, "", url);

    router.post(
        "/anfragen/ansicht",
        { ansicht: next },
        { preserveScroll: true, preserveState: true },
    );
}

const DONE_STAGES = ["booked"];

function shortDate(date: string | null) {
    return date ? formatDate(date) : null;
}

const moving = ref<{ id: string; column: number } | null>(null);
const target = ref<number | null>(null);
const insertAt = ref<number | null>(null);

function onDragStart(event: DragEvent, card: Card, column: number) {
    moving.value = { id: card.id, column };
    if (event.dataTransfer) event.dataTransfer.effectAllowed = "move";
}

function onDragOver(event: DragEvent, column: number, row: number | null) {
    if (moving.value === null || moving.value.column === column) return;

    event.preventDefault();
    if (event.dataTransfer) event.dataTransfer.dropEffect = "move";
    target.value = column;
    insertAt.value = row;
}

function onDrop(column: number) {
    if (moving.value === null || moving.value.column === column) return;

    move(moving.value.id, props.columns[column].stage);
    reset();
}

function reset() {
    moving.value = null;
    target.value = null;
    insertAt.value = null;
}

const booking = ref<string | null>(null);
const confirmingBook = ref(false);

function move(id: string, stage: string) {
    if (stage === "booked") {
        booking.value = id;
        confirmingBook.value = true;

        return;
    }

    router.post(`/anfragen/${id}/stufe`, { stage }, { preserveScroll: true });
}

function book() {
    router.post(
        `/anfragen/${booking.value}/stufe`,
        { stage: "booked" },
        { preserveScroll: true },
    );
}

const closing = ref<string | null>(null);
const confirmingClose = ref(false);
const closeForm = useForm({ outcome: "lost", reason: "" });

function closeLead() {
    closeForm.post(`/anfragen/${closing.value}/schliessen`, {
        preserveScroll: true,
        onSuccess: () => {
            closeForm.reset();
        },
    });
}

function onKey(event: KeyboardEvent, card: Card, column: number) {
    if (!event.metaKey && !event.ctrlKey) return;

    const to =
        event.key === "ArrowRight"
            ? column + 1
            : event.key === "ArrowLeft"
              ? column - 1
              : null;
    const stage = to === null ? null : props.columns[to]?.stage;

    if (stage) {
        event.preventDefault();
        move(card.id, stage);
    }
}

const totalAll = computed(
    () => props.tabCounts.alle || props.groups.flatMap((group) => group.rows).length,
);

const waitingCount = computed(() => props.tabCounts.du_bist_dran);

const oldestWaitingDays = computed(() => {
    const actionRows = props.groups
        .filter((group) => group.key === "unbeantwortet" || group.key === "angenommen")
        .flatMap((group) => group.rows);
    const pool = actionRows.length ? actionRows : props.rows;
    if (!pool.length) return null;
    return Math.max(...pool.map((row) => row.daysInStage));
});

const headline = computed(() =>
    waitingCount.value > 0
        ? t("board.waitingHeading", waitingCount.value)
        : t("board.title"),
);

const subline = computed(() => {
    if (waitingCount.value <= 0 || oldestWaitingDays.value === null) return null;
    return oldestWaitingDays.value < 1
        ? t("board.oldestWaitingToday")
        : t("board.oldestWaiting", oldestWaitingDays.value);
});

const statusTabs = computed<SectionTab[]>(() => [
    {
        key: "du_bist_dran",
        label: t("board.tabAction"),
        href: "/anfragen?stand=du_bist_dran&ansicht=liste",
        count: props.tabCounts.du_bist_dran,
    },
    {
        key: "kunde_ist_dran",
        label: t("board.tabWaiting"),
        href: "/anfragen?stand=kunde_ist_dran&ansicht=liste",
        count: props.tabCounts.kunde_ist_dran,
    },
    {
        key: "gebucht",
        label: t("board.tabBooked"),
        href: "/anfragen?stand=gebucht&ansicht=liste",
        count: props.tabCounts.gebucht,
    },
    {
        key: "alle",
        label: t("board.tabAll"),
        href: "/anfragen?stand=alle&ansicht=liste",
        count: props.tabCounts.alle,
    },
]);

const queueSteps = computed(() => {
    const map = new Map<string, string>();
    for (const group of props.queue) {
        for (const row of group.rows) {
            map.set(row.id, row.step);
        }
    }
    return map;
});

const query = ref("");

const filteredRows = computed(() => {
    const needle = query.value.trim().toLocaleLowerCase("de");
    if (!needle) return props.rows;

    return props.rows.filter((card) =>
        `${card.names} ${card.type} ${card.venue ?? ""}`
            .toLocaleLowerCase("de")
            .includes(needle),
    );
});

function rowHref(card: Card): string {
    return props.tab === "gebucht" || card.stage === "booked"
        ? `/auftraege/${card.id}`
        : `/anfragen/${card.id}`;
}

function occasionAndDate(card: Card): string {
    const datePart = shortDate(card.date) ?? t("board.withoutDate");
    return `${card.type}, ${datePart}`;
}

function availabilityChip(card: Card): { label: string; tone: "neutral" | "success" | "warn" | "danger" | null } {
    const check = classifyDateConflicts(card.date, card.conflicts);
    if (check.state === "open") {
        return { label: t("board.availabilityOpen"), tone: null };
    }
    if (check.state === "booked") {
        return { label: t("board.availabilityBooked"), tone: "danger" };
    }
    if (check.state === "inquiry") {
        return { label: t("board.availabilityDoubled"), tone: "warn" };
    }
    return { label: t("board.availabilityFree"), tone: "success" };
}

function nextStepFor(card: Card) {
    return deriveListNextStep(card, queueSteps.value.get(card.id), {
        booked: props.tab === "gebucht" || card.stage === "booked",
        canManageQuotes: canManageQuotes.value,
    });
}
</script>

<template>
    <AdminLayout active="anfragen">
        <ProjectSettings
            v-if="settingsSelection && stageSettings"
            v-bind="stageSettings"
            :selection="settingsSelection"
            :return-to="returnTo"
            :can-manage-tasks="workflowAllowed"
            :workflow="workflow"
            @close="router.visit(returnTo ?? '/anfragen', { preserveState: true, preserveScroll: true })"
        />
        <Page v-else wide>
            <div data-tokens class="min-w-0 flex-1">
                <header class="flex flex-wrap items-start justify-between gap-4 px-6 pt-6 pb-4 max-[640px]:px-4 max-[640px]:pt-4">
                    <div class="min-w-0">
                        <h1 class="m-0 text-heading font-semibold text-foreground max-[640px]:text-title">
                            {{ headline }}
                        </h1>
                        <p v-if="subline" class="mt-1 mb-0 text-small text-muted-foreground">
                            {{ subline }}
                        </p>
                    </div>

                    <div class="flex items-center gap-2">
                        <Button
                            v-if="stageSettings"
                            :as="Link"
                            class="max-[640px]:hidden"
                            variant="secondary"
                            href="/anfragen/einstellungen/stufen"
                        >
                            {{ $t("stages.entry") }}
                        </Button>

                        <Button
                            v-if="canManageLeads && totalAll > 0"
                            :as="Link"
                            variant="default"
                            href="/anfragen/neu"
                        >
                            {{ $t("leads.createTitle") }}
                        </Button>
                    </div>
                </header>

                <Empty v-if="totalAll === 0" :text="$t('board.empty')">
                    <Button v-if="canManageLeads" :as="Link" variant="default" href="/anfragen/neu">
                        {{ $t("leads.createTitle") }}
                    </Button>
                </Empty>

                <template v-else>
                    <div class="flex items-center justify-between gap-4 border-b border-border px-6 max-[640px]:px-4">
                        <SectionTabs
                            class="border-b-0"
                            :tabs="statusTabs"
                            :active="view === 'liste' ? tab : ''"
                            :aria-label="$t('board.tabBarLabel')"
                        />

                        <button
                            type="button"
                            :aria-pressed="view === 'board'"
                            :class="[
                                'relative inline-flex min-h-10 max-[640px]:min-h-11 shrink-0 cursor-pointer items-center border-0 bg-transparent px-0 text-body whitespace-nowrap transition-colors duration-[120ms] ease-out',
                                view === 'board'
                                    ? 'font-semibold text-foreground after:absolute after:inset-x-0 after:bottom-0 after:h-[2px] after:bg-ring'
                                    : 'font-normal text-muted-foreground hover:text-foreground',
                            ]"
                            @click="choose(view === 'board' ? 'liste' : 'board')"
                        >
                            {{ $t("board.viewBoard") }}
                        </button>
                    </div>

                    <div
                        v-if="view === 'board'"
                        class="flex snap-x snap-mandatory items-stretch gap-6 overflow-x-auto px-6 pt-4 pb-6 max-[640px]:scroll-px-4 max-[640px]:px-4 max-[640px]:pr-12"
                    >
                        <section
                            v-for="(column, index) in columns"
                            :key="column.stage"
                            class="flex min-w-0 shrink-0 grow basis-[200px] snap-start flex-col gap-2 rounded-[var(--r)] max-[640px]:basis-[85vw]"
                            :class="target === index && 'bg-[var(--accent-bg)]'"
                            @dragover="onDragOver($event, index, null)"
                            @drop.prevent="onDrop(index)"
                        >
                            <header class="flex items-baseline gap-2 px-1 pt-1 pb-1">
                                <b class="text-small font-semibold text-foreground">{{ column.label }}</b>
                                <span class="ml-auto font-mono text-small whitespace-nowrap tabular-nums text-ink-2">
                                    {{ column.cards.length }}<template v-if="column.total">, {{ formatEurosRounded(column.total) }}</template>
                                </span>
                            </header>

                            <template v-for="(card, row) in column.cards" :key="card.id">
                                <div
                                    v-if="target === index && insertAt === row"
                                    class="-mx-2 h-0.5 rounded-[1px] bg-ring"
                                />

                                <ContextMenu>
                                    <ContextMenuTrigger as-child>
                                        <Link
                                            class="relative block cursor-grab surface-card p-4 text-inherit no-underline transition-[background,border-color] duration-[120ms] ease-out hover:border-line-hover hover:bg-accent"
                                            :class="moving?.id === card.id && 'cursor-grabbing'"
                                            :href="`/anfragen/${card.id}`"
                                            draggable="true"
                                            @dragstart="onDragStart($event, card, index)"
                                            @dragend="reset"
                                            @dragover="onDragOver($event, index, row)"
                                            @keydown="onKey($event, card, index)"
                                        >
                                            <span
                                                class="block text-body font-semibold"
                                                :class="(DONE_STAGES.includes(column.stage) || moving?.id === card.id) && 'text-ink-2'"
                                            >
                                                {{ card.names }}
                                            </span>
                                            <span
                                                class="mt-1 block text-small"
                                                :class="moving?.id === card.id ? 'text-mark' : 'text-ink-2'"
                                            >
                                                {{ shortDate(card.date) ?? $t("board.openDate") }}<template v-if="card.venue">, {{ card.venue }}</template>
                                            </span>
                                            <span class="mt-2 flex items-center gap-2">
                                                <span
                                                    class="size-1.5 flex-none rounded-full"
                                                    :class="TYPE_DOT[card.typeKey] ?? 'bg-faint'"
                                                />
                                                <span class="text-small text-muted-foreground">
                                                    {{ card.type }}
                                                </span>
                                                <span
                                                    v-if="card.conflicts.length"
                                                    class="ml-auto text-small font-semibold text-destructive"
                                                >
                                                    {{ availabilityChip(card).label }}
                                                </span>
                                            </span>

                                            <span class="mt-2 flex items-center gap-2">
                                                <span class="font-mono text-small font-semibold tabular-nums">
                                                    {{ card.value === null ? "—" : formatEurosRounded(card.value) }}
                                                </span>
                                                <span
                                                    v-if="!DONE_STAGES.includes(column.stage)"
                                                    class="ml-auto inline-flex items-center bg-no-repeat bg-[length:11px_11px] text-small tabular-nums"
                                                    :class="
                                                        card.stale
                                                            ? 'h-[19px] rounded-md whitespace-nowrap bg-due-bg pr-2 pl-6 bg-[position:7px_center] bg-icon-clock-due font-semibold text-due'
                                                            : 'pl-4 bg-[position:left_center] bg-icon-clock text-ink-2'
                                                    "
                                                >
                                                    {{ daysAgo(card.daysInStage) }}
                                                </span>
                                            </span>
                                        </Link>
                                    </ContextMenuTrigger>
                                    <ContextMenuContent class="w-[208px]">
                                        <ContextMenuItem
                                            v-for="option in columns"
                                            :key="option.stage"
                                            :disabled="option.stage === card.stage"
                                            @select="move(card.id, option.stage)"
                                        >
                                            {{ option.label }}
                                        </ContextMenuItem>
                                        <ContextMenuSeparator />
                                        <ContextMenuItem @select="closing = card.id; confirmingClose = true">
                                            {{ $t("board.close") }}
                                        </ContextMenuItem>
                                    </ContextMenuContent>
                                </ContextMenu>
                            </template>

                            <div :class="target === index && 'min-h-11'" />
                        </section>
                    </div>

                    <template v-else>
                        <div v-if="rows.length > 0" class="flex items-center justify-end px-6 pt-4 max-[640px]:px-4">
                            <Input
                                v-model="query"
                                :aria-label="$t('board.searchPlaceholder')"
                                class="h-8 w-60 max-[640px]:h-11 max-[640px]:w-full"
                                type="search"
                                :placeholder="$t('board.searchPlaceholder')"
                            />
                        </div>

                        <Empty v-if="!rows.length" :text="$t('board.tabEmpty')">
                            <Button v-if="canManageLeads" :as="Link" variant="secondary" href="/anfragen/neu">
                                {{ $t("leads.createTitle") }}
                            </Button>
                        </Empty>

                        <Empty v-else-if="!filteredRows.length" :text="$t('board.noMatches')">
                            <Button variant="secondary" type="button" @click="query = ''">
                                {{ $t("projects.reset") }}
                            </Button>
                        </Empty>

                        <template v-else>
                            <div class="hidden flex-col px-4 pt-2 pb-6 max-[640px]:flex">
                                <article
                                    v-for="card in filteredRows"
                                    :key="card.id"
                                    class="flex flex-col gap-2 border-t border-border py-4 first:border-t-0"
                                >
                                    <div class="flex items-start justify-between gap-2">
                                        <Link
                                            :href="rowHref(card)"
                                            class="text-body font-semibold text-foreground no-underline hover:underline"
                                        >
                                            {{ card.names }}
                                        </Link>
                                        <Chip :tone="waitingTone(card.daysInStage, card.stale)">
                                            {{ waitingDaysLabel(card.daysInStage) }}
                                        </Chip>
                                    </div>

                                    <div class="flex flex-wrap items-center gap-2 text-small text-muted-foreground">
                                        <span>{{ occasionAndDate(card) }}</span>
                                        <Chip v-if="availabilityChip(card).tone" :tone="availabilityChip(card).tone!">
                                            {{ availabilityChip(card).label }}
                                        </Chip>
                                        <span v-else>{{ availabilityChip(card).label }}</span>
                                    </div>

                                    <Button
                                        :as="Link"
                                        :variant="nextStepFor(card).primary ? 'default' : 'secondary'"
                                        :href="nextStepFor(card).href"
                                        class="mt-1 w-full"
                                    >
                                        {{ nextStepFor(card).label }}
                                    </Button>
                                </article>
                            </div>

                            <div class="px-6 pt-2 pb-6 max-[640px]:hidden">
                                <Table>
                                    <thead>
                                        <tr>
                                            <TableHead>{{ $t("board.colClient") }}</TableHead>
                                            <TableHead>{{ $t("board.colOccasionDate") }}</TableHead>
                                            <TableHead>{{ $t("board.colWaitingSince") }}</TableHead>
                                            <TableHead>{{ $t("board.colAvailability") }}</TableHead>
                                            <TableHead align="right">{{ $t("board.colNextStep") }}</TableHead>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <TableRow v-for="card in filteredRows" :key="card.id">
                                            <TableCell tone="name">
                                                <Link :href="rowHref(card)">
                                                    {{ card.names }}
                                                </Link>
                                            </TableCell>
                                            <TableCell>
                                                {{ occasionAndDate(card) }}
                                            </TableCell>
                                            <TableCell>
                                                <Chip :tone="waitingTone(card.daysInStage, card.stale)">
                                                    {{ waitingDaysLabel(card.daysInStage) }}
                                                </Chip>
                                            </TableCell>
                                            <TableCell>
                                                <Chip v-if="availabilityChip(card).tone" :tone="availabilityChip(card).tone!">
                                                    {{ availabilityChip(card).label }}
                                                </Chip>
                                                <span v-else class="text-small text-muted-foreground">
                                                    {{ availabilityChip(card).label }}
                                                </span>
                                            </TableCell>
                                            <TableCell align="right">
                                                <Button
                                                    :as="Link"
                                                    size="sm"
                                                    :variant="nextStepFor(card).primary ? 'default' : 'secondary'"
                                                    :href="nextStepFor(card).href"
                                                >
                                                    {{ nextStepFor(card).label }}
                                                </Button>
                                            </TableCell>
                                        </TableRow>
                                    </tbody>
                                </Table>
                            </div>
                        </template>
                    </template>
                </template>

                <AlertDialog v-model:open="confirmingClose">
                    <AlertDialogContent>
                        <AlertDialogHeader>
                            <AlertDialogTitle>{{ $t("board.closeTitle") }}</AlertDialogTitle>
                        </AlertDialogHeader>

                        <AlertDialogBody>
                            <Field v-slot="{ id }" :label="$t('board.outcome')">
                                <Select
                                    :model-value="closeForm.outcome"
                                    @update:model-value="(value) => (closeForm.outcome = String(value))"
                                >
                                    <SelectTrigger :id="id"><SelectValue /></SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="lost">{{ $t("board.outcomeLost") }}</SelectItem>
                                        <SelectItem value="declined">{{ $t("board.outcomeDeclined") }}</SelectItem>
                                        <SelectItem value="closed">{{ $t("board.outcomeClosed") }}</SelectItem>
                                    </SelectContent>
                                </Select>
                            </Field>

                            <Field
                                v-slot="{ id }"
                                :label="$t('board.closeReason')"
                                :error="closeForm.errors.reason"
                            >
                                <Input :id="id" v-model="closeForm.reason" type="text" />
                            </Field>
                        </AlertDialogBody>

                        <AlertDialogFooter>
                            <AlertDialogAction :disabled="closeForm.processing" @click="closeLead">
                                {{ $t("board.close") }}
                            </AlertDialogAction>
                            <AlertDialogCancel>{{ $t("common.cancel") }}</AlertDialogCancel>
                        </AlertDialogFooter>
                    </AlertDialogContent>
                </AlertDialog>

                <AlertDialog v-model:open="confirmingBook">
                    <AlertDialogContent>
                        <AlertDialogHeader>
                            <AlertDialogTitle>{{ $t("board.bookTitle") }}</AlertDialogTitle>
                        </AlertDialogHeader>
                        <AlertDialogBody>
                            <p class="m-0">{{ $t("board.bookConsequence") }}</p>
                        </AlertDialogBody>
                        <AlertDialogFooter>
                            <AlertDialogAction @click="book">{{ $t("board.book") }}</AlertDialogAction>
                            <AlertDialogCancel>{{ $t("common.cancel") }}</AlertDialogCancel>
                        </AlertDialogFooter>
                    </AlertDialogContent>
                </AlertDialog>
            </div>
        </Page>
    </AdminLayout>
</template>
