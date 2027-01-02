<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, useTemplateRef } from "vue";
import { useI18n } from "vue-i18n";
import { completeTask } from "@/admin/lib/undoable";
import { Link, router, useForm, usePage } from "@inertiajs/vue3";
import AdminLayout from "@/admin/layouts/AdminLayout.vue";
import Card from "@/ui/page/Card.vue";
import Chip from "@/ui/page/Chip.vue";
import ContactTypeahead from "@/admin/components/crm/ContactTypeahead.vue";
import InquiryReplyWorkspace from "@/admin/components/crm/InquiryReplyWorkspace.vue";
import LeadQueue from "@/admin/components/crm/LeadQueue.vue";
import LeadRail from "@/admin/components/crm/LeadRail.vue";
import CappedList from "@/admin/components/crm/CappedList.vue";
import Composer from "@/admin/components/crm/Composer.vue";
import BookDialog from "@/admin/components/crm/BookDialog.vue";
import BookingWorkspace from "@/admin/components/crm/BookingWorkspace.vue";
import type { BookingPreview } from "@/admin/components/crm/BookingWorkspace.vue";
import EmptyTiles from "@/admin/components/crm/EmptyTiles.vue";
import MetricBand from "@/admin/components/crm/MetricBand.vue";
import type { BandMetric } from "@/admin/components/crm/MetricBand.vue";
import Panel from "@/admin/components/crm/Panel.vue";
import ProjectChain from "@/admin/components/crm/ProjectChain.vue";
import type { ChainRow } from "@/admin/components/crm/ProjectChain.vue";
import QuoteList from "@/admin/components/quote/QuoteList.vue";
import NoteThread from "@/admin/components/crm/NoteThread.vue";
import MessageThread from "@/admin/components/crm/MessageThread.vue";
import ProjectShell from "@/admin/components/crm/ProjectShell.vue";
import ShootFields from "@/admin/components/crm/ShootFields.vue";
import ShootRow from "@/admin/components/crm/ShootRow.vue";
import { Button } from "@/ui/button";
import { ChoiceGroup } from "@/ui/choice-group";
import { DatePicker } from "@/ui/date-picker";
import { Field } from "@/ui/field";
import { Input } from "@/ui/input";
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/ui/select";
import { Textarea } from "@/ui/textarea";
import { AlertDialog, AlertDialogAction, AlertDialogBody, AlertDialogCancel, AlertDialogContent, AlertDialogDescription, AlertDialogFooter, AlertDialogHeader, AlertDialogTitle } from "@/ui/alert-dialog";
import { formatEurosRounded } from "@/lib/money";
import { DropdownMenuItem } from "@/ui/dropdown-menu";
import { groupEntries } from "@/admin/lib/groupEntries";
import { stepOnArrow } from "@/admin/lib/queueStep";
import { ROLE_SUGGESTIONS, roleLabel, roleValue } from "@/admin/lib/roles";
import { dayWithWeekday as day, daysUntil } from "@/admin/lib/dates";
import { bandMetrics, isBare } from "@/admin/lib/projectOverview";
import { dayAndMonth } from "@/admin/lib/shoots";
import { classifyDateConflicts, waitingHeadline } from "@/admin/lib/inquiryReply";

const props = withDefaults(defineProps<{
    queue: { key: string; rows: App.Crm.Data.LeadQueueRowData[] }[];
    lead: {
        id: string;
        projectId: string;
        name: string;
        type: string;
        typeOther: string | null;
        typeLabel: string;
        source: string | null;
        sourceOther: string | null;
        sourceLabel: string | null;
        stage: string;
        stageLabel: string;
        inquiryText: string | null;
        capturedVia: string | null;
        capturedAt: string;
        waitingDays?: number;
        waitingForReply?: boolean;
        lostReason: string | null;
        outcomeLabel: string | null;
    };
    people: App.Crm.Data.CasePersonData[];
    shoots: App.Crm.Data.ShootData[];
    quote: App.Quotes.Data.QuoteData | null;
    supersededQuotes: { id: string; number: string | null; net: number }[];
    tasks: App.Crm.Data.TaskRowData[];
    thread: App.Crm.Data.ThreadEntryData[];
    types: { value: string; label: string }[];
    sources: { value: string; label: string }[];
    presets: { type: string[]; source: string[] };
    week: { date: string; what: string; projectId: string }[];
    conflicts: App.Crm.Data.DateConflictData[];
    stages: { value: string; label: string; anchor: string | null }[];
    tab: "overview" | "quotes" | "messages" | "info";
    header: App.Crm.Screens.CaseHeaderData;
    conversation: App.Engagement.Data.ThreadData | null;
    quotes: App.Quotes.Data.QuoteData[];
    payments: { number: string | null; rows: { label: string; amount: number }[] } | null;
    mailTemplates?: App.Documents.Data.MailTemplateData[];
    replyToken?: string;
    partialReply?: { token: string; subject: string; body: string } | null;
    replyBlocker?: string | null;
    replyPartialPending?: boolean;
    replyLatestMessageId?: string | null;
    booking?: BookingPreview | null;
}>(), {
    mailTemplates: () => [],
    replyToken: "",
    partialReply: null,
    replyBlocker: null,
    replyPartialPending: false,
    replyLatestMessageId: undefined,
    booking: null,
});

