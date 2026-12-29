<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from "vue";
import { useI18n } from "vue-i18n";
import { completeTask } from "@/admin/lib/undoable";
import { Link, router, useForm } from "@inertiajs/vue3";
import AdminLayout from "@/admin/layouts/AdminLayout.vue";
import { Alert, AlertDescription, AlertTitle } from "@/ui/alert";
import { Button } from "@/ui/button";
import { ChoiceGroup } from "@/ui/choice-group";
import LineItems from "@/admin/components/quote/LineItems.vue";
import NoteThread from "@/admin/components/crm/NoteThread.vue";
import CappedList from "@/admin/components/crm/CappedList.vue";
import Composer from "@/admin/components/crm/Composer.vue";
import EmptyTiles from "@/admin/components/crm/EmptyTiles.vue";
import Panel from "@/admin/components/crm/Panel.vue";
import ProjectHistory from "@/admin/components/crm/ProjectHistory.vue";
import ProjectChain from "@/admin/components/crm/ProjectChain.vue";
import type { ChainRow } from "@/admin/components/crm/ProjectChain.vue";
import { DropdownMenuItem } from "@/ui/dropdown-menu";
import ProjectQueue from "@/admin/components/crm/ProjectQueue.vue";
import ProjectStep from "@/admin/components/crm/ProjectStep.vue";
import ShootAdvance from "@/admin/components/crm/ShootAdvance.vue";
import { Field } from "@/ui/field";
import { Input } from "@/ui/input";
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/ui/select";
import ProjectFields from "@/admin/components/crm/ProjectFields.vue";
import type { ProjectFieldValues } from "@/admin/components/crm/ProjectFields.vue";
import ProjectShell from "@/admin/components/crm/ProjectShell.vue";
import BookingResultPanel from "@/admin/components/crm/BookingResultPanel.vue";
import type { BookingResult } from "@/admin/components/crm/BookingResultPanel.vue";
import TaskCreateDialog from "@/admin/components/crm/TaskCreateDialog.vue";
import InstallmentInvoiceDialog from "@/admin/components/payments/InstallmentInvoiceDialog.vue";
import QuotePaymentHints from "@/admin/components/payments/QuotePaymentHints.vue";
import TickDateDialog from "@/admin/components/payments/TickDateDialog.vue";
import { isDatedTick, isUndatedTick } from "@/admin/lib/ticks";
import DeviationNotice from "@/admin/components/payments/DeviationNotice.vue";
import Card from "@/ui/page/Card.vue";
import { ROLE_SUGGESTIONS, roleLabel } from "@/admin/lib/roles";
import Section from "@/ui/page/Section.vue";
import { formatEuros, formatEurosRounded } from "@/lib/money";
import Chip from "@/ui/page/Chip.vue";
import { dayMonth, dayWithWeekday as day, daysUntil } from "@/admin/lib/dates";
import { INVOICE_CHIP } from "@/admin/lib/invoiceStatus";
import { documentMeta, documentStatusLabel, documentTone } from "@/admin/lib/caseDocuments";
import { isBare, timelineWindow } from "@/admin/lib/projectOverview";
import { chipClass } from "@/admin/lib/shoots";
import { nextStep, paymentCall, stepRows } from "@/admin/lib/projectNextStep";
import { sendQuoteHref } from "@/admin/lib/leadPrimary";
import { stepOnArrow } from "@/admin/lib/queueStep";
import { usePageCommands } from "@/admin/lib/paletteCommands";

type ProjectFieldDefinition = InstanceType<typeof ProjectFields>["$props"]["fields"][number];

const props = withDefaults(defineProps<{
    header: App.Crm.Screens.CaseHeaderData;
    shoots: App.Crm.Data.ShootData[];
    thread: App.Crm.Data.ThreadEntryData[];
    upcoming: App.Crm.Data.UpcomingData[];
    tasks: App.Crm.Data.TaskRowData[];
    shootOptions: { value: string; label: string }[];
    staffOptions: { value: string; label: string }[];
    anchors?: { value: string; label: string; group: string; on: string | null }[];
    documents?: App.Crm.Data.CaseDocumentData[];
    quote: App.Quotes.Data.QuoteData | null;
    supersededQuotes: { id: string; number: string | null; net: number }[];
    scope: {
        items: {
            id: string;
            title: string;
            quantity: number;
            unitPrice: number | null;
            state: string | null;
            wasUnitPrice: number | null;
        }[];
        delta: number;
        hasDraft: boolean;
    };
    fields: ProjectFieldDefinition[];
    fieldValues: ProjectFieldValues;
    stages: { value: string; label: string }[];
    sources: { value: string; label: string }[];
    roles: { value: string; label: string }[];
    presets: { source: string[] };
    stage: string | null;
    source: string | null;
    sourceOther: string | null;
    sourceLabel: string | null;
    inquiry: {
        text: string | null;
        typeLabel: string;
        sourceLabel: string | null;
        capturedVia: string | null;
        capturedAt: string;
    } | null;
    stalled: {
        shootId: string;
        label: string;
        date: string;
        days: number;
        status: string;
        since: string | null;
    } | null;
    bookingResult?: BookingResult | null;
}>(), {
    documents: () => [],
    bookingResult: null,
});

const { t } = useI18n();

