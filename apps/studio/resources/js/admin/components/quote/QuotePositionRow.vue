<script setup lang="ts">
import { computed, ref, useId } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import { Ellipsis } from 'lucide-vue-next'
import type { PricingMode, QuoteRow } from './quotePayload'
import { eurosToCents, formatEuros, isInvalidEuro } from '@/lib/money'
import { Button } from '@/ui/button'
import { Checkbox } from '@/ui/checkbox'
import { ChoiceGroup } from '@/ui/choice-group'
import { Dialog, DialogBody, DialogClose, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/ui/dialog'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/ui/dropdown-menu'
import { Input } from '@/ui/input'
import { InputGroup, InputGroupAddon, InputGroupInput } from '@/ui/input-group'
import { Label } from '@/ui/label'
import QuoteCard from './QuoteCard.vue'
import DiscountInput from './DiscountInput.vue'
import VatRateSelect from '@/admin/components/quote/VatRateSelect.vue'
import TaxCategorySelect from '@/admin/components/quote/TaxCategorySelect.vue'
import DragHandle from './DragHandle.vue'

const props = withDefaults(defineProps<{
  mode: PricingMode
  quoteId: string
  canManageCatalog: boolean
  row: QuoteRow
  amount: number
  vatMode: string
  pricesIncludeVat?: boolean
  invoice?: boolean
  importRates?: boolean
  unitPriceError?: string
  discountError?: string
}>(), {
  invoice: false,
  importRates: false,
  pricesIncludeVat: undefined,
  unitPriceError: undefined,
  discountError: undefined,
})

const { t } = useI18n()
const priceError = computed(() => (isInvalidEuro(props.row.unitPrice) ? t('common.invalid.amount') : props.unitPriceError))

const open = defineModel<boolean>('open', { required: true })

const emit = defineEmits<{ change: []; remove: []; moveUp: []; moveDown: []; dragStart: []; dragEnd: [] }>()

const portalStatus = computed(() => (props.row.selectable ? (props.row.selected ? 'preselected' : 'pickable') : 'included'))
const portalLabels: Record<string, string> = {
  included: 'quotes.portalIncluded',
  preselected: 'quotes.preselected',
  pickable: 'quotes.pickable',
}

function setPortalStatus(value: string) {
  props.row.selectable = value !== 'included'
  props.row.selected = value === 'preselected'
  emit('change')
}

const optionalId = useId()
const fieldId = useId()
const optional = computed(() => props.row.selectable && !props.row.selected)

function setOptional(value: boolean | 'indeterminate') {
  props.row.selectable = value === true
  props.row.selected = false
  emit('change')
}

const packageOpen = ref(false)
const packageForm = useForm({ name: '' })

function saveAsPackage() {
  const unitPrice = eurosToCents(props.row.unitPrice)

  if (unitPrice !== null && Number.isNaN(unitPrice)) {
    packageForm.setError('name', t('common.invalid.amount'))
    return
  }

  packageForm.clearErrors('name')

  packageForm
    .transform((data) => ({
      name: data.name,
      item: {
        title: props.row.title,
        description: props.row.description || null,
        quantity: props.row.quantity,
        unit_price: unitPrice,
        tax_category: props.row.taxCategory,
        selectable: props.row.selectable,
        selected: props.row.selected,
        outcome: props.row.outcome || null,
      },
    }))
    .post(`/angebote/${props.quoteId}/positionen/als-paket`, {
      preserveScroll: true,
      preserveState: true,
      onSuccess: () => {
        packageOpen.value = false
        packageForm.reset()
      },
    })
}
</script>

<template>
  <QuoteCard v-model:open="open" flat :title="row.title || $t('quotes.itemTitle')">
    <template #handle>
      <DragHandle @drag-start="emit('dragStart')" @drag-end="emit('dragEnd')" @move-up="emit('moveUp')" @move-down="emit('moveDown')" />
    </template>

    <template #summary>
      <span
        v-if="mode === 'choice'"
        class="rounded-[10px] px-2 py-1 text-small  font-semibold"
        :class="portalStatus === 'included' ? 'bg-sunk-2 text-ink-2' : 'bg-[var(--accent-bg)] text-[var(--accent)]'"
      >{{ $t(portalLabels[portalStatus]) }}</span>
      <span
        v-else-if="optional"
        class="rounded-[10px] bg-sunk-2 px-2 py-1 text-small  font-semibold text-ink-2"
      >{{ $t('quotes.optional') }}</span>
      <span class="tabular-nums">{{ formatEuros(amount) }}</span>
    </template>

    <div class="flex flex-col gap-4">
      <div class="flex min-w-0 flex-col gap-2">
        <Label :for="`title-${fieldId}`">{{ $t('quotes.itemTitle') }}</Label>
        <Input :id="`title-${fieldId}`" v-model="row.title" type="text" @blur="emit('change')" />
      </div>

      <div class="flex min-w-0 flex-col gap-2">
        <Label :for="`description-${fieldId}`">{{ $t('quotes.itemDescription') }}</Label>
        <Input :id="`description-${fieldId}`" v-model="row.description" type="text" @blur="emit('change')" />
      </div>

      <div class="grid grid-cols-3 gap-4">
        <div class="flex min-w-0 flex-col gap-2">
          <Label :for="`quantity-${fieldId}`">{{ $t('quotes.itemQuantity') }}</Label>
          <!-- #480: a rate picked into an invoice bills its own gross; quantity, price and discount are not the author's to change. -->
          <Input :id="`quantity-${fieldId}`" v-model.number="row.quantity" class="tabular-nums" type="number" min="1" :disabled="!!row.installmentId" @blur="emit('change')" />
        </div>
        <div class="flex min-w-0 flex-col gap-2">
          <Label :for="`price-${fieldId}`">{{ $t(pricesIncludeVat === undefined ? 'quotes.itemPrice' : pricesIncludeVat ? 'quotes.itemPriceGross' : 'quotes.itemPriceNet') }}</Label>
          <InputGroup>
            <InputGroupInput :id="`price-${fieldId}`"
              v-model="row.unitPrice"
              class="tabular-nums"
              type="text"
              inputmode="decimal"
              :placeholder="invoice ? undefined : $t('quotes.itemPriceHint')"
              :disabled="!!row.installmentId"
              :aria-invalid="!!priceError || undefined"
              @blur="emit('change')"
            />
            <InputGroupAddon align="inline-end">€</InputGroupAddon>
          </InputGroup>
          <p v-if="priceError" role="alert" class="m-0 text-small text-destructive">{{ priceError }}</p>
        </div>
        <div class="flex min-w-0 flex-col gap-2">
          <Label>{{ $t('quotes.discount') }}</Label>
          <DiscountInput v-model="row.discount" :disabled="!!row.installmentId" :error="discountError" @change="emit('change')" />
        </div>
      </div>

      <div v-if="vatMode === 'standard'" class="flex min-w-0 max-w-[200px] flex-col gap-2">
        <Label :for="`tax-${fieldId}`">{{ $t('quotes.itemTaxCategory') }}</Label>
        <VatRateSelect
          :id="`tax-${fieldId}`"
          v-if="importRates"
          :model-value="row.vatRate ?? null"
          :placeholder="$t('invoiceImport.rowRate')"
          @update:model-value="(value) => { row.vatRate = value; emit('change') }"
        />
        <TaxCategorySelect
          v-else
          :id="`tax-${fieldId}`"
          v-model="row.taxCategory"
          @update:model-value="emit('change')"
        />
      </div>

      <ChoiceGroup
        v-if="mode === 'choice'"
        :label="$t('quotes.inPortal')"
        :model-value="portalStatus"
        :options="Object.entries(portalLabels).map(([value, label]) => ({ value, label: $t(label) }))"
        class="self-start"
        @update:model-value="setPortalStatus"
      />

      <div v-else-if="!invoice" class="flex items-center gap-2">
        <Checkbox :id="optionalId" :model-value="optional" @update:model-value="setOptional" />
        <Label variant="inline" :for="optionalId">{{ $t('quotes.optional') }}</Label>
      </div>

      <div class="flex items-center justify-between pt-1">
        <div class="flex items-center gap-1">
          <Button
            variant="ghost"
            type="button"
            class="rounded-[6px] px-2 text-destructive hover:bg-late-bg hover:text-destructive"
            @click="emit('remove')"
          >
            {{ $t('common.remove') }}
          </Button>

          <DropdownMenu v-if="canManageCatalog">
            <DropdownMenuTrigger as-child>
              <Button variant="ghost" size="icon" type="button" class="hover:bg-sunk-2" :aria-label="$t('project.more')">
                <Ellipsis />
              </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="start">
              <DropdownMenuItem @select="packageOpen = true">{{ $t('quotes.saveAsPackage') }}</DropdownMenuItem>
            </DropdownMenuContent>
          </DropdownMenu>
        </div>
        <span class="text-body font-semibold tabular-nums">{{ formatEuros(amount) }}</span>
      </div>
    </div>
  </QuoteCard>

  <Dialog v-model:open="packageOpen">
    <DialogContent class="max-w-[420px]">
      <DialogHeader>
        <DialogTitle>{{ $t('quotes.saveAsPackage') }}</DialogTitle>
      </DialogHeader>

      <DialogBody>
        <form :id="`item-package-${quoteId}`" class="flex flex-col gap-2" @submit.prevent="saveAsPackage">
          <Label :for="`item-package-name-${quoteId}`">{{ $t('quotes.packageName') }}</Label>
          <Input :id="`item-package-name-${quoteId}`" v-model="packageForm.name" type="text" required />
          <p v-if="packageForm.errors.name" class="text-small text-destructive">{{ packageForm.errors.name }}</p>
        </form>
      </DialogBody>

      <DialogFooter>
        <Button class="ml-auto" type="submit" :form="`item-package-${quoteId}`" :disabled="packageForm.processing">{{ $t('common.save') }}</Button>
        <DialogClose as-child>
          <Button variant="ghost" type="button">{{ $t('common.cancel') }}</Button>
        </DialogClose>
      </DialogFooter>
    </DialogContent>
  </Dialog>
</template>