const quoteTab = computed(() => `/anfragen/${props.lead.id}/angebot`);
const newQuote = computed(() => `/angebote/neu?projekt=${props.lead.projectId}`);

// The inquiry is the conversation's first line, written before there was a
// thread to hold it.
const inquiry = computed(() =>
    props.lead.inquiryText === null
        ? null
        : {
              author: (props.people.find((person) => person.role === "primary") ?? props.people[0])?.name ?? "",
              at: props.lead.capturedAt,
              body: props.lead.inquiryText,
          },
);

const reachable = ref<App.Crm.Data.LeadQueueRowData[]>([]);

function onKey(event: KeyboardEvent) {
    stepOnArrow(event, reachable.value, "/anfragen");
}

onMounted(() => addEventListener("keydown", onKey));
onUnmounted(() => removeEventListener("keydown", onKey));

/*
 * Kein Bearbeiten-Modus über den ganzen Bildschirm mehr: jede Karte hält ihr
 * eigenes Formular und schickt ihre eigene Teilmenge. Wer die Kontakte
 * speichert, hat den Anfragetext nicht in der Hand.
 */
const textEditing = ref(
    typeof window !== "undefined" && new URLSearchParams(window.location.search).get("bearbeiten") === "1",
);
const kontakteEditing = ref(false);
const canChoosePrimary = computed(
    () => props.header.canManageShoots && !props.people.some((person) => person.role === "primary" && !person.erased),
);
const termineEditing = ref(false);

const anfrage = useForm({
    inquiry_text: props.lead.inquiryText ?? "",
});

// Typ und Quelle stehen in der Seitenspalte und speichern bei jeder Änderung:
// zwei Auswahlen brauchen keinen Bearbeiten-Modus.
const details = useForm({
    type: props.lead.type,
    type_other: props.lead.typeOther ?? "",
    source: props.lead.source,
    source_other: props.lead.sourceOther ?? "",
});

function saveDetail(field: "type" | "source") {
    details
        .transform((data) => ({
            [field]: data[field],
            [`${field}_other`]: data[field] === "other" ? blank(data[`${field}_other`]) : null,
        }))
        .patch(`/anfragen/${props.lead.id}`, { preserveScroll: true });
}

const kontaktRows = (people: App.Crm.Data.CasePersonData[]) =>
    people.map((person) => ({
        id: person.id,
        name: person.name,
        role: roleLabel(person.role),
        email: person.email ?? "",
        phone: person.phone ?? "",
    }));

const kontakte = useForm({ people: kontaktRows(props.people) });

function editKontakte() {
    kontakte.defaults({ people: kontaktRows(props.people) });
    kontakte.reset();
    kontakteEditing.value = true;
}

function cancelKontakte() {
    kontakte.reset();
    kontakte.clearErrors();
    closeAdding();
    kontakteEditing.value = false;
}

const termine = useForm({
    shoots: props.shoots.map((shoot) => ({
        id: shoot.id,
        date: shoot.date ?? "",
        venue_name: shoot.venueName ?? "",
        venue_city: shoot.venueCity ?? "",
        call_time: shoot.callTime ?? "",
        end_time: shoot.endTime ?? "",
    })),
});

const blank = (value: string) => (value === "" ? null : value);

function saveAnfrage() {
    anfrage
        .transform((data) => ({ ...data, inquiry_text: blank(data.inquiry_text) }))
        .patch(`/anfragen/${props.lead.id}`, {
            preserveScroll: true,
            onSuccess: () => (textEditing.value = false),
        });
}

// Die neue Zeile geht mit den übrigen Kontakten in einer Transaktion: scheitert
// sie, bleibt die Karte offen und der Grund steht am Feld.
function saveKontakte() {
    if (saving.value) return;
    saving.value = true;
    const stored = new Map(props.people.map((person) => [person.id, person.role]));
    const contact = newContactFilled() ? newContactPayload() : null;
    newContact.clearErrors();

    kontakte
        .transform((data) => ({
            people: data.people.map((person) => ({
                ...person,
                role: roleValue(person.role, stored.get(person.id) ?? person.role),
                email: blank(person.email),
                phone: blank(person.phone),
            })),
            ...(contact && { contact }),
        }))
        .patch(`/anfragen/${props.lead.id}`, {
            preserveScroll: true,
            onError: (errors) => {
                for (const [key, message] of Object.entries(errors)) {
                    if (key.startsWith("contact.")) newContact.setError(key.slice(8) as keyof typeof newContact.errors, message);
                }
            },
            onSuccess: () => {
                closeAdding();
                kontakteEditing.value = false;
            },
            onFinish: () => (saving.value = false),
        });
}

