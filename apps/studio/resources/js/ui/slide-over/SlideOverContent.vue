<script setup lang="ts">
import type { DialogContentEmits, DialogContentProps } from 'reka-ui'
import type { HTMLAttributes } from 'vue'
import { reactiveOmit } from '@vueuse/core'
import { ChevronLeft, X } from 'lucide-vue-next'
import { DialogClose, DialogContent, DialogOverlay, DialogPortal, useForwardPropsEmits } from 'reka-ui'
import { inject } from 'vue'
import { cn } from '@/lib/utils'
import { SLIDE_OVER_OPENER } from './context'

const props = withDefaults(
  defineProps<
    DialogContentProps & {
      class?: HTMLAttributes['class']
      width?: 'md' | 'lg'
      hideClose?: boolean
      backLabel?: string
      returnFocusTo?: HTMLElement | null | (() => HTMLElement | null | undefined)
    }
  >(),
  {
    width: 'lg',
    hideClose: false,
  },
)

const emits = defineEmits<DialogContentEmits>()

const delegatedProps = reactiveOmit(props, 'class', 'width', 'hideClose', 'backLabel', 'returnFocusTo')
const forwarded = useForwardPropsEmits(delegatedProps, emits)
const capturedOpener = inject(SLIDE_OVER_OPENER, null)

function handleCloseAutoFocus(event: Event) {
  emits('closeAutoFocus', event)
  if (event.defaultPrevented) return

  const explicit = typeof props.returnFocusTo === 'function' ? props.returnFocusTo() : props.returnFocusTo
  const target = explicit ?? capturedOpener?.value ?? null

  if (target?.isConnected) {
    event.preventDefault()
    target.focus()
  }
}
</script>

<template>
  <DialogPortal>
    <DialogOverlay
      data-slot="slide-over-overlay"
      class="fixed inset-0 z-50 bg-scrim"
    />
    <DialogContent
      data-slot="slide-over-panel"
      aria-modal="true"
      v-bind="forwarded"
      :class="cn(
        'fixed inset-y-0 right-0 z-50 flex h-dvh w-full flex-col border-l border-border bg-background font-sans text-foreground outline-none',
        width === 'md' ? 'max-w-[520px]' : 'max-w-[640px]',
        'max-[640px]:inset-0 max-[640px]:max-w-none max-[640px]:border-l-0',
        props.class,
      )"
      @close-auto-focus="handleCloseAutoFocus"
    >
      <div v-if="!hideClose" class="hidden px-4 pt-4 max-[640px]:flex">
        <DialogClose
          data-slot="slide-over-back"
          class="inline-flex min-h-11 cursor-pointer items-center gap-1 rounded-[var(--r)] border-0 bg-transparent px-0 text-body font-semibold text-ring"
        >
          <ChevronLeft class="size-4" aria-hidden="true" />
          {{ backLabel ?? $t('common.back') }}
        </DialogClose>
      </div>

      <slot />

      <DialogClose
        v-if="!hideClose"
        data-slot="slide-over-close"
        class="absolute top-6 right-6 grid size-10 cursor-pointer place-items-center rounded-[var(--r)] border-0 bg-sunk text-foreground transition-colors duration-[120ms] ease-out hover:bg-border max-[640px]:hidden"
        :aria-label="$t('common.close')"
      >
        <X class="size-5" aria-hidden="true" />
      </DialogClose>
    </DialogContent>
  </DialogPortal>
</template>
