import type { InjectionKey, Ref } from 'vue'

export const SLIDE_OVER_OPENER: InjectionKey<Ref<HTMLElement | null>> = Symbol('slide-over-opener')