function saveTermine() {
    termine
        .transform((data) => ({
            shoots: data.shoots.map((shoot) => ({
                ...shoot,
                date: blank(shoot.date),
                call_time: blank(shoot.call_time),
                end_time: blank(shoot.end_time),
            })),
        }))
        .patch(`/anfragen/${props.lead.id}`, {
            preserveScroll: true,
            onSuccess: () => (termineEditing.value = false),
        });
}

// Wer sonst noch am Fall hängt. Der Name sucht bestehende Kontakte, bevor er
// einen neuen anlegt — die Reihenfolge ist der Duplikatschutz.
const adding = ref(false);
const picked = ref<App.Crm.Data.ContactSuggestionData | null>(null);
const newContact = useForm({ contact_id: "", name: "", email: "", phone: "", role: "" });

function pick(contact: App.Crm.Data.ContactSuggestionData | null) {
    picked.value = contact;
    newContact.contact_id = contact?.id ?? "";
    newContact.name = contact?.name ?? "";
}

// Speichern und „+ Kontakt“ teilen sich die Sperre: ein Doppelklick oder
// beides kurz nacheinander legt sonst denselben Kontakt zweimal an.
const saving = ref(false);

const newContactFilled = () => [newContact.contact_id, newContact.name, newContact.email, newContact.phone].some((value) => value.trim() !== "");

const newContactPayload = () => ({
    contact_id: blank(newContact.contact_id),
    name: blank(newContact.name),
    email: blank(newContact.email),
    phone: blank(newContact.phone),
    role: blank(newContact.role),
});

function closeAdding() {
    newContact.reset();
    newContact.clearErrors();
    picked.value = null;
    adding.value = false;
}

function addContact() {
    if (saving.value) return;
    saving.value = true;

    newContact.transform(newContactPayload).post(`/anfragen/${props.lead.id}/kontakte`, {
        preserveScroll: true,
        onSuccess: () => {
            const listed = new Set(kontakte.people.map((person) => person.id));
            kontakte.people.push(...kontaktRows(props.people.filter((person) => !listed.has(person.id))));
            closeAdding();
        },
        onFinish: () => (saving.value = false),
    });
}

const removing = ref<{ id: string; name: string } | null>(null);
const removeOpen = ref(false);

function askRemoveContact(person: { id: string; name: string }) {
    removing.value = person;
    removeOpen.value = true;
}

function removeContact(id: string) {
    router.delete(`/anfragen/${props.lead.id}/kontakte/${id}`, { preserveScroll: true });
}

function addShoot() {
    router.post(`/auftraege/${props.lead.projectId}/shootings`, {}, { preserveScroll: true });
}

function removeShoot(id: string) {
    router.delete(`/shootings/${id}`, { preserveScroll: true });
}

const notes = computed(() => props.thread.filter((entry) => !entry.system).reverse());
const events = computed(() => groupEntries(props.thread.filter((entry) => entry.system).reverse()));

// Same rule as the board: "booked" writes the booking, so it asks first.
const booking = ref(false);
const quoteDialog = ref(false);
const shell = useTemplateRef<InstanceType<typeof ProjectShell>>("shell");

function move(stage: string) {
    if (stage === "booked") {
        if (props.header.openQuotes.length) quoteDialog.value = true;
        else booking.value = true;

        return;
    }

    router.post(`/anfragen/${props.lead.id}/stufe`, { stage }, { preserveScroll: true });
}

function book() {
    router.post(`/anfragen/${props.lead.id}/stufe`, { stage: "booked" }, { preserveScroll: true });
    booking.value = false;
}

const task = useForm({ title: "", audience: "internal", due_on: "" });

function addTask() {
    task.post(`/auftraege/${props.lead.projectId}/aufgaben`, {
        preserveScroll: true,
        onSuccess: () => task.reset(),
    });
}

const { t } = useI18n();
const page = usePage();
const canManageSettings = computed(() => (page.props.auth?.can ?? []).includes("manage_settings"));
const byline = (author: string | null) =>
    page.props.soloStudio && author === page.props.auth.user?.name ? null : author;
const base = computed(() => `/auftraege/${props.lead.id}`);

const euro = (minor: string | number) => formatEurosRounded(Number(minor));
const open = computed(() => props.tasks.filter((row) => !row.isDone));
const done = computed(() => props.tasks.filter((row) => row.isDone));
const showDone = ref(false);
const taskRows = computed(() => (showDone.value ? done.value : open.value));
const phaseItems = computed(() => props.stages.filter((option) => option.value !== props.lead.stage));
const createQuote = computed(() => (!props.quote && props.header.canManageQuotes ? newQuote.value : null));
const addingTask = ref(false);

function complete(row: App.Crm.Data.TaskRowData) {
    completeTask(row, { done: t('common.done'), undo: t('common.undo') });
}

