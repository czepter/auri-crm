import { router } from '@inertiajs/vue3'
import { toast } from 'vue-sonner'
import { MAX_FILE_BYTES } from '@/admin/lib/legacyDocument'

/** Opens the file chooser and sends the pick as the original of an imported invoice, or to `url`. */
export function pickInvoiceFile(id: string, tooLarge: string, url = `/rechnungen/${id}/datei`) {
  const input = document.createElement('input')
  input.type = 'file'
  input.accept = 'application/pdf,image/jpeg,image/png'
  input.onchange = () => {
    const file = input.files?.[0]

    if (!file) return
    if (file.size > MAX_FILE_BYTES) return void toast.error(tooLarge)

    router.post(url, { file }, { forceFormData: true, preserveScroll: true, onError: (errors) => toast.error(errors.file ?? tooLarge) })
  }
  input.click()
}
