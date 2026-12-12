<script setup lang="ts">
import { ref } from 'vue'
import { router } from '@inertiajs/vue3'
import { EllipsisVertical } from 'lucide-vue-next'
import { toast } from 'vue-sonner'
import { useI18n } from 'vue-i18n'
import { Button } from '@/ui/button'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/ui/dropdown-menu'
import { deleteWithUndo } from '@/admin/lib/deferredDelete'
import { legacyDocumentUrl, MAX_FILE_BYTES } from '@/admin/lib/legacyDocument'

const props = defineProps<{ document: App.Documents.Data.LegacyDocumentData }>()

const { t } = useI18n()
const picker = ref<HTMLInputElement | null>(null)

function upload(event: Event) {
  const input = event.target as HTMLInputElement
  const file = input.files?.[0]
  input.value = ''

  if (!file) return

  if (file.size > MAX_FILE_BYTES) {
    toast.error(t('legacyDocuments.tooLarge'))
    return
  }

  router.post(legacyDocumentUrl(props.document.type, props.document.id, '/datei'), { file }, {
    forceFormData: true,
    preserveScroll: true,
    onError: (errors) => toast.error(errors.file),
  })
}

const remove = () => deleteWithUndo(legacyDocumentUrl(props.document.type, props.document.id), { deleted: t('common.deleted'), undo: t('common.undo'), failed: t('common.deleteFailed') })
</script>

<template>
  <DropdownMenu>
    <DropdownMenuTrigger as-child>
      <Button variant="ghost" size="icon" type="button" class="hover:bg-sunk-2" :aria-label="$t('project.more')" :title="$t('project.more')">
        <EllipsisVertical />
      </Button>
    </DropdownMenuTrigger>
    <DropdownMenuContent align="end">
      <DropdownMenuItem v-if="document.hasDocument" as-child>
        <a :href="legacyDocumentUrl(document.type, document.id, '/datei')">{{ $t('legacyDocuments.download') }}</a>
      </DropdownMenuItem>
      <DropdownMenuItem v-else @select="picker?.click()">{{ $t('legacyDocuments.upload') }}</DropdownMenuItem>
      <DropdownMenuItem class="text-destructive" @select="remove">{{ $t('common.delete') }}</DropdownMenuItem>
    </DropdownMenuContent>
  </DropdownMenu>
  <input ref="picker" type="file" class="hidden" accept=".pdf,.jpg,.jpeg,.png" @change="upload">
</template>