const primary = computed(() => props.shoots.find((shoot) => shoot.isPrimary));
const primaryContact = computed(() => {
    const contact = props.people.find((person) => person.role === "primary") ?? props.people[0] ?? null;
    return contact
        ? { id: contact.id, name: contact.name, email: contact.email, phone: contact.phone }
        : null;
});
const waitingDays = computed(() => {
    if (typeof props.lead.waitingDays === "number") return props.lead.waitingDays;
    for (const group of props.queue) {
        const match = group.rows.find((row) => row.id === props.lead.id);
        if (match) return match.waitingDays;
    }
    return 0;
});
const waitingForReply = computed(() => Boolean(props.lead.waitingForReply));
const detailHeadline = computed(() =>
    props.lead.outcomeLabel || !waitingForReply.value
        ? props.header.name
        : waitingHeadline(props.header.names || props.header.name, waitingDays.value, props.people.length),
);
const latestMessageId = computed(() => {
    const messages = props.conversation?.messages ?? [];
    return messages.length ? messages[messages.length - 1].id : null;
});

const declining = ref(false);
const declineForm = useForm({ outcome: "declined", reason: "" });

function submitDecline() {
    declineForm.post(`/anfragen/${props.lead.id}/schliessen`, {
        preserveScroll: true,
        onSuccess: () => {
            declining.value = false;
            declineForm.reset("reason");
        },
    });
}
const days = computed(() => (props.header.primaryDate ? daysUntil(props.header.primaryDate) : Number.NaN));

const metrics = computed<BandMetric[]>(() => [
    {
        label: t("project.primary"),
        value: props.header.primaryDate ? (dayAndMonth(props.header.primaryDate) ?? null) : null,
        sub: [
            Number.isNaN(days.value) ? null : days.value >= 0 ? t("project.daysUntil", days.value) : t("project.daysAgo", -days.value),
            primary.value?.venue,
        ].filter(Boolean).join(" · "),
    },
    {
        label: t("lead.quote"),
        value: props.quote ? euro(props.quote.net) : null,
        sub: props.quote ? t("project.netStatus", { status: props.quote.statusLabel.toLowerCase() }) : undefined,
    },
    {
        label: t("quotes.validUntil"),
        value: props.quote?.validUntil ? (dayAndMonth(props.quote.validUntil) ?? null) : null,
    },
    {
        label: t("project.openTasks"),
        value: open.value.length ? String(open.value.length) : null,
    },
]);
const hasBand = computed(() => bandMetrics(metrics.value).length > 0);

const chain = computed<ChainRow[]>(() => [
    {
        key: "inquiry",
        label: t("project.lead"),
        title: props.lead.typeLabel,
        meta: [day(props.lead.capturedAt), props.lead.sourceLabel].filter(Boolean).join(" · "),
    },
    props.quote
        ? {
              key: "quote",
              label: t("lead.quote"),
              title: props.quote.number ?? t("lead.quote"),
              meta: [props.quote.statusLabel, props.quote.validUntil ? t("lead.validUntil", { date: day(props.quote.validUntil) }) : null].filter(Boolean).join(" · "),
              amount: euro(props.quote.net),
              href: `/angebote/${props.quote.id}`,
              action: t("project.view"),
          }
        : {
              key: "quote",
              label: t("lead.quote"),
              title: t("lead.quote"),
              href: createQuote.value,
              action: createQuote.value ? t("project.chainQuoteCreate") : null,
          },
]);

const bare = computed(() =>
    isBare({ shoots: props.shoots.length, quote: props.quote !== null, tasks: props.tasks.length + notes.value.length, payments: 0 }),
);

const tiles = computed(() => [
    { key: "shoot" as const, label: t("lead.tile.date"), href: `${base.value}/shootings` },
    { key: "quote" as const, label: t("lead.quote"), href: newQuote.value },
    { key: "task" as const, label: t("lead.tile.task"), href: `${base.value}/aufgaben` },
    { key: "note" as const, label: t("lead.tile.note"), href: `${base.value}/notizen` },
]);

const weekHint = (shoot: App.Crm.Data.ShootData) => {
    if (!shoot.isPrimary || !shoot.date) return null;
    const check = classifyDateConflicts(shoot.date, props.conflicts);
    if (check.blocking.length) {
        return { warn: true, text: `${t("lead.conflicts")}: ${check.blocking.map((c) => c.label ?? c.projectName).join(", ")}` };
    }
    if (check.competing.length) {
        return { warn: true, text: `${t("lead.competingConflicts")}: ${check.competing.map((c) => c.label ?? c.projectName).join(", ")}` };
    }

    return { warn: false, text: props.week.length ? t("lead.weekCount", props.week.length) : t("lead.weekClear") };
};
</script>

