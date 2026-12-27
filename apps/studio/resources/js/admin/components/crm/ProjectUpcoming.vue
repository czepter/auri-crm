<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Link } from '@inertiajs/vue3'
import Panel from '@/admin/components/crm/Panel.vue'
import InstallmentInvoiceDialog from '@/admin/components/payments/InstallmentInvoiceDialog.vue'
import { dayMonth, dayWithWeekday } from '@/admin/lib/dates'
import { formatEurosRounded } from '@/lib/money'
import { Button } from '@/ui/button'

const props = defineProps<{ items: App.Crm.Data.UpcomingData[]; header?: App.Crm.Screens.CaseHeaderData }>()

const { t } = useI18n()
const all = ref(false)
const shown = computed(() => (all.value ? props.items : props.items.slice(0, 3)))

const ACTION = {
    invoiceOverdue: 'toInvoice',
    invoiceUnsent: 'toInvoice',
    quoteExpiring: 'toQuote',
    task: 'toTask',
    shoot: 'toShoot',
} as const

const rate = (item: App.Crm.Data.UpcomingData) => props.header?.paymentPlan?.installments.find((row) => row.id === item.installment)

function text(item: App.Crm.Data.UpcomingData) {
    if (item.kind === 'invoiceMissing') {
        return t('project.upcoming.invoiceMissing', { date: dayMonth(item.date), amount: formatEurosRounded(item.amount ?? 0) })
    }

    const kind = item.kind as keyof typeof ACTION
    const title = item.title ?? t(kind === 'quoteExpiring' ? 'lead.quote' : 'project.upcoming.invoice')

    if (kind === 'invoiceOverdue') {
        return t('project.upcoming.invoiceOverdue', { title, amount: formatEurosRounded(item.amount ?? 0), count: item.days }, item.days)
    }
    if (kind === 'task') {
        return item.overdue
            ? t('project.upcoming.taskOverdue', { title, count: item.days }, item.days)
            : t('project.upcoming.taskToday', { title })
    }

    return t(`project.upcoming.${kind}`, {
        title,
        date: kind === 'shoot' ? dayWithWeekday(item.date) : dayMonth(item.date),
    })
}
</script>

<template>
    <Panel :title="$t('project.upcoming.heading')">
        <ul v-if="items.length" class="m-0 list-none p-0">
            <li
                v-for="item in shown"
                :key="item.key"
                class="flex min-h-12 items-center gap-4 border-t border-rule py-2 first:border-t-0 max-[640px]:flex-wrap max-[640px]:gap-2"
            >
                <span class="min-w-0 flex-1 break-words max-[640px]:basis-full">{{ text(item) }}</span>
                <InstallmentInvoiceDialog v-if="rate(item)" :installment="rate(item)!" :project-id="header!.id" :people="header!.people">
                    <Button variant="secondary" type="button" class="max-[640px]:min-h-11">{{ $t('payments.issueInvoice') }}</Button>
                </InstallmentInvoiceDialog>
                <Button v-else-if="item.href" variant="secondary" as-child class="max-[640px]:min-h-11">
                    <Link :href="item.href">{{ $t(`project.upcoming.${ACTION[item.kind as keyof typeof ACTION]}`) }}</Link>
                </Button>
            </li>
        </ul>
        <p v-else class="m-0 text-ink-2">{{ $t('project.upcoming.empty') }}</p>
        <Button
            v-if="items.length > 3 && !all"
            variant="ghost"
            type="button"
            class="max-[640px]:min-h-11"
            @click="all = true"
        >
            {{ $t('project.upcoming.more', { count: items.length - 3 }) }}
        </Button>
    </Panel>
</template>