const base = computed(() => `/auftraege/${props.header.id}`);
const galleriesHref = computed(() => props.header.tabs.find((tab) => tab.key === "galleries")?.href);
const messagesHref = computed(() => props.header.tabs.find((tab) => tab.key === "messages")?.href);

const reachable = ref<App.Crm.Data.CaseQueueRowData[]>([]);

function onKey(event: KeyboardEvent) {
    stepOnArrow(event, reachable.value, "/auftraege");
}

onMounted(() => addEventListener("keydown", onKey));
onUnmounted(() => removeEventListener("keydown", onKey));

const step = computed(() => (props.header.canManageShoots ? nextStep(props.shoots) : null));
const callHref = computed(() => paymentCall(props.header.paymentPlan, props.header.people));
const sendHref = computed(() => sendQuoteHref(props.quote, props.header.canManageQuotes));
const createQuote = computed(() => !props.header.isBooked && props.header.canManageQuotes && !props.quote);
const addShoot = computed(() => props.header.isBooked && props.header.canManageShoots && !props.shoots.length);
const canAddGallery = computed(() => props.header.isBooked && props.header.canManageShoots);
const addGallery = computed(() => canAddGallery.value && !step.value && !addShoot.value && !props.header.galleries.length && !!galleriesHref.value);
const delivered = computed(() => props.shoots.every((shoot) => shoot.isCancelled || !stepRows([shoot]).length));
const completeNow = computed(
    () =>
        props.header.isBooked &&
        props.header.canComplete &&
        !props.header.isCompleted &&
        !!props.header.galleries.length &&
        !step.value &&
        !callHref.value &&
        !addShoot.value &&
        delivered.value &&
        (!plan.value || plan.value.openTotal === 0),
);

function createGallery() {
    router.post(`${base.value}/galerien`);
}

usePageCommands(() => [
    ...(createQuote.value ? [{ id: "quote", title: t("quotes.create"), href: `/angebote/neu?projekt=${props.header.id}` }] : []),
    ...(sendHref.value ? [{ id: "send-quote", title: t("lead.sendQuote"), href: sendHref.value }] : []),
    ...(dueRate.value ? [{ id: "rate", title: t("payments.issueInvoice"), run: () => (issuingDue.value = true) }] : []),
    ...(addGallery.value ? [{ id: "gallery", title: t("galleries.create"), run: createGallery }] : []),
]);

function completeProject() {
    router.post(`${base.value}/abschluss`, {}, { preserveScroll: true });
}

function euro(minor: string | number | null) {
    return minor === null ? "—" : formatEurosRounded(Number(minor));
}

const phaseItems = computed(() => props.stages.filter((option) => option.value !== props.stage));

const planFromQuote = useForm<{ paymentPlan?: never }>({});

function createPlan() {
    planFromQuote.post(`${base.value}/zahlungsplan/aus-angebot`, { preserveScroll: true });
}

const issuingDue = ref(false);

function movePhase(stage: string) {
    router.post(`${base.value}/stufe`, { stage }, { preserveScroll: true });
}

const open = computed(() => props.tasks.filter((task) => !task.isDone));
const done = computed(() => props.tasks.filter((task) => task.isDone));
const showDone = ref(false);

const plan = computed(() => props.header.paymentPlan);
const canIssue = computed(() => props.header.canManagePaymentPlan && !plan.value?.settledOn);
const installments = computed(() => plan.value?.installments.filter((row) => row.status !== "cancelled") ?? []);
// A rate that is due, or due within two weeks, and has no invoice yet is what the head offers.
const dueRate = computed(() =>
    canIssue.value ? installments.value.find((row) => !row.invoiceId && row.status !== "paid" && !row.covered && daysUntil(row.dueOn) <= 14) : undefined,
);
const paid = computed(() => (plan.value ? plan.value.total - plan.value.openTotal : 0));
const paidShare = computed(() => (plan.value?.total ? Math.round((paid.value / plan.value.total) * 100) : 0));

const UPCOMING_ACTION = {
    invoiceOverdue: "toInvoice",
    invoiceUnsent: "toInvoice",
    quoteExpiring: "toQuote",
    task: "toTask",
    shoot: "toShoot",
} as const;

const upcomingRate = (item: App.Crm.Data.UpcomingData) =>
    props.header.paymentPlan?.installments.find((row) => row.id === item.installment);

function upcomingText(item: App.Crm.Data.UpcomingData) {
    if (item.kind === "invoiceMissing") {
        return t("project.upcoming.invoiceMissing", { date: dayMonth(item.date), amount: formatEurosRounded(item.amount ?? 0) });
    }

    const kind = item.kind as keyof typeof UPCOMING_ACTION;
    const title = item.title ?? t(kind === "quoteExpiring" ? "lead.quote" : "project.upcoming.invoice");

    if (kind === "invoiceOverdue") {
        return t("project.upcoming.invoiceOverdue", { title, amount: formatEurosRounded(item.amount ?? 0), count: item.days }, item.days);
    }
    if (kind === "task") {
        return item.overdue
            ? t("project.upcoming.taskOverdue", { title, count: item.days }, item.days)
            : t("project.upcoming.taskToday", { title });
    }

    return t(`project.upcoming.${kind}`, {
        title,
        date: kind === "shoot" ? day(item.date) : dayMonth(item.date),
    });
}

const leadUpcoming = computed(() => props.upcoming[0] ?? null);
const moreUpcoming = computed(() => props.upcoming.slice(1));
const showAllUpcoming = ref(false);

