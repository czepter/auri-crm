import type { InjectionKey } from 'vue'

/** Editor.js reports a change late; whoever saves or leaves asks every editor for its text first. */
export const EDITOR_FLUSHES: InjectionKey<Set<() => Promise<void>>> = Symbol('editorFlushes')
