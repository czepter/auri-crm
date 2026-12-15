<script setup lang="ts">
import { ref } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import LegalTextFields from './LegalTextFields.vue'
import ProfileForm from './ProfileForm.vue'
import VatForm from './VatForm.vue'
import { Button } from '@/ui/button'
import { Dialog, DialogBody, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/ui/dialog'

const props = defineProps<{
  open: boolean
  settings: App.Settings.Data.StudioSettingsData
  portalSettings: App.Settings.Data.PortalSettingsData
  legalTemplates: { family: string; name: string; updatedAt: string | null }[]
  missing: string[]
}>()

const emit = defineEmits<{ done: []; cancel: [] }>()

// Drei Formulare, drei Anfragen: das Profil speichert zuerst, sein `saved`
// startet die Umsatzsteuer, deren `saved` die Widerrufsbelehrung, und erst
// deren Erfolg schliesst das Fenster. Nacheinander statt parallel, sonst
// entscheidet die Reihenfolge der Antworten, welcher Redirect gewinnt.
const profileRef = ref<InstanceType<typeof ProfileForm>>()
const vatRef = ref<InstanceType<typeof VatForm>>()

// Beim Öffnen festgehalten: nach dem ersten Speichern lädt die Seite neu,
// und die Zeile verschwände mitten in der Kette.
const asksWiderruf = props.missing.includes('widerruf')

const legalForm = useForm({
  portal_legal_widerruf_url: props.portalSettings.widerrufUrl ?? '',
  portal_legal_widerruf_family: props.portalSettings.legalFamilies.widerruf ?? '',
  portal_legal_widerruf_attach: props.portalSettings.widerrufAttach,
})

function saveLegal() {
  // Ohne Angabe gibt es nichts zu speichern; das Angebot darf auch ohne
  // Belehrung entstehen, das Fenster fragt beim nächsten Mal wieder.
  if (!asksWiderruf || (!legalForm.portal_legal_widerruf_url && !legalForm.portal_legal_widerruf_family)) return emit('done')

  legalForm
    .transform((data) => ({
      ...data,
      portal_legal_widerruf_url: data.portal_legal_widerruf_url || null,
      portal_legal_widerruf_family: data.portal_legal_widerruf_family || null,
    }))
    .patch('/einstellungen/impressum-agb', { preserveScroll: true, onSuccess: () => emit('done') })
}

const { t } = useI18n()
const REQUIRED = ['legal_name', 'representative', 'street', 'postcode', 'city'] as const

function submit() {
  const form = profileRef.value?.form
  if (!form) return

  form.clearErrors(...REQUIRED)
  const blank = REQUIRED.filter((field) => !String(form[field]).trim())
  blank.forEach((field) => form.setError(field, t('common.invalid.valueMissing')))
  if (blank.length === 0) profileRef.value?.submit()
}
</script>

<template>
  <Dialog :open="open" @update:open="(value) => value || emit('cancel')">
    <DialogContent hide-close class="max-w-[560px]">
      <DialogHeader>
        <span class="text-small  font-semibold text-muted-foreground">{{ $t('gates.beforeQuote') }}</span>
        <DialogTitle class="mt-4">{{ $t('gates.businessDataTitle') }}</DialogTitle>
        <DialogDescription>{{ $t('gates.businessDataHint') }}</DialogDescription>
      </DialogHeader>

      <DialogBody>
        <ProfileForm ref="profileRef" :settings="settings" :sections="['legal']" @saved="vatRef?.submit()" />
        <VatForm ref="vatRef" :settings="settings" @saved="saveLegal" />
        <LegalTextFields
          v-if="asksWiderruf"
          :form="legalForm"
          :families="portalSettings.legalFamilies"
          :legal-templates="legalTemplates"
          :texts="['widerruf']"
        />
      </DialogBody>

      <DialogFooter class="justify-end">
        <Button variant="outline" type="button" @click="emit('cancel')">{{ $t('common.cancel') }}</Button>
        <Button class="ml-auto" type="button" :disabled="profileRef?.form.processing || vatRef?.form.processing || legalForm.processing" @click="submit">
          {{ $t('gates.saveAndContinue') }}
        </Button>
      </DialogFooter>
    </DialogContent>
  </Dialog>
</template>
