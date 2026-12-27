import { onUnmounted, ref, watch, type Ref } from 'vue'

export type SearchState = 'idle' | 'loading' | 'done' | 'failed'

/** /kontakte/suche for a term that changes as someone types; the newest term wins. */
export function useContactSearch(term: () => string) {
  const results: Ref<App.Crm.Data.ContactSuggestionData[]> = ref([])
  const state = ref<SearchState>('idle')
  let timer: ReturnType<typeof setTimeout> | undefined
  let latest = 0

  async function run(value: string) {
    const call = ++latest
    state.value = 'loading'

    try {
      const response = await fetch(`/kontakte/suche?q=${encodeURIComponent(value)}`, { headers: { Accept: 'application/json' } })
      if (!response.ok) throw new Error(String(response.status))
      const contacts = (await response.json()).contacts

      if (call !== latest) return
      results.value = contacts
      state.value = 'done'
    } catch {
      if (call !== latest) return
      results.value = []
      state.value = 'failed'
    }
  }

  watch(term, (value) => {
    clearTimeout(timer)
    latest++

    if (value.trim().length < 2) {
      results.value = []
      state.value = 'idle'
      return
    }

    state.value = 'loading'
    timer = setTimeout(() => run(value), 250)
  }, { immediate: true })

  onUnmounted(() => clearTimeout(timer))

  return { results, state, retry: () => run(term()) }
}