<template>
    <AdminLayout active="anfragen">
        <ProjectShell ref="shell" :header="header" :active="tab" :people="false" :hide-book="Boolean(props.booking)">
            <template #left>
                <LeadQueue :groups="queue" @update:rows="reachable = $event" />
            </template>

            <template #title>
                <div class="flex flex-wrap items-center gap-2">
                    <h1 class="m-0 text-heading font-semibold text-foreground max-[640px]:text-title">
                        {{ detailHeadline }}
                    </h1>
                    <Chip v-if="waitingForReply && !lead.outcomeLabel" tone="warn">
                        {{ $t("lead.group.unbeantwortet") }}
                    </Chip>
                </div>
            </template>

            <template #actions>
                <Button
                    v-if="header.canClose && !lead.outcomeLabel"
                    variant="secondary"
                    type="button"
                    @click="declining = true"
                >
                    {{ $t("lead.decline") }}
                </Button>
            </template>

            <template #rail><div /></template>

            <template v-if="!lead.outcomeLabel && phaseItems.length" #menu>
                <DropdownMenuItem v-for="option in phaseItems" :key="option.value" @select="move(option.value)">
                    {{ $t("project.switchTo", { stage: option.label }) }}
                </DropdownMenuItem>
            </template>

            <BookDialog
                v-if="header.openQuotes.length || quoteDialog"
                v-model:open="quoteDialog"
                :quotes="header.openQuotes"
                :url="`/anfragen/${lead.id}/stufe`"
                :data="{ stage: 'booked' }"
                :opener="() => shell?.menuButton()"
            />

            <AlertDialog v-model:open="removeOpen">
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>{{ $t("contacts.removeConfirm", { name: removing?.name }) }}</AlertDialogTitle>
                        <AlertDialogDescription>{{ $t("contacts.shareAddressesEnd") }}</AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogAction tone="destructive" @click="removeContact(removing!.id)">{{ $t("common.remove") }}</AlertDialogAction>
                        <AlertDialogCancel>{{ $t("common.cancel") }}</AlertDialogCancel>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>

            <AlertDialog v-model:open="declining">
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>{{ $t("board.closeTitle") }}</AlertDialogTitle>
                    </AlertDialogHeader>
                    <AlertDialogBody>
                        <Field v-slot="{ id }" :label="$t('board.outcome')">
                            <Select v-model="declineForm.outcome">
                                <SelectTrigger :id="id"><SelectValue /></SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="declined">{{ $t("board.outcomeDeclined") }}</SelectItem>
                                    <SelectItem value="lost">{{ $t("board.outcomeLost") }}</SelectItem>
                                    <SelectItem value="closed">{{ $t("board.outcomeClosed") }}</SelectItem>
                                </SelectContent>
                            </Select>
                        </Field>
                        <Field v-slot="{ id }" :label="$t('board.closeReason')" :error="declineForm.errors.reason">
                            <Input :id="id" v-model="declineForm.reason" type="text" />
                        </Field>
                    </AlertDialogBody>
                    <AlertDialogFooter>
                        <AlertDialogAction :disabled="declineForm.processing" @click.prevent="submitDecline">
                            {{ $t("lead.decline") }}
                        </AlertDialogAction>
                        <AlertDialogCancel>{{ $t("common.cancel") }}</AlertDialogCancel>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>

            <AlertDialog v-model:open="booking">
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

            <template v-if="tab === 'overview'">
                <BookingWorkspace
                    v-if="props.booking"
                    class="mb-6"
                    :lead-id="lead.id"
                    :lead-name="lead.name"
                    :can-book="header.canBook"
                    :can-manage-settings="canManageSettings"
                    :booking="props.booking"
                />

                <InquiryReplyWorkspace
                    :lead="{ ...lead, waitingDays }"
                    :primary-date="primary?.date ?? header.primaryDate"
                    :primary-venue="primary?.venue ?? null"
                    :primary-contact="primaryContact"
                    :conflicts="conflicts"
                    :week="week"
                    :mail-templates="mailTemplates"
                    :reply-token="replyToken"
                    :partial-reply="partialReply"
                    :reply-blocker="replyBlocker"
                    :reply-partial-pending="replyPartialPending"
                    :latest-message-id="replyLatestMessageId !== undefined ? replyLatestMessageId : latestMessageId"
                    :can-manage-messages="header.canManageMessages"
                    :can-manage-quotes="header.canManageQuotes"
                    :can-manage-shoots="header.canManageShoots"
                    @edit-inquiry="textEditing = true"
                />

                <Panel v-if="textEditing && header.canManageShoots" class="mt-6" :title="$t('lead.theirMessage')">
                    <Composer
                        v-model="anfrage.inquiry_text"
                        :placeholder="$t('leads.inquiryText')"
                        :label="$t('leads.inquiryText')"
                        :send-label="$t('common.save')"
                        :busy="anfrage.processing"
                        :allow-empty="true"
                        @send="saveAnfrage"
                    />
                    <p v-if="anfrage.errors.inquiry_text" class="mt-2 mb-0 text-small text-destructive">{{ anfrage.errors.inquiry_text }}</p>
                    <div class="mt-2">
                        <Button variant="ghost" size="sm" type="button" @click="textEditing = false">
                            {{ $t("common.cancel") }}
                        </Button>
                    </div>
                </Panel>

                <MetricBand v-if="hasBand" class="mt-8" :metrics="metrics" :columns="bandMetrics(metrics).length" />

                <EmptyTiles v-if="bare" class="mt-4" :tiles="tiles" />

                <div class="mt-6 grid grid-cols-[minmax(0,1fr)_minmax(0,1fr)] items-start gap-4 max-[900px]:grid-cols-1">
                    <div class="flex flex-col gap-4">
                        <Panel :title="$t('project.lead')">
                            <div class="grid grid-cols-2 gap-4 max-[640px]:grid-cols-1">
                                <Field v-slot="{ id }" dense :label="$t('leads.type')" :error="details.errors.type">
                                    <Select
                                        v-model="details.type"
                                        :disabled="!header.canManageShoots"
                                        @update:model-value="saveDetail('type')"
                                    >
                                        <SelectTrigger :id="id"><SelectValue /></SelectTrigger>
                                        <SelectContent>
                                            <SelectItem v-for="option in types" :key="option.value" :value="option.value">{{ option.label }}</SelectItem>
                                        </SelectContent>
                                    </Select>
                                    <Input
                                        v-if="details.type === 'other'"
                                        v-model="details.type_other"
                                        class="mt-2"
                                        type="text"
                                        list="type-presets"
                                        :disabled="!header.canManageShoots"
                                        @change="saveDetail('type')"
                                    />
                                    <datalist id="type-presets">
                                        <option v-for="value in presets.type" :key="value" :value="value" />
                                    </datalist>
                                </Field>

                                <Field v-slot="{ id }" dense :label="$t('leads.source')" :error="details.errors.source">
                                    <Select
                                        v-model="details.source"
                                        :disabled="!header.canManageShoots"
                                        @update:model-value="saveDetail('source')"
                                    >
                                        <SelectTrigger :id="id"><SelectValue placeholder="—" /></SelectTrigger>
                                        <SelectContent>
                                            <SelectItem v-for="option in sources" :key="option.value" :value="option.value">{{ option.label }}</SelectItem>
                                        </SelectContent>
                                    </Select>
                                    <Input
                                        v-if="details.source === 'other'"
                                        v-model="details.source_other"
                                        class="mt-2"
                                        type="text"
                                        list="source-presets"
                                        :disabled="!header.canManageShoots"
                                        @change="saveDetail('source')"
                                    />
                                    <datalist id="source-presets">
                                        <option v-for="value in presets.source" :key="value" :value="value" />
                                    </datalist>
                                </Field>
                            </div>
                        </Panel>

                        <Panel v-if="!bare" id="aufgaben" :title="$t('lead.tasks')">
                            <template v-if="header.canManageTasks" #action>
                                <Button class="ml-auto" variant="secondary" type="button" @click="addingTask = !addingTask">
                                    {{ $t("lead.taskTitle") }}
                                </Button>
                            </template>

                            <form
                                v-if="addingTask"
                                class="mb-4 flex flex-col rounded-md border border-rule focus-within:border-ring"
                                @submit.prevent="addTask"
                            >
                                <Input
                                    v-model="task.title"
                                    class="border-0 bg-transparent px-4 text-small"
                                    type="text"
                                    :placeholder="$t('lead.taskTitle')"
                                    :aria-label="$t('lead.taskTitle')"
                                    required
                                />
                                <div class="flex items-center gap-4 px-3 pb-2">
                                    <DatePicker v-model="task.due_on" class="w-[150px] [&_input]:border-0 [&_input]:bg-transparent [&_input]:px-0" />
                                    <Select v-model="task.audience">
                                        <SelectTrigger class="w-[110px] border-0 bg-transparent px-0 text-ink-2"><SelectValue /></SelectTrigger>
                                        <SelectContent>
                                            <SelectItem value="internal">{{ $t("lead.audienceInternal") }}</SelectItem>
                                            <SelectItem value="client">{{ $t("lead.audienceClient") }}</SelectItem>
                                        </SelectContent>
                                    </Select>
                                    <Button class="ml-auto" variant="default" type="submit" :disabled="task.processing">
                                        {{ $t("lead.addTask") }}
                                    </Button>
                                </div>
                            </form>

                            <ChoiceGroup
                                class="mb-2 w-fit"
                                :model-value="showDone ? 'done' : 'open'"
                                :options="[
                                    { value: 'open', label: $t('project.tasksOpen', { count: open.length }) },
                                    { value: 'done', label: $t('project.tasksDone', { count: done.length }) },
                                ]"
                                @update:model-value="showDone = $event === 'done'"
                            />

                            <CappedList v-slot="{ item: row }" :items="taskRows" :limit="3" :more-href="`${base}/aufgaben`">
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
                                        :aria-label="$t('dashboard.markTaskDone', { title: row.title })"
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

                        <Panel v-if="!bare" :title="$t('lead.dates')" :count="shoots.length > 3 ? shoots.length : null">
                            <template v-if="header.canManageShoots" #action>
                                <div class="ml-auto flex items-center gap-2">
                                    <Button
                                        v-if="shoots.length && !termineEditing"
                                        class="px-4"
                                        variant="ghost"
                                        type="button"
                                        @click="termineEditing = true"
                                    >{{ $t("lead.edit") }}</Button>
                                    <Button variant="secondary" type="button" @click="addShoot">
                                        {{ $t("lead.dateAdd") }}
                                    </Button>
                                </div>
                            </template>

                            <template v-if="termineEditing">
                                <div v-for="(shoot, index) in termine.shoots" :key="shoot.id" class="flex items-start gap-2">
                                    <div class="min-w-0 flex-1">
                                        <ShootFields :shoot="shoot" />
                                    </div>
                                    <Button v-if="index > 0" variant="ghost" class="mt-4 text-small" type="button" @click="removeShoot(shoot.id)">
                                        {{ $t("common.remove") }}
                                    </Button>
                                </div>
                                <div class="mt-4 flex gap-2">
                                    <Button variant="default" type="button" :disabled="termine.processing" @click="saveTermine">{{ $t("common.save") }}</Button>
                                    <Button variant="outline" type="button" @click="termine.reset(); termineEditing = false">{{ $t("common.cancel") }}</Button>
                                </div>
                            </template>
                            <CappedList v-else v-slot="{ item: shoot }" :items="shoots" :limit="3" :more-href="`${base}/shootings`">
                                <div class="grid grid-cols-[140px_minmax(0,1fr)] gap-4 py-3 border-t border-rule first:border-t-0 max-[640px]:grid-cols-1 max-[640px]:gap-1">
                                    <div>
                                        <b class="font-semibold">{{ day(shoot.date) }}</b>
                                        <div class="text-small text-ink-2">{{ shoot.statusLabel }}</div>
                                    </div>
                                    <div>
                                        <div>{{ shoot.label ?? shoot.kind }}</div>
                                        <div v-if="shoot.venue" class="text-small text-ink-2">{{ shoot.venue }}</div>
                                        <div
                                            v-if="weekHint(shoot)"
                                            class="text-small"
                                            :class="weekHint(shoot)?.warn ? 'text-due' : 'text-ok'"
                                        >{{ weekHint(shoot)?.text }}</div>
                                    </div>
                                </div>
                            </CappedList>
                        </Panel>

                        <ProjectChain v-if="chain.length" :title="$t('project.chain')" :rows="chain" />
                    </div>

                    <div class="flex flex-col gap-4">
                        <Panel id="kunde" :title="$t('contacts.title')">
                            <template v-if="header.canManageShoots && !kontakteEditing" #action>
                                <Button class="ml-auto px-4" variant="ghost" type="button" @click="editKontakte">
                                    {{ $t("lead.edit") }}
                                </Button>
                            </template>

                            <template v-if="kontakteEditing">
                                <datalist id="rollen">
                                    <option v-for="value in ROLE_SUGGESTIONS" :key="value" :value="value" />
                                </datalist>

                                <div
                                    v-for="(person, index) in kontakte.people"
                                    :key="person.id"
                                    class="grid grid-cols-2 items-start gap-2 py-2 border-t border-rule first:border-t-0 max-[640px]:grid-cols-1"
                                >
                                    <Field v-slot="{ id }" dense :label="$t('leads.name')" :error="kontakte.errors[`people.${index}.name`]">
                                        <Input :id="id" v-model="person.name" type="text" />
                                    </Field>
                                    <Field v-slot="{ id }" dense :label="$t('leads.role')" :error="kontakte.errors[`people.${index}.role`]">
                                        <Input :id="id" v-model="person.role" type="text" list="rollen" />
                                    </Field>
                                    <Field v-slot="{ id }" dense wide :label="$t('leads.email')" :error="kontakte.errors[`people.${index}.email`]">
                                        <Input :id="id" v-model="person.email" type="email" inputmode="email" />
                                    </Field>
                                    <Field v-slot="{ id }" dense :label="$t('leads.phone')" :error="kontakte.errors[`people.${index}.phone`]">
                                        <Input :id="id" v-model="person.phone" type="tel" inputmode="tel" />
                                    </Field>
                                    <Button v-if="index > 0" variant="ghost" class="self-end justify-self-start text-small" type="button" @click="askRemoveContact(person)">
                                        {{ $t("common.remove") }}
                                    </Button>
                                </div>
                                <p v-if="kontakte.errors.people" role="alert" class="text-small text-destructive">{{ kontakte.errors.people }}</p>

                                <div v-if="adding" class="mt-4 flex flex-col gap-2 pt-3 border-t border-rule">
                                    <ContactTypeahead :model-value="picked" @update:model-value="pick" @create-new="(term) => { pick(null); newContact.name = term }" />
                                    <p v-if="newContact.errors.contact_id" role="alert" class="text-small text-destructive">{{ newContact.errors.contact_id }}</p>

                                    <div v-if="newContact.name && !picked" class="grid grid-cols-2 items-start gap-2 max-[640px]:grid-cols-1">
                                        <Field v-slot="{ id }" dense wide :label="$t('leads.name')" :error="newContact.errors.name">
                                            <Input :id="id" v-model="newContact.name" type="text" />
                                        </Field>
                                        <Field v-slot="{ id }" dense wide :label="$t('leads.email')" :error="newContact.errors.email">
                                            <Input :id="id" v-model="newContact.email" type="email" />
                                        </Field>
                                        <Field v-slot="{ id }" dense :label="$t('leads.phone')" :error="newContact.errors.phone">
                                            <Input :id="id" v-model="newContact.phone" type="tel" />
                                        </Field>
                                    </div>

                                    <div class="flex items-end gap-2">
                                        <Field v-slot="{ id }" dense class="w-[148px] flex-none" :label="$t('leads.role')" :error="newContact.errors.role">
                                            <Input :id="id" v-model="newContact.role" type="text" list="rollen" />
                                        </Field>
                                        <Button
                                            variant="secondary"
                                            type="button"
                                            :disabled="(!newContact.contact_id && !newContact.name) || saving"
                                            @click="addContact"
                                        >
                                            {{ $t("lead.contactAdd") }}
                                        </Button>
                                    </div>
                                </div>

                                <Button v-else class="mt-4" variant="outline" type="button" @click="adding = true">
                                    {{ $t("lead.contactAdd") }}
                                </Button>

                                <div class="mt-4 flex gap-2">
                                    <Button variant="default" type="button" :disabled="saving" @click="saveKontakte">{{ $t("common.save") }}</Button>
                                    <Button variant="outline" type="button" @click="cancelKontakte">{{ $t("common.cancel") }}</Button>
                                </div>
                            </template>

                            <template v-else>
                                <div
                                    v-for="person in people"
                                    :key="person.id"
                                    class="flex min-h-12 flex-wrap items-center gap-x-2 gap-y-1 py-2 border-t border-rule first:border-t-0"
                                >
                                    <Link class="min-w-[200px] flex-1 font-semibold text-foreground no-underline hover:underline" :href="`/kontakte/${person.id}`">
                                        {{ person.name }}
                                    </Link>
                                    <span class="rounded-full bg-sunk px-2 py-1 text-small">{{ roleLabel(person.role) }}</span>
                                    <span v-if="person.email || person.phone" class="basis-full text-small">
                                        <a v-if="person.email" class="text-ring no-underline hover:underline" :href="`mailto:${person.email}`">{{ person.email }}</a>
                                        <template v-if="person.email && person.phone"> · </template>
                                        <a v-if="person.phone" class="text-ring no-underline hover:underline" :href="`tel:${person.phone.replace(/ /g, '')}`">{{ person.phone }}</a>
                                    </span>
                                    <Button v-else variant="secondary" class="ml-auto" as-child>
                                        <Link :href="`/kontakte/${person.id}`">{{ $t("project.contactDetails") }}</Link>
                                    </Button>
                                    <Button
                                        v-if="canChoosePrimary && !person.erased"
                                        variant="secondary"
                                        type="button"
                                        @click="router.post(`/auftraege/${header.id}/hauptkontakt`, { contact: person.id }, { preserveScroll: true })"
                                    >{{ $t("project.setPrimaryContact") }}</Button>
                                </div>
                            </template>
                        </Panel>

                        <Panel v-if="!bare" :title="$t('lead.notes')" :count="notes.length > 3 ? notes.length : null">
                            <NoteThread
                                compact
                                :entries="notes"
                                :action="`${base}/notizen`"
                                :limit="3"
                                :more-href="`${base}/notizen`"
                                :can-manage="header.canManageNotes"
                            />
                        </Panel>

                        <Panel v-if="events.length" :title="$t('project.history')" :count="events.length > 5 ? events.length : null">
                            <CappedList v-slot="{ item: entry, index }" :items="events" :limit="5" :more-href="`${base}/verlauf`">
                                <div class="py-2" :class="index === 0 && 'text-foreground'">
                                    <Link v-if="entry.href" :href="entry.href" class="block font-semibold text-ring no-underline hover:underline">{{ entry.count > 1 ? $t("project.historyCount", { body: entry.body, count: entry.count }) : entry.body }}</Link>
                                    <b v-else class="block font-semibold">{{ entry.count > 1 ? $t("project.historyCount", { body: entry.body, count: entry.count }) : entry.body }}</b>
                                    <span class="text-small text-ink-2">
                                        {{ [entry.at ? day(entry.at) : null, byline(entry.author)].filter(Boolean).join(" · ") }}
                                    </span>
                                </div>
                            </CappedList>
                        </Panel>
                    </div>
                </div>
            </template>

            <QuoteList
                v-else-if="tab === 'quotes'"
                :project-id="lead.projectId"
                :can-manage-quotes="header.canManageQuotes"
                :quotes="quotes"
                :payments="payments"
            />

            <LeadRail
                v-else-if="tab === 'info'"
                :type-label="lead.typeLabel"
                :source-label="lead.sourceLabel"
                :dated="header.primaryDate !== null"
                :week="week"
                :conflicts="conflicts"
                :thread="thread"
            />

            <Card v-else :title="$t('project.messages')">
                <MessageThread
                    :project-id="lead.projectId"
                    :thread="conversation"
                    :can-manage="header.canManageMessages"
                    :inquiry="inquiry"
                />
            </Card>
        </ProjectShell>
    </AdminLayout>
</template>
