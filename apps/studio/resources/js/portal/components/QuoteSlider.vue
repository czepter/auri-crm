<script setup lang="ts">
/*
 * Q-13: das Angebot zum Auswählen. Mit Stundensatz als Regler, ohne Satz nur
 * die Bausteine. Hat der Kunde nichts zu wählen, rendert Quotes/Show.vue seine
 * Tabelle.
 *
 * Das Raster über dem Regler zeigt Menge, nicht Inhalt: alle 24 Kacheln
 * stehen immer im DOM und blenden zurück, statt entfernt zu werden. Das
 * Wachsen ist eine Blende und kein Umbau.
 */
import { computed, ref, useId } from 'vue'
import { useForm, usePage } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import { formatEuros, formatPercent } from '@/lib/money'
import { applyDiscount, payable, quoteDiscount } from '@/lib/quoteTotals'
import PortalChip from '@/portal/components/PortalChip.vue'
import PortalField from '@/portal/components/PortalField.vue'
import ValueFlash from '@/portal/components/ValueFlash.vue'
import { dayDate, daysUntil, shortDate } from '@/portal/lib/dates'
import { splitStages } from '@/portal/lib/paymentStages'
import { Button } from '@/ui/button'
import { Checkbox } from '@/ui/checkbox'
import { Input } from '@/ui/input'
import { Label } from '@/ui/label'

type Item = App.Quotes.Data.QuoteItemData
type Quote = App.Quotes.Data.QuoteData

const props = defineProps<{
  project: { id: string; name: string }
  quote: Quote
  canAccept: boolean
  // QuoteShareController's own accept/image routes, for a quote opened
  // through its share link rather than a portal session. Both default to
  // the session routes every logged-in contact uses.
  acceptUrl?: string
  imageUrlBase?: string
  // Für die Vorschau im Editor, deren Zeilenbilder unter Admin-Routen liegen.
  imageSrc?: (itemId: string) => string
  expired: boolean
  acceptedAt: string | null
}>()

const expiring = computed(() => {
  if (props.expired || props.acceptedAt || !props.quote.validUntil) return null
  const days = daysUntil(props.quote.validUntil)

  return days >= 0 && days <= 7 ? days : null
})

const timed = computed(() => props.quote.hourlyRate !== null)

const showcaseCount = computed(() => props.quote.showcaseCount)
const imageBase = computed(() => props.imageUrlBase ?? `/projekte/${props.project.id}/angebot`)
const imageUrl = (itemId: string) => props.imageSrc?.(itemId) ?? `${imageBase.value}/bild/${itemId}`

const { t } = useI18n()

const TILES = 24
const IMAGES_PER_TILE = 20

const hours = ref(props.quote.hours ?? props.quote.minHours ?? 0)
const chosen = ref(new Set(props.quote.items.filter((i) => i.selectable && i.selected).map((i) => i.id)))

const attached = computed(() => usePage().props.portalQuoteLegal as { agb?: string; widerruf?: string } | undefined)
const agbUrl = computed(() => attached.value?.agb ?? null)
const widerrufUrl = computed(() => attached.value?.widerruf ?? null)

const form = useForm({ terms: false, signature: '' })
const rejection = computed(() => {
  const errors = form.errors as Record<string, string>
  return errors.quote ?? errors.hours ?? errors.terms
})

const accepted = computed(() => props.quote.status === 'accepted')
const images = computed(() => hours.value * (props.quote.imagesPerHour ?? 0))
const litTiles = computed(() => Math.min(TILES, Math.ceil(images.value / IMAGES_PER_TILE)))

const blocks = computed(() => props.quote.items.filter((item) => item.selectable))
const withImages = computed(() => blocks.value.some((item) => item.hasImage))
const fixed = computed(() => props.quote.items.filter((item) => !item.isIncluded && !item.selectable))
const covered = computed(() => props.quote.items.filter((item) => !item.selectable))
const charged = computed(() => [...fixed.value, ...blocks.value.filter((item) => chosen.value.has(item.id))])

