import { router } from '@inertiajs/vue3'

const KEY = 'clear-history'

/** The history key lives in sessionStorage, one per tab: a sign-out in one has to tell the others. */
export function clearHistoryInAllTabs(): void {
  window.addEventListener('storage', (event) => {
    if (event.key === KEY) router.clearHistory()
  })

  router.on('navigate', (event) => {
    if (event.detail.page.clearHistory) localStorage.setItem(KEY, String(Date.now()))
  })
}
