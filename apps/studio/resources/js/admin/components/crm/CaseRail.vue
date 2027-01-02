<script setup lang="ts">
import { Link, router, useForm } from "@inertiajs/vue3"
import RailHistory from "@/admin/components/crm/RailHistory.vue"
import SettlePlanDialog from "@/admin/components/payments/SettlePlanDialog.vue"
import TickDateDialog from '@/admin/components/payments/TickDateDialog.vue'
import { isDatedTick, isUndatedTick } from '@/admin/lib/ticks'
import InstallmentInvoiceDialog from "@/admin/components/payments/InstallmentInvoiceDialog.vue"
import { dayWithWeekday as day, shortDate } from "@/admin/lib/dates"
import { roleLabel } from "@/admin/lib/roles"
import { centsToEuros, eurosToCents, formatEurosRounded } from "@/lib/money"
import RailItem from "@/ui/page/RailItem.vue"
import RailSection from "@/ui/page/RailSection.vue"
import { AlertDialog, AlertDialogAction, AlertDialogCancel, AlertDialogContent, AlertDialogDescription, AlertDialogFooter, AlertDialogHeader, AlertDialogTitle, AlertDialogTrigger } from "@/ui/alert-dialog"
import { Button } from "@/ui/button"
import { Input } from "@/ui/input"
import { DatePicker } from "@/ui/date-picker"
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/ui/select"
import { computed, ref } from "vue"
import { useI18n } from "vue-i18n"

const props = defineProps<{ header: App.Crm.Screens.CaseHeaderData }>()
const { t } = useI18n()

const recurring = useForm({ kind: "wedding_date", date: "" })

function addRecurring() {
    recurring.post(`/auftraege/${props.header.id}/jahrestage`, { preserveScroll: true, onSuccess: () => recurring.reset("date") })
}

const editing = ref(false)
const voucherRows = computed(() => {
    const v = props.header.voucher
    if (!v) return []
    return [
        { label: t("project.voucherCode"), value: v.code },
        { label: t("project.voucherValue"), value: v.value },
        ...(v.buyer ? [{ label: t("project.voucherBuyer"), value: v.buyer }] : []),
        ...(v.recipient ? [{ label: t("project.voucherRecipient"), value: v.recipient }] : []),
        { label: t("project.voucherIssued"), value: shortDate(v.issuedOn) },
        { label: t("project.voucherExpires"), value: shortDate(v.expiresOn) },
        ...(v.redeemedAt ? [{ label: t("project.voucherRedeemed"), value: shortDate(v.redeemedAt) }] : []),
    ]
})
const voucher = useForm({ code: "", euros: "", recipient_name: "", recipient_email: "", issued_on: "", expires_on: "" })

function editVoucher() {
    const v = props.header.voucher
    voucher.defaults({
        code: v?.code ?? "",
        euros: v ? centsToEuros(v.valueCents) : "",
        recipient_name: v?.recipient ?? "",
        recipient_email: v?.recipientEmail ?? "",
        issued_on: v?.issuedOn ?? "",
        expires_on: v?.expiresOn ?? "",
    })
    voucher.reset()
    voucher.clearErrors()
    editing.value = true
}

function saveVoucher() {
    const cents = eurosToCents(voucher.euros)

    if (cents === null || Number.isNaN(cents) || cents < 1) {
        voucher.setError("euros", t("common.invalid.amount"))
        return
    }

    voucher.clearErrors("euros")
    voucher
        .transform(({ euros: _euros, ...data }) => ({ ...data, value_cents: cents }))
        .submit(props.header.voucher ? "put" : "post", `/auftraege/${props.header.id}/gutschein`, { preserveScroll: true, onSuccess: () => { editing.value = false } })
}

const link = "block truncate text-small  text-ring no-underline hover:underline max-[1080px]:flex max-[1080px]:min-h-11 max-[1080px]:items-center"
</script>