// Mit timeAmount sind die Preise schon rabattiert: es gilt der gespeicherte Betrag, nicht die Summe gerundeter Zeilen.
const folded = computed(() => props.quote.timeAmount != null)
const subtotal = computed(() =>
  folded.value ? props.quote.net : hours.value * (props.quote.hourlyRate ?? 0) + charged.value.reduce((sum, item) => sum + item.netTotal, 0)
)
const total = computed(() => applyDiscount(subtotal.value, quoteDiscount(props.quote.discountType, props.quote.discountValue)))
const vat = computed(() =>
  folded.value
    ? { lines: props.quote.vatLines, gross: total.value + props.quote.vatLines.reduce((sum, line) => sum + line.vat, 0) }
    : payable(charged.value, total.value, props.quote)
)
const gross = computed(() => vat.value.gross)
const vatIncluded = computed(() =>
  vat.value.lines.length === 1 ? t('quotes.vatIncluded', { rate: formatPercent(vat.value.lines[0].rate) }) : vat.value.lines.length ? t('quotes.vatIncludedRates') : null
)
const hidden = computed(() => props.quote.discountHidden && total.value < subtotal.value)

// Verborgen steckt der Rabatt anteilig in jedem Preis, den der Kunde liest.
function price(amount: number) {
  return hidden.value && subtotal.value > 0 ? Math.round((amount * total.value) / subtotal.value) : amount
}

const stages = computed(() =>
  splitStages(
    gross.value,
    props.quote.paymentStages.map((stage) => ({ label: stage.label, percent: stage.percent, minimum: stage.minimum }))
  )
)

const timeDetail = computed(() =>
  [
    props.quote.timeDescription,
    t('quotes.hoursCount', hours.value),
    props.quote.imagesPerHour ? t('quotes.approxImages', { count: images.value }) : null,
  ]
    .filter(Boolean)
    .join(' · ')
)

// Die Aufstellung sagt, was zur Zeit und zur Auswahl gehört; die festen
// Positionen stehen auf jeder Breite links.
const breakdown = computed(() => {
  const rows: { label: string; amount: number | null; lead: boolean }[] = [
    ...(timed.value ? [{ label: props.quote.timeTitle ?? t('quotes.hoursCount', hours.value), amount: price(props.quote.timeAmount ?? hours.value * (props.quote.hourlyRate ?? 0)), lead: true }] : []),
    ...(timed.value && props.quote.timeTitle ? [{ label: timeDetail.value, amount: null, lead: false }] : []),
    ...(!timed.value || props.quote.timeTitle ? [] : [{ label: t('quotes.editedImages', { count: images.value }), amount: null, lead: false }]),
    ...blocks.value.filter((item) => chosen.value.has(item.id)).map((item) => ({ label: item.title, amount: price(item.netTotal), lead: false })),
  ]

  if (!hidden.value && total.value < subtotal.value) {
    rows.push({ label: t('quotes.discount'), amount: total.value - subtotal.value, lead: false })
  }

  return rows
})

// Die festen Positionen stehen links, nicht in der Aufstellung; Netto ist daher ein eigener Block.
const taxRows = computed(() =>
  vat.value.lines.length
    ? [{ label: t('quotes.net'), amount: total.value }, ...vat.value.lines.map((line) => ({ label: t('quotes.vat', { rate: formatPercent(line.rate) }), amount: line.vat }))]
    : []
)

const attempted = ref(false)
const signatureRow = ref<HTMLElement>()
const termsRow = ref<HTMLElement>()
const signatureErrorId = useId()
const termsErrorId = useId()
const signatureMissing = computed(() => !form.signature.trim())
const termsMissing = computed(() => (agbUrl.value !== null || widerrufUrl.value !== null) && !form.terms)
const signatureError = computed(() => (attempted.value && signatureMissing.value ? t('portal.quoteSignatureMissing') : form.errors.signature))
const termsError = computed(() => (attempted.value && termsMissing.value ? t('portal.quoteTermsMissing') : null))

// Die Leiste weicht PortalTabbar aus, und die steht nur mit portalNav — der geteilte Link hat keine.
const tabbar = computed(() => !!usePage().props.portalNav)

function toggle(item: Item) {
  if (accepted.value) return

  const next = new Set(chosen.value)
  next.has(item.id) ? next.delete(item.id) : next.add(item.id)
  chosen.value = next
}

function tileImage(index: number) {
  return showcaseCount.value === 0 ? null : `${imageBase.value}/schaufenster/${index % showcaseCount.value}`
}

function accept() {
  attempted.value = true
  const open = signatureMissing.value
    ? signatureRow.value?.querySelector('input')
    : termsMissing.value
      ? termsRow.value?.querySelector<HTMLElement>('[role="checkbox"]')
      : null
  if (open) {
    // Mittig, sonst liegt das Feld unter der klebenden Leiste.
    open.scrollIntoView({ block: 'center' })
    open.focus({ preventScroll: true })

    return
  }

  form
    .transform((data) => ({ ...data, hours: timed.value ? hours.value : null, items: [...chosen.value] }))
    .post(props.acceptUrl ?? `/projekte/${props.project.id}/angebot/annehmen`, { preserveScroll: true })
}
</script>

