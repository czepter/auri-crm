<script setup lang="ts">
import { ref, watch } from 'vue'
import { ChevronDown, Pencil } from 'lucide-vue-next'
import { Button } from '@/ui/button'

/*
 * Ein Teil eines Falls: Titel, was drinsteht, und die eine Aktion, die dazu
 * gehört. Die Zusammenfassung ist der Grund, warum eine Karte zu sein darf —
 * eine Anzahl beantwortet nicht, ob man sie öffnen muss.
 *
 * Der Bearbeiten-Zustand steht als Modell nach außen, nicht nur als Ereignis:
 * ob nach dem Sichern geschlossen wird, weiß der Aufrufer, weil nur er weiß,
 * ob sein Request durchging.
 */
const props = withDefaults(
    defineProps<{
        title: string
        summary?: string | null
        defaultOpen?: boolean
        editable?: boolean
        saving?: boolean
    }>(),
    { summary: null, defaultOpen: true, editable: false, saving: false },
)

const emit = defineEmits<{ edit: []; cancel: []; save: [] }>()

const editing = defineModel<boolean>('editing', { default: false })

const open = ref(props.defaultOpen)
const saveButton = ref<InstanceType<typeof Button>>()

// The browser drops focus from the save button while it is disabled.
watch(
    () => props.saving,
    (saving) => {
        if (!saving && editing.value && document.activeElement === document.body) saveButton.value?.$el.focus()
    },
    { flush: 'post' },
)

watch(editing, (on) => {
    if (on) open.value = true
})

function start() {
    editing.value = true
    open.value = true
    emit('edit')
}

function cancel() {
    if (props.saving) return
    editing.value = false
    emit('cancel')
}
</script>

<template>
    <section class="surface-card">
        <header
            class="flex h-[52px] cursor-pointer items-center gap-2 pr-4 pl-6 max-[640px]:h-auto max-[640px]:min-h-[52px] max-[640px]:flex-wrap max-[640px]:gap-y-2 max-[640px]:py-2 max-[640px]:pr-3 max-[640px]:pl-4"
            @click="open = !open"
        >
            <h2 class="m-0 text-body  font-semibold ">
                {{ title }}
            </h2>
            <slot name="meta" />
            <span v-if="summary && !open" class="min-w-0 truncate text-ink-2">{{ summary }}</span>

            <div class="ml-auto flex flex-none items-center gap-4 max-[640px]:flex-initial max-[640px]:flex-wrap max-[640px]:justify-end max-[640px]:gap-2">
                <slot name="action" />

                <!-- Ohne .stop klappt jeder dieser Klicks die Karte zu: sie
                     liegen in der Kopfzeile, die selbst umschaltet. -->
                <template v-if="editable && open">
                    <a
                        v-if="!editing"
                        class="grid size-7 place-items-center max-[640px]:size-11 rounded-[var(--r-sm)] text-ink-2 hover:bg-sunk hover:text-foreground"
                        href="#"
                        :aria-label="$t('common.edit')"
                        :title="$t('common.edit')"
                        @click.stop.prevent="start"
                    ><Pencil class="size-[15px]" /></a>
                    <template v-else>
                        <Button variant="ghost" type="button" @click.stop="cancel">{{ $t('common.cancel') }}</Button>
                        <Button
                            ref="saveButton"
                            variant="default"
                            type="button"
                            :state="saving ? 'loading' : undefined"
                            :disabled="saving"
                            @click.stop="emit('save')"
                        >
                            {{ $t('common.save') }}
                        </Button>
                    </template>
                </template>

                <ChevronDown
                    class="size-[15px] shrink-0 text-ink-2 transition-transform duration-[150ms] ease-out"
                    :class="open && 'rotate-180'"
                />
            </div>
        </header>

        <div v-if="open" class="px-6 pb-6 max-[640px]:px-4">
            <slot v-if="editing" name="edit" />
            <slot v-else />
        </div>
    </section>
</template>