const bare = computed(() =>
    isBare({ shoots: props.shoots.length, quote: props.quote !== null, tasks: props.tasks.length, payments: installments.value.length }),
);

const tiles = computed(() => [
    { key: "shoot" as const, href: `${base.value}/shootings` },
    { key: "quote" as const, href: `/angebote/neu?projekt=${props.header.id}` },
    { key: "task" as const, href: `${base.value}/aufgaben` },
    { key: "form" as const, href: `${base.value}/frageboegen` },
    { key: "gallery" as const, href: galleriesHref.value ?? `${base.value}/galerien` },
].map((tile) => ({ ...tile, label: t(`project.tile.${tile.key}`) })));

const current = computed(() => props.shoots.findIndex((shoot) => chipClass(shoot, props.header.position.value) === "now"));
const timeline = computed(() => timelineWindow(props.shoots, current.value));

const STATE = {
    done: { text: "text-ok", dot: "bg-ring", line: "bg-ring" },
    now: { text: "font-semibold text-ring", dot: "border-[3px] border-ring bg-background", line: "bg-rule" },
    next: { text: "text-ink-2", dot: "bg-line-hover", line: "bg-rule" },
    off: { text: "text-faint", dot: "bg-line-hover", line: "bg-rule" },
};
const stateOf = (shoot: App.Crm.Data.ShootData) => STATE[chipClass(shoot, props.header.position.value)];

const taskRows = computed(() => (showDone.value ? done.value : open.value));

const textEditing = ref(false);
const anfrage = useForm({ inquiry_text: props.inquiry?.text ?? "" });

function saveAnfrage() {
    anfrage
        .transform((data) => ({ ...data, inquiry_text: data.inquiry_text.trim() || null }))
        .patch(`/anfragen/${props.header.id}`, {
            preserveScroll: true,
            onSuccess: () => (textEditing.value = false),
        });
}

const kontakteEditing = ref(false);
const canChoosePrimary = computed(
    () => props.header.canManageShoots && !props.header.people.some((person) => person.role === "primary" && !person.erased),
);
const kontakte = useForm({ people: props.header.people.map((person) => ({ id: person.id, role: roleLabel(person.role) })) });

function saveKontakte() {
    kontakte.patch(`/auftraege/${props.header.id}`, {
        preserveScroll: true,
        onSuccess: () => (kontakteEditing.value = false),
    });
}

const contractTab = computed(() => props.header.tabs.find((tab) => tab.key === "contract"));
const hasContract = computed(() => props.header.canManageContracts && !!contractTab.value);

const chain = computed<ChainRow[]>(() =>
    ([
        props.inquiry
            ? {
                  key: "inquiry",
                  label: t("project.lead"),
                  title: props.inquiry.typeLabel,
                  meta: [props.inquiry.capturedAt ? day(props.inquiry.capturedAt) : null, props.inquiry.sourceLabel].filter(Boolean).join(", "),
              }
            : null,
        props.quote
            ? {
                  key: "quote",
                  label: t("lead.quote"),
                  title: props.quote.number ?? t("lead.quote"),
                  meta: [props.quote.statusLabel, props.quote.validUntil ? t("lead.validUntil", { date: day(props.quote.validUntil) }) : null].filter(Boolean).join(", "),
                  amount: euro(props.quote.net),
                  href: `/angebote/${props.quote.id}`,
                  action: t("project.view"),
              }
            : null,
        hasContract.value
            ? {
                  key: "contract",
                  label: t("project.contract"),
                  title: t("project.contract"),
                  meta: contractTab.value?.count ? t("project.chainContract") : null,
                  href: `${base.value}/vertrag`,
                  action: t("project.view"),
              }
            : null,
    ] as (ChainRow | null)[]).filter((row): row is ChainRow => row !== null),
);

const detailsEditing = ref(false);

const details = useForm({
    name: props.header.name,
    stage: props.stage,
    source: props.source,
    source_other: props.sourceOther ?? "",
    fields: { ...props.fieldValues },
});
function saveDetails() {
    details.patch(`/auftraege/${props.header.id}`, {
        preserveScroll: true,
        onSuccess: () => (detailsEditing.value = false),
    });
}

const detailsSummary = computed(() =>
    props.fields
        .map((field) => [field, props.fieldValues[field.key]] as const)
        .filter(
            ([, value]) =>
                value !== null &&
                value !== undefined &&
                value !== "" &&
                !(Array.isArray(value) && !value.length),
        )
        .map(([field, value]) => {
            if (Array.isArray(value)) return value.join(", ");
            if (field.type === "boolean") return value ? "Ja" : "Nein";
            if (field.type === "date") return day(String(value));

            return String(value);
        })
        .join(", "),
);

const notes = computed(() => props.thread.filter((entry) => !entry.system).reverse());

function complete(row: App.Crm.Data.TaskRowData) {
    completeTask(row, { done: t("common.done"), undo: t("common.undo") });
}
</script>