<template>
  <div class="mt-12 flex items-start gap-12 max-lg:flex-col max-lg:gap-0">
    <div class="min-w-0 flex-1 max-lg:w-full">
      <div v-if="timed" class="flex items-baseline gap-2 lg:hidden">
        <span class="text-display   tabular-nums">{{ hours }}</span>
        <span class="text-body  text-muted-foreground">{{ $t('quotes.hours') }}</span>
        <span class="ml-auto text-body  font-semibold text-[var(--accent)] tabular-nums">
          <ValueFlash :value="images">{{ $t('quotes.imageCount', { count: images }) }}</ValueFlash>
        </span>
      </div>

      <input
        v-if="timed"
        v-model.number="hours"
        class="h-11 w-full accent-[var(--accent)]"
        :class="accepted && 'pointer-events-none opacity-45'"
        type="range"
        :min="quote.minHours ?? 0"
        :max="quote.maxHours ?? 0"
        step="1"
        :disabled="accepted"
        :aria-label="$t('quotes.hours')"
      />

      <div v-if="timed" class="flex justify-between text-small  text-muted-foreground tabular-nums" :class="accepted && 'opacity-45'">
        <span>{{ $t('quotes.hoursShort', { count: quote.minHours ?? 0 }) }}</span>
        <span>{{ $t('quotes.hoursShort', { count: quote.maxHours ?? 0 }) }}</span>
      </div>

      <!-- Alle 24 bleiben stehen und blenden zurück: das Wachsen ist eine
           Blende, kein Umbau. Ohne Schaufensterbilder entfällt das Raster. -->
      <div
        v-if="timed && showcaseCount > 0"
        class="mt-4 grid grid-cols-8 content-start gap-1 lg:grid-cols-12"
      >
        <img
          v-for="index in TILES"
          :key="index"
          class="aspect-square w-full rounded-[4px] object-cover transition-[opacity,transform] duration-[280ms] ease-[cubic-bezier(.22,.61,.36,1)]"
          :class="index <= litTiles ? 'opacity-100 scale-100' : 'opacity-10 scale-[.86]'"
          :src="tileImage(index - 1)!"
          alt=""
          loading="lazy"
        />
      </div>

      <div v-if="timed" class="mt-2 flex items-baseline justify-between gap-4">
        <span class="text-small  text-muted-foreground">
          {{ $t('quotes.perHour', { amount: formatEuros(price(quote.hourlyRate ?? 0)) }) }}
        </span>
        <span class="hidden text-body  font-semibold text-[var(--accent)] tabular-nums lg:inline">
          <ValueFlash :value="images">{{ $t('quotes.imageCount', { count: images }) }}</ValueFlash>
        </span>
      </div>

      <div v-if="covered.length" data-testid="covered" :class="timed && 'mt-8'">
        <h2 class="text-body font-semibold">{{ $t('quotes.covered') }}</h2>
        <div class="mt-2 grid">
          <div v-for="item in covered" :key="item.id" class="flex min-h-11 min-w-0 items-center gap-4 border-b border-border py-2">
            <span class="min-w-0 flex-1 break-words hyphens-auto">
              <span class="block text-body">{{ item.title }}</span>
              <span v-if="item.outcome" class="block text-small text-muted-foreground">{{ item.outcome }}</span>
            </span>
            <span class="text-small font-semibold whitespace-nowrap tabular-nums">
              <template v-if="item.isIncluded">{{ $t('quotes.includedPrice') }}</template>
              <ValueFlash v-else :value="price(item.netTotal)">{{ formatEuros(price(item.netTotal)) }}</ValueFlash>
            </span>
          </div>
        </div>
      </div>

      <div v-if="blocks.length" :class="timed || covered.length ? 'mt-8' : ''">
        <h2 class="text-body font-semibold">{{ $t('quotes.addOns') }}</h2>
        <div class="mt-2 grid" :class="[withImages && 'gap-2 sm:grid-cols-2', accepted && 'pointer-events-none']">
          <label
            v-for="item in blocks"
            :key="item.id"
            class="flex min-w-0 cursor-pointer"
            :class="[
              accepted && !chosen.has(item.id) && 'opacity-45',
              withImages
                ? [
                    'flex-col overflow-hidden rounded-[14px] bg-background',
                    chosen.has(item.id) ? 'outline outline-[1.5px] outline-action' : 'outline outline-1 outline-border',
                  ]
                : 'min-h-11 items-center gap-4 border-b border-border py-2',
            ]"
          >
            <img
              v-if="item.hasImage"
              class="block h-[104px] w-full object-cover"
              :class="chosen.has(item.id) ? '' : 'grayscale'"
              :src="imageUrl(item.id)"
              alt=""
              loading="lazy"
            />
            <span class="flex min-w-0 flex-1 gap-4" :class="withImages ? 'items-start p-4' : 'items-center'">
              <Checkbox
                class="size-6 border-muted-foreground focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-action data-[state=checked]:border-action data-[state=checked]:bg-action disabled:opacity-100"
                :model-value="chosen.has(item.id)"
                :disabled="accepted"
                @update:model-value="toggle(item)"
              />
              <span class="flex min-w-0 flex-1 self-stretch" :class="withImages ? 'flex-col' : 'items-center gap-4'">
                <span class="min-w-0 flex-1 break-words hyphens-auto">
                  <span class="block text-body" :class="withImages && 'font-semibold'">{{ item.title }}</span>
                  <span v-if="item.outcome" class="block text-small text-muted-foreground">{{ item.outcome }}</span>
                </span>
                <span class="text-small font-semibold whitespace-nowrap tabular-nums" :class="withImages && 'pt-2'">
                  + <ValueFlash :value="price(item.netTotal)">{{ formatEuros(price(item.netTotal)) }}</ValueFlash>
                </span>
              </span>
            </span>
          </label>
        </div>
      </div>
    </div>

    <!-- Desktop: klebendes Rail. Handy: im Fluss, Betrag und Zusage kleben darunter. -->
    <aside
      class="w-[340px] flex-none lg:sticky lg:top-8 lg:rounded-[24px] lg:border lg:border-border lg:p-8 max-lg:mt-8 max-lg:w-auto max-lg:self-stretch"
    >
      <div class="flex flex-wrap items-center gap-x-2 gap-y-2">
        <div class="text-display tabular-nums max-lg:hidden">
          <ValueFlash :value="gross">{{ formatEuros(gross) }}</ValueFlash>
        </div>
        <PortalChip v-if="expiring !== null" tone="warn">{{ $t('portal.validDays', expiring) }}</PortalChip>
      </div>
      <p v-if="vatIncluded" class="text-small text-muted-foreground max-lg:hidden">{{ vatIncluded }}</p>

      <div v-if="breakdown.length" class="mt-6 border-t border-border pt-4">
        <div
          v-for="row in breakdown"
          :key="row.lead ? 'lead' : row.label"
          class="flex justify-between gap-4 py-1 text-small"
          :class="row.lead ? 'font-semibold' : 'text-muted-foreground'"
        >
          <span class="min-w-0 break-words hyphens-auto">{{ row.label }}</span>
          <span class="whitespace-nowrap tabular-nums">
            <ValueFlash v-if="row.amount !== null" :value="row.amount">{{ formatEuros(row.amount) }}</ValueFlash>
            <template v-else>{{ $t('quotes.includedPrice') }}</template>
          </span>
        </div>
      </div>

      <div v-if="taxRows.length" class="mt-4 border-t border-border pt-4">
        <div v-for="row in taxRows" :key="row.label" class="flex justify-between gap-4 py-1 text-small text-muted-foreground">
          <span>{{ row.label }}</span>
          <span class="whitespace-nowrap tabular-nums"><ValueFlash :value="row.amount">{{ formatEuros(row.amount) }}</ValueFlash></span>
        </div>
      </div>

      <p v-if="quote.vatMode === 'small_business' && quote.vatNote" class="mt-4 text-small text-muted-foreground">{{ quote.vatNote }}</p>

      <!-- Die erste Stufe trägt Farbe, solange das Angebot offen ist. Nach
           der Annahme ist sie geplant: fällig wird sie erst mit der Rechnung
           (AURIC-94). -->
      <div v-if="stages.length" class="mt-4 flex gap-4 lg:mt-6 lg:border-t lg:border-border lg:pt-4">
        <div v-for="(stage, index) in stages" :key="index" class="min-w-0 flex-1">
          <div
            class="break-words hyphens-auto text-small  font-semibold  uppercase"
            :class="index === 0 && !accepted ? 'text-[var(--accent)]' : 'text-muted-foreground'"
          >{{ stage.label }}</div>
          <div
            class="mt-2 text-body  font-semibold tabular-nums lg:text-title lg:"
            :class="index === 0 && !accepted ? 'text-[var(--accent)]' : ''"
          ><ValueFlash :value="stage.amount">{{ formatEuros(stage.amount) }}</ValueFlash></div>
        </div>
      </div>

      <div
        v-if="accepted"
        class="mt-4 flex w-full items-center gap-2 rounded-[14px] bg-ok-bg px-4 py-4 text-body  font-semibold text-ok"
      >
        <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M4 12.5l5 5L20 6.5" /></svg>
        {{ $t('portal.quoteAccepted', { date: acceptedAt ? shortDate(acceptedAt) : '' }) }}
      </div>
      <template v-else>
        <p v-if="expired" class="mt-4 text-small text-destructive">{{ $t('portal.quoteExpired') }}</p>
        <p v-if="rejection" class="mt-4 text-small text-destructive">{{ rejection }}</p>

        <p v-if="!canAccept && !expired" class="mt-4 text-body text-muted-foreground">{{ $t('portal.quoteAwaiting') }}</p>
        <template v-else-if="canAccept">
          <div ref="signatureRow" class="mt-4 grid gap-2">
            <PortalField :label="$t('portal.signature')">
              <Input
                v-model="form.signature"
                type="text"
                required
                maxlength="255"
                autocomplete="name"
                :placeholder="$t('portal.signaturePlaceholder')"
                :aria-invalid="signatureError ? true : undefined"
                :aria-describedby="signatureError ? signatureErrorId : undefined"
              />
            </PortalField>
            <p v-if="signatureError" :id="signatureErrorId" class="text-small text-destructive">{{ signatureError }}</p>
          </div>

          <div v-if="agbUrl || widerrufUrl" ref="termsRow" class="mt-4 grid gap-2">
            <div
              class="flex items-start gap-2 text-small  [&_[data-slot=checkbox]]:mt-1 [&_[data-slot=checkbox]]:size-6 [&_[data-slot=checkbox]]:flex-none [&_[data-slot=checkbox][data-state=checked]]:border-action [&_[data-slot=checkbox][data-state=checked]]:bg-action"
            >
              <Checkbox
                id="slider-terms"
                v-model="form.terms"
                required
                :aria-invalid="termsError ? true : undefined"
                :aria-describedby="termsError ? termsErrorId : undefined"
              />
              <Label variant="inline" for="slider-terms">
                <a v-if="agbUrl" :href="agbUrl" target="_blank" rel="noopener" class="underline">{{ $t('portal.footerAgb') }}</a>
                <template v-if="agbUrl && widerrufUrl">{{ ` ${$t('portal.quoteTermsAnd')} ` }}</template>
                <a v-if="widerrufUrl" :href="widerrufUrl" target="_blank" rel="noopener" class="underline">{{ $t('portal.footerWiderruf') }}</a>
                {{ $t('portal.quoteTerms') }}
              </Label>
            </div>
            <p v-if="termsError" :id="termsErrorId" class="text-small text-destructive">{{ termsError }}</p>
          </div>

          <Button
            class="mt-4 w-full rounded-[var(--r-pill)] py-4 text-body font-semibold max-lg:hidden"
            variant="portal"
            type="button"
            :state="form.processing ? 'loading' : 'idle'"
            :disabled="form.processing"
            @click="accept"
          >
            {{ $t('portal.quoteAccept') }}
          </Button>
        </template>

        <p v-if="quote.validUntil" class="mt-4 text-small text-muted-foreground">
          {{ $t('quotes.validUntil') }} {{ dayDate(quote.validUntil) }}
        </p>
      </template>
    </aside>

    <div
      data-testid="accept-bar"
      class="sticky z-10 -mx-6 mt-8 flex items-center gap-4 self-stretch border-t border-border bg-background px-6 pt-4 lg:hidden"
      :class="tabbar ? 'bottom-[calc(56px+env(safe-area-inset-bottom))] pb-4 min-[761px]:bottom-0' : 'bottom-0 pb-[calc(16px+env(safe-area-inset-bottom))]'"
    >
      <div>
        <div class="text-heading tabular-nums">
          <ValueFlash :value="gross">{{ formatEuros(gross) }}</ValueFlash>
        </div>
        <p v-if="vatIncluded" class="text-small text-muted-foreground">{{ vatIncluded }}</p>
      </div>
      <Button
        v-if="!accepted && canAccept"
        class="flex-1 justify-center rounded-[var(--r-pill)] py-4 text-body font-semibold whitespace-nowrap"
        variant="portal"
        type="button"
        :state="form.processing ? 'loading' : 'idle'"
        :disabled="form.processing"
        @click="accept"
      >
        {{ $t('portal.quoteAcceptShort') }}
      </Button>
    </div>
  </div>
</template>