<template>
    <RailSection v-if="header.people.length" :title="$t('lead.people')">
        <div v-for="person in header.people" :key="person.id" class="py-2 border-t border-rule first:border-t-0">
            <div class="flex items-center gap-2">
                <Link :href="`/kontakte/${person.id}`" class="min-w-0 truncate text-small  font-semibold ">
                    {{ person.name }}
                </Link>
                <span class="ml-auto flex-none rounded-[var(--r-sm)] bg-sunk-2 px-2 py-1 text-small  text-ink-2">
                    {{ roleLabel(person.role) }}
                </span>
            </div>
            <a v-if="person.phone" :class="[link, 'tabular-nums']" :href="`tel:${person.phone}`">{{ person.phone }}</a>
            <a v-if="person.email" :class="link" :href="`mailto:${person.email}`">{{ person.email }}</a>
        </div>
    </RailSection>

    <RailSection v-if="header.paymentPlan" :title="$t('dashboard.payments')">
        <div v-for="instalment in header.paymentPlan.installments" :key="instalment.id" class="py-1 text-small ">
            <div class="flex gap-2">
                <span :class="['min-w-0 flex-1 truncate', instalment.status === 'paid' || instalment.status === 'credited' ? 'text-ink-2' : '']">{{ instalment.label }}</span>
                <span class="tabular-nums" :class="instalment.status === 'paid' || instalment.status === 'credited' ? 'text-ink-2' : ''">{{ formatEurosRounded(Number(instalment.amount)) }}</span>
            </div>
            <div class="flex gap-2 text-ink-2">
                <span v-if="isUndatedTick(instalment)" class="text-destructive">{{ $t('payments.tickUndated') }}</span>
                <span v-else>{{ (instalment.status === 'paid' || instalment.status === 'credited') && instalment.paidOn ? day(instalment.paidOn) : day(instalment.dueOn) }}</span>
                <span v-if="instalment.status === 'paid' || instalment.status === 'credited'">{{ instalment.statusLabel }}</span>
                <span v-else-if="instalment.isLate" class="text-destructive">{{ $t('dashboard.overdue') }}</span>
                <Link v-if="instalment.invoiceId" :href="`/rechnungen/${instalment.invoiceId}`" class="ml-auto text-ring no-underline hover:underline">{{ instalment.invoiceNumber }}</Link>
                <InstallmentInvoiceDialog v-else-if="header.canManagePaymentPlan && instalment.status !== 'cancelled'" :installment="instalment" :project-id="header.id" :people="header.people" :accepted-quotes="header.paymentPlan.acceptedQuotes">
                    <button
                        type="button"
                        class="ml-auto cursor-pointer border-0 bg-transparent p-0 text-small text-ring hover:underline"
                    >{{ instalment.unclear ? $t('payments.assignQuote') : $t('payments.issueInvoice') }}</button>
                </InstallmentInvoiceDialog>
            </div>
            <div v-if="header.canManagePaymentPlan && instalment.invoiceId && instalment.unclear && instalment.status !== 'cancelled'" class="mt-2">
                <InstallmentInvoiceDialog :installment="instalment" :project-id="header.id" :people="header.people" :accepted-quotes="header.paymentPlan.acceptedQuotes">
                    <button
                        type="button"
                        class="cursor-pointer border-0 bg-transparent p-0 text-small text-ring hover:underline"
                    >{{ $t('payments.assignQuote') }}</button>
                </InstallmentInvoiceDialog>
            </div>
            <div v-if="header.canManagePaymentPlan && !instalment.invoiceId && instalment.undoable" class="mt-2">
                <button
                    type="button"
                    class="cursor-pointer border-0 bg-transparent p-0 text-small text-ring hover:underline"
                    @click="router.delete(`/raten/${instalment.id}/bezahlt`, { preserveScroll: true })"
                >{{ $t('common.undo') }}</button>
            </div>
            <div v-if="header.canManagePaymentPlan && (isUndatedTick(instalment) || isDatedTick(instalment))" class="mt-2">
                <TickDateDialog
                    :installment-id="instalment.id"
                    :current-date="instalment.paidOn"
                    :label="isDatedTick(instalment) ? $t('payments.tickDateEdit') : undefined"
                />
            </div>
        </div>

        <SettlePlanDialog
            v-if="header.canManagePaymentPlan && header.primaryShootCancelled && !header.paymentPlan.settledOn"
            class="mt-2"
            :plan="header.paymentPlan"
        />
    </RailSection>

    <RailSection v-if="header.galleries.length" :title="$t('contacts.galleries')">
        <RailItem
            v-for="gallery in header.galleries"
            :key="gallery.id"
            :title="gallery.title ?? '—'"
            :href="`/galerien/${gallery.id}`"
            :meta="gallery.expiresAt ? $t('contacts.expiresOn', { date: day(gallery.expiresAt) }) : null"
        />
    </RailSection>

    <RailSection v-if="header.isBooked && (header.recurringDates.length || header.canManageMessages)" :title="$t('project.recurringDates')">
        <div v-for="recurringDate in header.recurringDates" :key="recurringDate.id" class="flex gap-2 py-1 text-small">
            <span class="min-w-0 flex-1 truncate">{{ recurringDate.label }}</span>
            <span class="tabular-nums">{{ shortDate(recurringDate.date) }}</span>
            <AlertDialog v-if="header.canManageMessages">
                <AlertDialogTrigger as-child>
                    <button type="button" class="cursor-pointer border-0 bg-transparent p-0 text-small text-ring hover:underline">{{ $t('common.remove') }}</button>
                </AlertDialogTrigger>
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>{{ $t('project.recurringRemoveTitle', { label: recurringDate.label }) }}</AlertDialogTitle>
                        <AlertDialogDescription>{{ $t('project.recurringRemoveBody') }}</AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogAction tone="destructive" @click="router.delete(`/auftraege/${header.id}/jahrestage/${recurringDate.id}`, { preserveScroll: true })">{{ $t('common.remove') }}</AlertDialogAction>
                        <AlertDialogCancel>{{ $t('common.cancel') }}</AlertDialogCancel>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>
        </div>

        <form v-if="header.canManageMessages" class="mt-2 flex flex-col gap-2" @submit.prevent="addRecurring">
            <Select v-model="recurring.kind">
                <SelectTrigger :aria-label="$t('project.recurringKind')"><SelectValue /></SelectTrigger>
                <SelectContent>
                    <SelectItem value="wedding_date">{{ $t('project.recurringWedding') }}</SelectItem>
                    <SelectItem value="birth_date">{{ $t('project.recurringBirth') }}</SelectItem>
                </SelectContent>
            </Select>
            <label for="recurring-date" class="sr-only">{{ $t('project.recurringDate') }}</label>
            <DatePicker id="recurring-date" v-model="recurring.date" />
            <p v-if="recurring.errors.date" class="m-0 text-small text-destructive">{{ recurring.errors.date }}</p>
            <Button type="submit" variant="secondary" :disabled="!recurring.date || recurring.processing">{{ $t('project.recurringAdd') }}</Button>
        </form>
    </RailSection>

    <RailSection v-if="header.voucher || header.canManageMessages" :title="$t('project.voucher')">
        <form v-if="editing" class="flex flex-col gap-4" @submit.prevent="saveVoucher">
            <div class="flex flex-col gap-2">
                <label for="voucher-code" class="text-small">{{ $t('project.voucherCode') }}</label>
                <Input id="voucher-code" v-model="voucher.code" required />
            </div>
            <div class="flex flex-col gap-2">
                <label for="voucher-euros" class="text-small">{{ $t('project.voucherEuros') }}</label>
                <Input id="voucher-euros" v-model="voucher.euros" type="text" inputmode="decimal" required @update:model-value="voucher.clearErrors('euros')" />
            </div>
            <div class="flex flex-col gap-2">
                <label for="voucher-recipient" class="text-small">{{ $t('project.voucherRecipientName') }}</label>
                <Input id="voucher-recipient" v-model="voucher.recipient_name" required />
            </div>
            <div class="flex flex-col gap-2">
                <label for="voucher-email" class="text-small">{{ $t('project.voucherEmail') }}</label>
                <Input id="voucher-email" v-model="voucher.recipient_email" type="email" aria-describedby="voucher-recipient-hint" required />
                <p id="voucher-recipient-hint" class="m-0 text-small text-ink-2">{{ $t('project.voucherRecipientHint') }}</p>
            </div>
            <div class="flex flex-col gap-2">
                <label for="voucher-issued" class="text-small">{{ $t('project.voucherIssued') }}</label>
                <DatePicker id="voucher-issued" v-model="voucher.issued_on" />
            </div>
            <div class="flex flex-col gap-2">
                <label for="voucher-expires" class="text-small">{{ $t('project.voucherExpires') }}</label>
                <DatePicker id="voucher-expires" v-model="voucher.expires_on" />
            </div>
            <p v-for="error in voucher.errors" :key="error" class="m-0 text-small text-destructive">{{ error }}</p>
            <div class="flex gap-2">
                <Button type="submit" variant="secondary" :disabled="!voucher.issued_on || !voucher.expires_on || voucher.processing">{{ header.voucher ? $t('common.save') : $t('project.voucherIssue') }}</Button>
                <Button type="button" variant="ghost" @click="editing = false">{{ $t('common.cancel') }}</Button>
            </div>
        </form>

        <template v-else-if="header.voucher">
            <div v-for="row in voucherRows" :key="row.label" class="flex gap-2 py-1 text-small">
                <span class="min-w-0 flex-1 truncate text-ink-2">{{ row.label }}</span>
                <span class="tabular-nums">{{ row.value }}</span>
            </div>
            <div v-if="header.canManageMessages" class="mt-2 flex flex-wrap gap-2">
                <Button
                    v-if="!header.voucher.redeemedAt"
                    variant="secondary"
                    @click="router.post(`/auftraege/${header.id}/gutschein/eingeloest`, {}, { preserveScroll: true })"
                >{{ $t('project.voucherRedeem') }}</Button>
                <Button variant="ghost" @click="editVoucher">{{ $t('common.edit') }}</Button>
                <AlertDialog>
                    <AlertDialogTrigger as-child>
                        <Button variant="ghost">{{ $t('common.delete') }}</Button>
                    </AlertDialogTrigger>
                    <AlertDialogContent>
                        <AlertDialogHeader>
                            <AlertDialogTitle>{{ $t('project.voucherDeleteTitle', { code: header.voucher.code }) }}</AlertDialogTitle>
                            <AlertDialogDescription>{{ $t('project.voucherDeleteBody') }}</AlertDialogDescription>
                        </AlertDialogHeader>
                        <AlertDialogFooter>
                            <AlertDialogAction tone="destructive" @click="router.delete(`/auftraege/${header.id}/gutschein`, { preserveScroll: true })">{{ $t('common.delete') }}</AlertDialogAction>
                            <AlertDialogCancel>{{ $t('common.cancel') }}</AlertDialogCancel>
                        </AlertDialogFooter>
                    </AlertDialogContent>
                </AlertDialog>
            </div>
        </template>

        <Button v-else variant="secondary" @click="editVoucher">{{ $t('project.voucherIssue') }}</Button>
    </RailSection>

    <RailHistory :entries="header.history" />
</template>
