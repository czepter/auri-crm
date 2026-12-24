import { computed, ref, useId, type Ref } from 'vue'
import { useI18n } from 'vue-i18n'

type AcceptForm = { signature: string; terms: boolean; errors: { signature?: string } }

export function useAcceptChecks(form: AcceptForm, termsRequired: Ref<boolean>) {
  const { t } = useI18n()
  const attempted = ref(false)
  const signatureRow = ref<HTMLElement>()
  const termsRow = ref<HTMLElement>()
  const signatureErrorId = useId()
  const termsErrorId = useId()
  const signatureMissing = computed(() => !form.signature.trim())
  const termsMissing = computed(() => termsRequired.value && !form.terms)
  const signatureError = computed(() => (attempted.value && signatureMissing.value ? t('portal.quoteSignatureMissing') : form.errors.signature))
  const termsError = computed(() => (attempted.value && termsMissing.value ? t('portal.quoteTermsMissing') : null))

  function focusMissing() {
    attempted.value = true
    const open = signatureMissing.value
      ? signatureRow.value?.querySelector('input')
      : termsMissing.value
        ? termsRow.value?.querySelector<HTMLElement>('[role="checkbox"]')
        : null
    if (!open) return false

    // Mittig, sonst liegt das Feld unter der klebenden Leiste.
    open.scrollIntoView({ block: 'center' })
    open.focus({ preventScroll: true })

    return true
  }

  return { signatureRow, termsRow, signatureErrorId, termsErrorId, signatureError, termsError, focusMissing }
}
