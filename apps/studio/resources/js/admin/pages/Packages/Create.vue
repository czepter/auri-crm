<script setup lang="ts">
import { useForm } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import type { PackageItemRow } from '@/admin/lib/packageItem'
import AdminLayout from '@/admin/layouts/AdminLayout.vue'
import FormShell from '@/ui/page/FormShell.vue'
import PackageItemsEditor from '@/admin/components/quote/PackageItemsEditor.vue'
import PackagePriceSummary from '@/admin/components/quote/PackagePriceSummary.vue'
import { eurosToCents } from '@/lib/money'
import { Button } from '@/ui/button'
import { Input } from '@/ui/input'
import { Field } from '@/ui/field'
import { Label } from '@/ui/label'

const props = defineProps<{ catalogItems: App.Catalog.Data.CatalogItemData[]; pricesIncludeVat?: boolean }>()
const { t } = useI18n()

const form = useForm({
  name: '',
  description: '',
  items: [] as PackageItemRow[],
})

function submit() {
  form.clearErrors()
  let invalid = false

  const items = form.items.map((item, index) => {
    const unitPrice = eurosToCents(item.unitPrice)

    if (unitPrice !== null && Number.isNaN(unitPrice)) {
      form.setError(`items.${index}.unit_price` as never, t('common.invalid.amount'))
      invalid = true
    }

    return {
      title: item.title,
      description: item.description || null,
      quantity: item.quantity,
      unit_price: unitPrice,
      tax_category: item.taxCategory,
      selectable: item.selectable,
      selected: item.selected,
    }
  })

  if (invalid) return

  form
    .transform((data) => ({
      prices_include_vat: props.pricesIncludeVat,
      ...data,
      items,
    }))
    .post('/pakete')
}
</script>

<template>
  <AdminLayout active="pakete">
    <FormShell
      :title="$t('packages.createTitle')" wide
    >
      <form class="flex items-start gap-8 max-[900px]:flex-col max-[900px]:items-stretch" @submit.prevent="submit">
        <div class="max-w-[640px] min-w-0 flex-1">
          <Field id="name" class="mb-6" :label="$t('packages.name')" :error="form.errors.name">
            <Input id="name" v-model="form.name" type="text" required />
          </Field>
          <Field id="description" class="mb-6" :label="$t('packages.description')">
            <Input id="description" v-model="form.description" type="text" />
          </Field>

          <div class="mt-8 first-of-type:mt-6">
            <div class="mb-2 text-small  font-semibold text-faint">{{ $t('packages.items') }}</div>
            <PackageItemsEditor v-model="form.items" :prices-include-vat="pricesIncludeVat" :catalog-items="catalogItems" :errors="form.errors" />
          </div>

          <div class="mt-6 flex items-center gap-4">
            <Button type="submit" class="ml-0" :disabled="form.processing">{{ $t('common.save') }}</Button>
            <Button as="a" href="/pakete" variant="ghost">{{ $t('common.cancel') }}</Button>
          </div>
        </div>

        <div class="sticky top-7 w-[380px] flex-none max-[900px]:static max-[900px]:w-auto">
          <PackagePriceSummary :items="form.items" />
        </div>
      </form>
    </FormShell>
  </AdminLayout>
</template>