<template>
    <AdminLayout :active="header.isBooked ? 'projekte' : 'anfragen'">
        <ProjectShell :header="header" active="overview">
            <template #left>
                <ProjectQueue :groups="header.queue" @update:rows="reachable = $event" />
            </template>
            <template v-if="phaseItems.length || canAddGallery" #menu>
                <DropdownMenuItem v-if="canAddGallery" @select="createGallery">{{ $t("galleries.create") }}</DropdownMenuItem>
                <DropdownMenuItem v-for="option in phaseItems" :key="option.value" @select="movePhase(option.value)">
                    {{ $t("project.switchTo", { stage: option.label }) }}
                </DropdownMenuItem>
            </template>
            <template v-if="sendHref || createQuote || dueRate || step || callHref || addShoot || addGallery || completeNow" #stage>
                <Button v-if="callHref" variant="outline" as-child class="max-[640px]:min-h-11">
                    <a :href="callHref">{{ $t("contacts.call") }}</a>
                </Button>
                <Button v-if="sendHref" variant="default" as-child class="max-[640px]:min-h-11">
                    <Link :href="sendHref">{{ $t("lead.sendQuote") }}</Link>
                </Button>
                <Button v-else-if="createQuote" variant="default" as-child class="max-[640px]:min-h-11">
                    <Link :href="`/angebote/neu?projekt=${header.id}`">{{ $t("quotes.create") }}</Link>
                </Button>
                <InstallmentInvoiceDialog v-else-if="dueRate" :installment="dueRate" :project-id="header.id" :people="header.people" :accepted-quotes="plan?.acceptedQuotes">
                    <Button variant="default" type="button" class="max-[640px]:min-h-11">
                        {{ $t("payments.issueInvoice") }}
                    </Button>
                </InstallmentInvoiceDialog>
                <Button v-else-if="addGallery" variant="default" type="button" class="max-[640px]:min-h-11" @click="createGallery">
                    {{ $t("galleries.create") }}
                </Button>
                <Button v-else-if="completeNow" variant="default" type="button" class="max-[640px]:min-h-11" @click="completeProject">
                    {{ $t("project.completeMenu") }}
                </Button>
                <ProjectStep v-else :header="header" :shoots="shoots" />
            </template>

            <template v-if="leadUpcoming" #banner>
                <div class="flex items-center gap-4 rounded-[var(--r-lg)] bg-accent-bg px-6 py-4 max-[640px]:flex-col max-[640px]:items-stretch max-[640px]:p-4">
                    <div class="min-w-0 flex-1">
                        <span class="block text-small text-ink-2">{{ $t("project.upcoming.heading") }}</span>
                        <b class="mt-1 block text-body font-semibold text-foreground">{{ upcomingText(leadUpcoming) }}</b>
                    </div>
                    <InstallmentInvoiceDialog
                        v-if="upcomingRate(leadUpcoming)"
                        :installment="upcomingRate(leadUpcoming)!"
                        :project-id="header.id"
                        :people="header.people"
                        :accepted-quotes="plan?.acceptedQuotes"
                    >
                        <Button variant="default" type="button" class="max-[640px]:w-full">
                            {{ $t("payments.issueInvoice") }}
                        </Button>
                    </InstallmentInvoiceDialog>
                    <Button
                        v-else-if="leadUpcoming.href"
                        variant="default"
                        as-child
                        class="max-[640px]:w-full"
                    >
                        <Link :href="leadUpcoming.href">
                            {{ $t(`project.upcoming.${UPCOMING_ACTION[leadUpcoming.kind as keyof typeof UPCOMING_ACTION]}`) }}
                        </Link>
                    </Button>
                </div>
            </template>

            <BookingResultPanel
                v-if="bookingResult"
                class="mb-4"
                :result="bookingResult"
                :can-book="header.canBook"
                :show-project-link="false"
            />

            <Alert
                v-if="stalled"
                class="mb-4 flex items-center gap-4 border-0 bg-[var(--due-bg)] px-4 py-4"
            >
                <div class="min-w-0">
                    <AlertTitle class="text-body font-semibold text-[var(--due)]">
                        {{ stalled.label }} {{ $t("projectQueue.days", stalled.days) }}
                    </AlertTitle>
                    <AlertDescription class="text-small text-ink-2">
                        {{ day(stalled.date) }},
                        {{ $t("project.stalledStatus", { stage: stalled.status, date: day(stalled.since) }) }}
                    </AlertDescription>
                </div>
                <div v-if="header.canManageShoots" class="ml-auto flex flex-none items-center gap-2">
                    <Button v-if="galleriesHref" variant="outline" type="button" @click="createGallery">
                        {{ $t("galleries.create") }}
                    </Button>
                </div>
            </Alert>

            <Panel v-if="moreUpcoming.length" class="mb-4" :title="$t('project.upcoming.heading')" :count="moreUpcoming.length">
                <ul class="m-0 list-none p-0">
                    <li
                        v-for="item in (showAllUpcoming ? moreUpcoming : moreUpcoming.slice(0, 2))"
                        :key="item.key"
                        class="flex min-h-12 items-center gap-4 border-t border-rule py-2 first:border-t-0 max-[640px]:flex-wrap max-[640px]:gap-2"
                    >
                        <span class="min-w-0 flex-1 break-words max-[640px]:basis-full">{{ upcomingText(item) }}</span>
                        <InstallmentInvoiceDialog v-if="upcomingRate(item)" :installment="upcomingRate(item)!" :project-id="header.id" :people="header.people" :accepted-quotes="plan?.acceptedQuotes">
                            <Button variant="secondary" type="button" class="max-[640px]:min-h-11">{{ $t("payments.issueInvoice") }}</Button>
                        </InstallmentInvoiceDialog>
                        <Button v-else-if="item.href" variant="secondary" as-child class="max-[640px]:min-h-11">
                            <Link :href="item.href">{{ $t(`project.upcoming.${UPCOMING_ACTION[item.kind as keyof typeof UPCOMING_ACTION]}`) }}</Link>
                        </Button>
                    </li>
                </ul>
                <Button
                    v-if="moreUpcoming.length > 2 && !showAllUpcoming"
                    variant="ghost"
                    type="button"
                    class="mt-2 max-[640px]:min-h-11"
                    @click="showAllUpcoming = true"
                >
                    {{ $t("project.upcoming.more", { count: moreUpcoming.length - 2 }) }}
                </Button>
            </Panel>

            <div class="@container">
                <div class="grid items-start gap-4 @[720px]:grid-cols-[minmax(0,1fr)_300px] @[960px]:grid-cols-[minmax(0,1fr)_340px]">
                    <div class="flex min-w-0 flex-col gap-4">
                        <Panel v-if="plan && (installments.length || plan.hints.length || (plan.waivableQuotes?.length ?? 0) > 0)" class="@container" :title="$t('dashboard.payments')">
                            <template #action>
                                <div class="ml-auto flex flex-wrap items-center gap-4">
                                    <span v-if="installments.length" class="text-small tabular-nums text-ink-2">
                                        {{ $t("project.paidSummary", { paid: euro(paid), total: euro(plan.total) }) }}
                                    </span>
                                    <Button
                                        v-if="header.canManagePaymentPlan && installments.some((row) => !row.invoiceNumber)"
                                        variant="secondary"
                                        size="sm"
                                        as-child
                                    >
                                        <Link :href="`/rechnungen/neu?projekt=${header.id}`">{{ $t("project.invoiceAdd") }}</Link>
                                    </Button>
                                </div>
                            </template>
                            <QuotePaymentHints :plan="plan" :project-id="header.id" :can-manage="header.canManagePaymentPlan" />
                            <div
                                v-if="installments.length"
                                class="mb-4 h-2 overflow-hidden rounded-full bg-rule"
                                role="img"
                                :aria-label="`${paidShare} %`"
                            >
                                <i class="block h-full rounded-full bg-ring" :style="{ width: `${paidShare}%` }" />
                            </div>
                            <div
                                v-for="row in installments"
                                :key="row.id"
                                class="grid min-h-16 grid-cols-[minmax(0,1fr)_auto] items-center gap-2 border-t border-rule py-2 first:border-t-0 @[520px]:grid-cols-[minmax(0,1fr)_auto_auto_auto]"
                            >
                                <div class="col-span-2 min-w-0 @[520px]:col-span-1">
                                    <b class="block break-words font-semibold text-foreground">{{ row.label }}</b>
                                    <div class="text-small text-ink-2">
                                        {{ [row.quoteNumber ? $t("quotePayments.quote", { number: row.quoteNumber }) : row.unclear ? $t("quotePayments.unclearRate") : null, row.invoiceNumber, $t("project.dueOn", { date: day(row.payableOn) }), row.invoiceId && row.paidAmount > 0 && row.remaining > 0 ? $t("payments.open", { amount: euro(row.remaining) }) : null].filter(Boolean).join(", ") }}
                                    </div>
                                    <div v-if="isUndatedTick(row)" class="mt-2 flex flex-wrap items-center gap-2">
                                        <Chip tone="warn">{{ $t("payments.tickUndated") }}</Chip>
                                        <TickDateDialog v-if="header.canManagePaymentPlan" :installment-id="row.id" />
                                    </div>
                                    <div v-else-if="header.canManagePaymentPlan && isDatedTick(row)" class="mt-2">
                                        <TickDateDialog :installment-id="row.id" :current-date="row.paidOn" :label="$t('payments.tickDateEdit')" />
                                    </div>
                                </div>
                                <span class="font-semibold tabular-nums text-foreground">{{ euro(row.amount) }}</span>
                                <Chip v-if="row.invoiceId" class="justify-self-start" :tone="INVOICE_CHIP[row.invoiceStatus!]">{{ row.invoiceStatusLabel }}</Chip>
                                <Chip v-else class="justify-self-start" tone="neutral">{{ $t("project.noInvoice") }}</Chip>
                                <div v-if="row.invoiceId" class="flex flex-wrap items-center gap-2">
                                    <InstallmentInvoiceDialog v-if="row.unclear && header.canManagePaymentPlan && row.status !== 'cancelled'" :installment="row" :project-id="header.id" :people="header.people" :accepted-quotes="plan?.acceptedQuotes">
                                        <Button variant="secondary" size="sm" type="button">{{ $t("payments.assignQuote") }}</Button>
                                    </InstallmentInvoiceDialog>
                                    <Button variant="secondary" size="sm" as-child>
                                        <Link :href="`/rechnungen/${row.invoiceId}`">{{ $t("project.toInvoice") }}</Link>
                                    </Button>
                                </div>
                                <InstallmentInvoiceDialog v-else-if="canIssue" :installment="row" :project-id="header.id" :people="header.people" :accepted-quotes="plan?.acceptedQuotes">
                                    <Button variant="secondary" size="sm" type="button">
                                        {{ row.unclear ? $t("payments.assignQuote") : $t("payments.issueInvoice") }}
                                    </Button>
                                </InstallmentInvoiceDialog>
                                <span v-else />
                            </div>
                            <DeviationNotice v-if="header.canManagePaymentPlan" :rows="installments" />
                        </Panel>

                        <Panel v-else-if="header.canCreatePaymentPlan" :title="$t('dashboard.payments')">
                            <p v-if="header.paymentPlanQuote?.invoiced" class="mt-0 mb-4 text-small text-ink-2 [overflow-wrap:anywhere]">
                                {{ $t("quotePayments.billed", { number: header.paymentPlanQuote.number, billed: formatEuros(header.paymentPlanQuote.billed), open: formatEuros(header.paymentPlanQuote.open) }) }}
                            </p>
                            <Button variant="secondary" type="button" class="max-sm:h-11" :disabled="planFromQuote.processing" @click="createPlan">
                                {{ $t("payments.create") }}
                            </Button>
                            <p v-if="planFromQuote.errors.paymentPlan" class="mt-2 mb-0 text-small text-destructive">{{ planFromQuote.errors.paymentPlan }}</p>
                        </Panel>

                        <Panel v-if="documents.length" :title="$t('project.documents')">
                            <ul class="m-0 list-none p-0">
                                <li
                                    v-for="doc in documents"
                                    :key="`${doc.kind}-${doc.id}`"
                                    class="flex min-h-16 items-center gap-4 border-t border-rule py-2 first:border-t-0"
                                >
                                    <div class="min-w-0 flex-1">
                                        <Link
                                            :href="doc.href"
                                            class="block truncate font-semibold text-foreground no-underline hover:underline"
                                        >
                                            {{ doc.title }}
                                        </Link>
                                        <span v-if="documentMeta(doc, t)" class="block text-small text-ink-2">
                                            {{ documentMeta(doc, t) }}
                                        </span>
                                    </div>
                                    <Chip :tone="documentTone(doc)">{{ documentStatusLabel(doc, t) }}</Chip>
                                </li>
                            </ul>
                        </Panel>
                        <ProjectChain v-else-if="chain.length > 1" :title="$t('project.chain')" :rows="chain" />

                        <EmptyTiles v-if="bare && !documents.length" :tiles="tiles" />

                        <Panel v-else :title="$t('lead.dates')" :count="shoots.length > 4 ? shoots.length : null">
                            <template #action>
                                <div class="ml-auto flex flex-wrap items-center gap-2">
                                    <Link
                                        v-if="shoots.length > 4"
                                        class="inline-flex min-h-10 items-center text-small font-semibold text-ring no-underline hover:underline"
                                        :href="`${base}/shootings`"
                                    >{{ $t("project.showAll") }}</Link>
                                    <Button v-if="canAddGallery && !header.galleries.length && !addGallery" variant="secondary" size="sm" type="button" @click="createGallery">
                                        {{ $t("galleries.create") }}
                                    </Button>
                                    <Button v-if="header.canManageShoots" variant="secondary" size="sm" as-child>
                                        <Link :href="`${base}/shootings`">+ {{ $t("project.shootAdd") }}</Link>
                                    </Button>
                                </div>
                            </template>

                            <div v-if="shoots.length" class="mt-4 grid gap-4 [grid-template-columns:repeat(auto-fit,minmax(190px,1fr))]">
                                <div v-for="shoot in timeline" :key="shoot.id" class="group relative min-w-0 pt-6">
                                    <span class="absolute top-[6px] left-0 -right-4 h-0.5 group-last:hidden" :class="stateOf(shoot).line" />
                                    <span class="absolute top-0 left-0 size-3.5 rounded-full" :class="stateOf(shoot).dot" />
                                    <span class="block text-small" :class="stateOf(shoot).text">{{ shoot.statusLabel }}</span>
                                    <b class="mt-1 block font-semibold">{{ day(shoot.date) }}</b>
                                    <div>{{ shoot.label ?? shoot.kind }}</div>
                                    <div v-if="shoot.venue" class="text-small text-ink-2">{{ shoot.venue }}</div>
                                    <div v-if="!$page.props.soloStudio && shoot.crew.length" class="text-small text-ink-2">
                                        {{ shoot.crew.map((member) => member.name).join(", ") }}
                                    </div>
                                    <ShootAdvance v-if="header.canManageShoots" class="mt-4" :shoot="shoot" />
                                </div>
                            </div>
                        </Panel>

                        <Panel v-if="!bare" id="aufgaben" :title="$t('project.tasks')">
                            <template #action>
                                <div class="ml-auto">
                                    <TaskCreateDialog
                                        v-if="header.canManageTasks"
                                        :project-id="header.id"
                                        :shoot-options="shootOptions"
                                        :staff-options="staffOptions"
                                        :anchors="anchors ?? []"
                                    />
                                </div>
                            </template>

                            <ChoiceGroup
                                class="mb-2 w-fit"
                                :model-value="showDone ? 'done' : 'open'"
                                :options="[
                                    { value: 'open', label: $t('project.tasksOpen', { count: open.length }) },
                                    { value: 'done', label: $t('project.tasksDone', { count: done.length }) },
                                ]"
                                @update:model-value="showDone = $event === 'done'"
                            />

                            <CappedList
                                v-slot="{ item: row }"
                                :items="taskRows"
                                :limit="3"
                                :more-href="`${base}/aufgaben`"
                                :total="showDone ? done.length : open.length"
                            >
                                <div class="flex min-h-11 items-center gap-2 border-t border-rule first:border-t-0">
                                    <span
                                        v-if="row.isDone"
                                        class="grid size-6 flex-none place-items-center rounded-full bg-ok-bg text-ok"
                                    >
                                        <svg class="size-3 fill-none stroke-current [stroke-linecap:round] [stroke-linejoin:round] [stroke-width:3]" viewBox="0 0 24 24">
                                            <path d="M4 12l5 5L20 6" />
                                        </svg>
                                    </span>
                                    <button
                                        v-else
                                        class="-mx-2 grid size-10 flex-none cursor-pointer place-items-center"
                                        type="button"
                                        :aria-label="$t('project.taskComplete')"
                                        @click="complete(row)"
                                    >
                                        <span class="size-6 rounded-full border-[1.5px] border-line-hover hover:border-ring hover:bg-[var(--accent-bg)]" />
                                    </button>
                                    <span class="min-w-0 flex-1 truncate" :class="row.isDone && 'text-ink-2'">{{ row.title }}</span>
                                    <span
                                        class="text-small tabular-nums"
                                        :class="row.isOverdue && !row.isDone ? 'text-destructive' : 'text-ink-2'"
                                    >{{ row.dueOn ? day(row.dueOn) : "" }}</span>
                                </div>
                            </CappedList>
                        </Panel>

                        <Card
                            v-model:editing="detailsEditing"
                            :title="$t('project.details')"
                            :summary="detailsSummary"
                            editable
                            @cancel="details.reset()"
                            @save="saveDetails"
                        >
                            <ProjectFields
                                v-model="details.fields"
                                :editing="false"
                                :errors="details.errors"
                                :fields="fields"
                            />

                            <template #edit>
                                <div class="flex flex-wrap gap-2">
                                    <Field v-slot="{ id }" dense class="min-w-[220px] flex-1" :label="$t('leads.name')" :error="details.errors.name">
                                        <Input :id="id" v-model="details.name" type="text" />
                                    </Field>

                                    <Field v-if="stage" dense class="w-[220px] flex-none" :label="$t('project.position')">
                                        <Select v-model="details.stage">
                                            <SelectTrigger><SelectValue /></SelectTrigger>
                                            <SelectContent>
                                                <SelectItem
                                                    v-for="option in stages"
                                                    :key="option.value"
                                                    :value="option.value"
                                                >
                                                    {{ option.label }}
                                                </SelectItem>
                                            </SelectContent>
                                        </Select>
                                    </Field>

                                    <Field dense class="w-[220px] flex-none" :label="$t('leads.source')">
                                        <Select v-model="details.source">
                                            <SelectTrigger><SelectValue /></SelectTrigger>
                                            <SelectContent>
                                                <SelectItem
                                                    v-for="option in sources"
                                                    :key="option.value"
                                                    :value="option.value"
                                                >
                                                    {{ option.label }}
                                                </SelectItem>
                                            </SelectContent>
                                        </Select>
                                        <Input
                                            v-if="details.source === 'other'"
                                            v-model="details.source_other"
                                            class="mt-2"
                                            type="text"
                                            list="source-presets"
                                        />
                                        <datalist id="source-presets">
                                            <option v-for="value in presets.source" :key="value" :value="value" />
                                        </datalist>
                                    </Field>
                                </div>

                                <ProjectFields
                                    v-model="details.fields"
                                    class="mt-4"
                                    editing
                                    :errors="details.errors"
                                    :fields="fields"
                                />
                            </template>
                        </Card>

                        <Section v-if="scope.items.length && (!quote || scope.delta || scope.items.some((item) => item.state))" :title="$t('project.scope')">
                            <LineItems
                                class="[&>div]:py-2 [&>div]:border-t-0"
                                :items="scope.items"
                            >
                                <template #note="{ item }">
                                    <span v-if="item.state" class="ml-1 text-small text-ring">{{
                                        $t(`project.scope_${item.state}`)
                                    }}</span>
                                </template>
                                <template #priceNote="{ item }">
                                    <span
                                        v-if="item.state === 'changed'"
                                        class="mt-1 block text-small font-normal text-ring"
                                    >{{ euro(item.wasUnitPrice) }}</span>
                                </template>
                            </LineItems>

                            <p
                                v-if="scope.delta"
                                class="mt-2 text-small text-ink-2 [&_em]:not-italic [&_em]:text-ring"
                            >
                                <em>{{
                                    $t("project.scopeDelta", { amount: euro(Math.abs(scope.delta)) })
                                }}</em>
                                <Link
                                    class="ml-4 text-small whitespace-nowrap text-ring no-underline hover:underline"
                                    :href="`/auftraege/${header.id}/angebote`"
                                >
                                    {{ $t("project.sendAddendum") }}
                                </Link>
                            </p>
                        </Section>

                        <Panel :title="$t('lead.notes')" :count="notes.length > 3 ? notes.length : null">
                            <NoteThread
                                compact
                                :entries="notes"
                                :action="`${base}/notizen`"
                                :limit="3"
                                :more-href="`${base}/notizen`"
                                :can-manage="header.canManageNotes"
                            />
                        </Panel>
                    </div>

                    <div class="flex min-w-0 flex-col gap-4">
                        <Panel id="kunde" :title="$t('project.contact')">
                            <template #action>
                                <div class="ml-auto flex items-center gap-2">
                                    <Link
                                        v-if="messagesHref"
                                        :href="messagesHref"
                                        class="inline-flex min-h-8 items-center text-small font-semibold text-ring no-underline hover:underline"
                                    >
                                        {{ $t("project.message") }}
                                    </Link>
                                    <Button
                                        v-if="header.canManageShoots && !kontakteEditing"
                                        variant="ghost"
                                        size="sm"
                                        type="button"
                                        @click="kontakteEditing = true"
                                    >
                                        {{ $t("lead.edit") }}
                                    </Button>
                                </div>
                            </template>

                            <template v-if="kontakteEditing">
                                <datalist id="rollen">
                                    <option v-for="value in ROLE_SUGGESTIONS" :key="value" :value="value" />
                                </datalist>
                                <div
                                    v-for="(person, index) in kontakte.people"
                                    :key="person.id"
                                    class="flex flex-wrap items-end gap-2 border-t border-rule py-2 first:border-t-0"
                                >
                                    <span class="min-w-[148px] flex-1 pb-2 font-semibold">{{ header.people[index].name }}</span>
                                    <Field v-slot="{ id }" dense class="w-[168px] flex-none" :label="$t('leads.role')" :error="kontakte.errors[`people.${index}.role`]">
                                        <Input :id="id" v-model="person.role" type="text" list="rollen" />
                                    </Field>
                                </div>
                                <div class="mt-4 flex gap-2">
                                    <Button variant="default" type="button" :disabled="kontakte.processing" @click="saveKontakte">{{ $t("common.save") }}</Button>
                                    <Button variant="outline" type="button" @click="kontakte.reset(); kontakteEditing = false">{{ $t("common.cancel") }}</Button>
                                </div>
                            </template>

                            <template v-else>
                                <div
                                    v-for="person in header.people"
                                    :key="person.id"
                                    class="flex flex-col gap-1 border-t border-rule py-2 first:border-t-0"
                                >
                                    <div class="flex flex-wrap items-center gap-2">
                                        <Link class="min-w-0 flex-1 font-semibold text-foreground no-underline hover:underline" :href="`/kontakte/${person.id}`">
                                            {{ person.name }}
                                        </Link>
                                        <span class="rounded-full bg-sunk px-2 py-1 text-small text-ink-2">{{ roleLabel(person.role) }}</span>
                                    </div>
                                    <a v-if="person.email" class="truncate text-small text-ring no-underline hover:underline" :href="`mailto:${person.email}`">{{ person.email }}</a>
                                    <a v-if="person.phone" class="text-small text-ring no-underline hover:underline" :href="`tel:${person.phone.replace(/ /g, '')}`">{{ person.phone }}</a>
                                    <div v-if="(!person.email && !person.phone) || (canChoosePrimary && !person.erased)" class="mt-1 flex flex-wrap gap-2">
                                        <Button v-if="!person.email && !person.phone" variant="secondary" size="sm" as-child>
                                            <Link :href="`/kontakte/${person.id}`">{{ $t("project.contactDetails") }}</Link>
                                        </Button>
                                        <Button
                                            v-if="canChoosePrimary && !person.erased"
                                            variant="secondary"
                                            size="sm"
                                            type="button"
                                            @click="router.post(`/auftraege/${header.id}/hauptkontakt`, { contact: person.id }, { preserveScroll: true })"
                                        >{{ $t("project.setPrimaryContact") }}</Button>
                                    </div>
                                </div>
                            </template>

                            <div v-if="inquiry" class="mt-4 border-t border-rule pt-3">
                                <div class="mb-1 flex items-center gap-2">
                                    <b class="font-semibold">{{ $t("project.lead") }}</b>
                                    <Button
                                        v-if="header.canManageShoots && inquiry.text"
                                        class="ml-auto"
                                        variant="ghost"
                                        size="sm"
                                        type="button"
                                        @click="textEditing = !textEditing"
                                    >{{ $t("lead.edit") }}</Button>
                                </div>
                                <template v-if="inquiry.text && !textEditing">
                                    <p class="m-0 max-w-[68ch] whitespace-pre-line text-small">{{ inquiry.text }}</p>
                                    <p class="mt-2 mb-0 text-small text-ink-2">
                                        {{ [inquiry.typeLabel, inquiry.sourceLabel].filter(Boolean).join(", ") }}
                                    </p>
                                </template>
                                <Composer
                                    v-else
                                    v-model="anfrage.inquiry_text"
                                    :placeholder="$t('leads.inquiryText')"
                                    :label="$t('leads.inquiryText')"
                                    :send-label="$t('project.send')"
                                    :busy="anfrage.processing"
                                    :allow-empty="textEditing"
                                    @send="saveAnfrage"
                                />
                                <p v-if="anfrage.errors.inquiry_text" class="mt-2 mb-0 text-small text-destructive">{{ anfrage.errors.inquiry_text }}</p>
                            </div>
                        </Panel>

                        <ProjectHistory
                            :project-id="header.id"
                            :refresh="thread"
                            :title="$t('project.recent')"
                            :limit="5"
                            :all-href="`${base}/verlauf`"
                        />
                    </div>
                </div>
            </div>
        </ProjectShell>
        <InstallmentInvoiceDialog v-if="dueRate" bare v-model:open="issuingDue" :installment="dueRate" :project-id="header.id" :people="header.people" :accepted-quotes="plan?.acceptedQuotes" />
    </AdminLayout>
</template>
