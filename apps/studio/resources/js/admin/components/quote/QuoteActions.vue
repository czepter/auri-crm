<script setup lang="ts">
import { computed, ref } from 'vue'
import { router, useForm, usePage } from '@inertiajs/vue3'
import { toast } from 'vue-sonner'
import { useI18n } from 'vue-i18n'
import { ChevronDown, EllipsisVertical } from 'lucide-vue-next'
import { Button } from '@/ui/button'
import { copyText } from '@/ui/copy-button'
import { Input } from '@/ui/input'
import { Label } from '@/ui/label'
import { Dialog, DialogBody, DialogClose, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/ui/dialog'
import { HoldToConfirm } from '@/ui/hold-to-confirm'
import { AlertDialog, AlertDialogAction, AlertDialogCancel, AlertDialogContent, AlertDialogFooter, AlertDialogHeader, AlertDialogTitle } from '@/ui/alert-dialog'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/ui/dropdown-menu'

const props = withDefaults(defineProps<{
  projectId: string
  quote: App.Quotes.Data.QuoteData
  canManageQuotes: boolean
  primary?: boolean
  duplicateFirst?: boolean
  /** Resolves false while something typed is not stored; nothing leaves then. */
  beforeSend?: () => Promise<boolean> | undefined
}>(), { primary: true, duplicateFirst: false })

const { t } = useI18n()
const page = usePage()

const packageForm = useForm({ name: '' })

function saveAsPackage() {
  packageForm.post(`/angebote/${props.quote.id}/als-paket`, {
    preserveScroll: true,
    onSuccess: () => packageForm.reset(),
  })
}

function addendum() {
  router.post(`/auftraege/${props.projectId}/angebote`, { addendum_to: props.quote.id }, { preserveScroll: true })
}

function send() {
  router.visit(`/angebote/${props.quote.id}/senden`)
}

// Die Ablehnung kommt als errors.quote, ohne Feld, an dem sie stehen könnte.
const onError = (errors: Record<string, string>) => toast.error(errors.quote)

async function stored() {
  return (await props.beforeSend?.()) !== false
}

async function markSent() {
  if (!(await stored())) return

  router.post(`/angebote/${props.quote.id}/versendet`, {}, { preserveScroll: true, onError })
}

function markAccepted() {
  router.post(`/angebote/${props.quote.id}/angenommen`, {}, { preserveScroll: true, onError })
}

function duplicate() {
  router.post(`/angebote/${props.quote.id}/duplizieren`, {})
}

const deleting = ref(false)
const packaging = ref(false)

function destroy() {
  router.delete(`/angebote/${props.quote.id}`)
}

async function copyLink() {
  if (await copyText(props.quote.portalUrl!)) toast.success(t('quotes.copied'))
  else toast.error(t('quotes.copyLinkFailed'))
}

type ActionKey = 'download' | 'copy_link' | 'send_by_mail'

// send_by_mail only while there is still something to send — gone the
// moment a quote reads sent, same gate the draft-only dropdown item had.
const available = computed<ActionKey[]>(() => {
  const keys: ActionKey[] = ['download', 'copy_link']

  if (props.canManageQuotes && props.quote.status === 'draft') {
    keys.push('send_by_mail')
  }

  return keys
})

// Merkt sich auf dem Nutzer (chooseLastAction), nicht im Cookie — überlebt
// Zweitgerät und Neuinstallation, wie lead_view. Passt der Merker nicht mehr
// zum Status (z. B. "senden" an einem bereits versendeten Angebot), fällt
// die Wahl auf send_by_mail zurück, solange es das noch gibt, sonst auf
// download.
const primaryKey = computed<ActionKey>(() => {
  const last = page.props.auth.user?.lastQuoteAction as ActionKey | null

  if (last && available.value.includes(last)) {
    return last
  }

  return available.value.includes('send_by_mail') ? 'send_by_mail' : 'download'
})

const dropdownKeys = computed(() => available.value.filter((key) => key !== primaryKey.value))

const labels: Record<ActionKey, string> = {
  download: t('quotes.download'),
  copy_link: t('quotes.copyLink'),
  send_by_mail: t('quotes.sendByMail'),
}

function remember(key: ActionKey) {
  router.post('/angebote/letzte-aktion', { action: key }, { preserveScroll: true, preserveState: true, only: [] })
}

async function run(key: ActionKey) {
  if (key === 'send_by_mail' && !(await stored())) return

  remember(key)

  if (key === 'copy_link') copyLink()
  else if (key === 'send_by_mail') send()
  // 'download' navigates through its own href — nothing left to run.
}
</script>

<template>
  <!-- .stop: in einer Card liegen die Knöpfe in der Kopfzeile, die selbst umschaltet. -->
  <div class="ml-auto flex flex-wrap items-center justify-end gap-2 max-[640px]:flex-nowrap">
    <Button v-if="canManageQuotes && quote.status === 'accepted'" type="button" variant="outline" class="max-[640px]:hidden" @click.stop="addendum">
      {{ $t('quotes.addendum') }}
    </Button>

    <Button v-if="canManageQuotes" variant="outline" type="button" class="max-[640px]:hidden" @click.stop="packaging = true">{{ $t('quotes.saveAsPackage') }}</Button>

    <Dialog v-if="canManageQuotes" v-model:open="packaging">

      <DialogContent class="max-w-[420px]">
        <DialogHeader>
          <DialogTitle>{{ $t('quotes.saveAsPackage') }}</DialogTitle>
        </DialogHeader>

        <DialogBody>
          <form :id="`as-package-${quote.id}`" class="flex flex-col gap-2" @submit.prevent="saveAsPackage">
            <Label :for="`package-name-${quote.id}`">{{ $t('quotes.packageName') }}</Label>
            <Input :id="`package-name-${quote.id}`" v-model="packageForm.name" type="text" required />
            <p v-if="packageForm.errors.name" class="text-small text-destructive">{{ packageForm.errors.name }}</p>
          </form>
        </DialogBody>

        <DialogFooter>
          <Button class="ml-auto" type="submit" :form="`as-package-${quote.id}`" :disabled="packageForm.processing">
            {{ $t('common.save') }}
          </Button>
          <DialogClose as-child>
            <Button variant="ghost" type="button">{{ $t('common.cancel') }}</Button>
          </DialogClose>
        </DialogFooter>
      </DialogContent>
    </Dialog>

    <Button v-if="canManageQuotes && duplicateFirst" type="button" @click.stop="duplicate">{{ $t('quotes.duplicate') }}</Button>

    <!-- Der Splitbutton: die zuletzt genutzte der drei Aktionen vorn, die
         übrigen — plus "Versendet" im Entwurf — im Menü dahinter. -->
    <div class="flex" role="group">
      <Button
        v-if="primaryKey === 'download'"
        as="a"
        :variant="primary ? 'default' : 'outline'"
        class="relative rounded-r-none focus-visible:z-10"
        :class="!primary && 'hover:z-10'"
        :href="`/angebote/${quote.id}/pdf`"
        target="_blank"
        @click.stop="remember('download')"
      >{{ labels.download }}</Button>
      <Button
        v-else
        type="button"
        :variant="primary ? 'default' : 'outline'"
        class="relative rounded-r-none focus-visible:z-10"
        :class="!primary && 'hover:z-10'"
        @click.stop="run(primaryKey)"
      >{{ labels[primaryKey] }}</Button>

      <DropdownMenu>
        <DropdownMenuTrigger as-child>
          <Button
            type="button"
            :variant="primary ? 'default' : 'outline'"
            size="icon"
            class="relative h-auto rounded-l-none focus-visible:z-10"
            :class="primary ? 'border-l border-white/20' : '-ml-px hover:z-10'"
            :aria-label="$t(primaryKey === 'download' ? 'quotes.moreDownloads' : 'quotes.moreActions')"
            :title="$t(primaryKey === 'download' ? 'quotes.moreDownloads' : 'quotes.moreActions')"
            @click.stop
          >
            <ChevronDown class="size-3.5" />
          </Button>
        </DropdownMenuTrigger>
        <DropdownMenuContent align="end">
          <DropdownMenuItem v-if="dropdownKeys.includes('download')" as-child>
            <a :href="`/angebote/${quote.id}/pdf`" target="_blank" @click="remember('download')">{{ labels.download }}</a>
          </DropdownMenuItem>
          <DropdownMenuItem v-if="dropdownKeys.includes('copy_link')" @select="run('copy_link')">
            {{ labels.copy_link }}
          </DropdownMenuItem>
          <DropdownMenuItem v-if="dropdownKeys.includes('send_by_mail')" @select="run('send_by_mail')">
            {{ labels.send_by_mail }}
          </DropdownMenuItem>
          <DropdownMenuItem v-if="canManageQuotes && quote.status === 'draft'" @select="markSent">
            {{ $t('quotes.markSent') }}
          </DropdownMenuItem>
        </DropdownMenuContent>
      </DropdownMenu>
    </div>

    <DropdownMenu v-if="canManageQuotes">
      <DropdownMenuTrigger as-child>
        <Button variant="ghost" size="icon" type="button" class="hover:bg-sunk-2" :aria-label="$t('project.more')" :title="$t('project.more')" @click.stop>
          <EllipsisVertical />
        </Button>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="end">
        <DropdownMenuItem v-if="quote.status === 'accepted'" class="min-[641px]:hidden" @select="addendum">{{ $t('quotes.addendum') }}</DropdownMenuItem>
        <DropdownMenuItem class="min-[641px]:hidden" @select="packaging = true">{{ $t('quotes.saveAsPackage') }}</DropdownMenuItem>
        <DropdownMenuItem v-if="quote.status === 'sent'" @select="markAccepted">{{ $t('quotes.markAccepted') }}</DropdownMenuItem>
        <DropdownMenuItem v-if="!duplicateFirst" @select="duplicate">{{ $t('quotes.duplicate') }}</DropdownMenuItem>
        <DropdownMenuItem v-if="quote.status === 'draft'" class="text-destructive" @select="deleting = true">
          {{ $t('quotes.deleteMenu') }}
        </DropdownMenuItem>
      </DropdownMenuContent>
    </DropdownMenu>

    <AlertDialog v-model:open="deleting">
      <AlertDialogContent>
        <AlertDialogHeader>
          <AlertDialogTitle>{{ $t('quotes.deleteTitle') }}</AlertDialogTitle>
        </AlertDialogHeader>
        <AlertDialogFooter>
          <HoldToConfirm tone="destructive" @confirm="deleting = false; destroy()">{{ $t('common.delete') }}</HoldToConfirm>
          <AlertDialogCancel>{{ $t('common.cancel') }}</AlertDialogCancel>
        </AlertDialogFooter>
      </AlertDialogContent>
    </AlertDialog>
  </div>
</template>
