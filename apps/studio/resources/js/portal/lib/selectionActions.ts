import { shallowRef } from 'vue'
import { followRedirect, RedirectingError } from './expiredRedirect'
import type { PrivateResult } from './privateAssets'

/** PrivateAssetController takes at most this many keys per request. */
export const PRIVATE_CHUNK = 500

export type Outcome = { failed: string[]; message: string | null }

export async function postJson(url: string, body: Record<string, unknown>): Promise<Response> {
  const response = await fetch(url, {
    method: 'POST',
    headers: {
      'Content-Type': 'application/json',
      Accept: 'application/json',
      'X-CSRF-TOKEN': document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '',
    },
    body: JSON.stringify(body),
  })

  if (await followRedirect(response)) throw new RedirectingError()

  return response
}

/** Puts one picture into or off a list; the answer is the server's, whatever status it comes with. */
export function listSender(actions: string, listId: string) {
  return async (key: string, on: boolean) => (await postJson(`${actions}/listen/${listId}/bild`, { key, on })).ok
}

/** One request per key, in order; a failed one does not stop the rest. */
export async function eachKey(keys: string[], send: (key: string) => Promise<boolean>): Promise<string[]> {
  const failed: string[] = []

  for (const key of keys) {
    try {
      if (!(await send(key))) failed.push(key)
    } catch (error) {
      if (error instanceof RedirectingError) throw error
      failed.push(key)
    }
  }

  return failed
}

/** A single picture that fails is "all failed". */
const allFailed = (total: number, failed: number) => failed === total

/**
 * One action at a time, and the direction a retry of the same selection
 * keeps: recomputed from a half-saved selection, it would undo what the
 * first attempt saved. A changed or cancelled selection forgets it.
 */
export function selectionGuard() {
  let running = false
  // Reactive, so a label can follow the kept direction.
  const kept = shallowRef<{ action: string; on: boolean } | null>(null)

  return {
    kept: (action: string): boolean | null => (kept.value?.action === action ? kept.value.on : null),
    direction(action: string, fresh: () => boolean): boolean {
      if (kept.value?.action !== action) kept.value = { action, on: fresh() }

      return kept.value.on
    },
    forget() {
      kept.value = null
    },
    async run<T>(task: () => Promise<T>): Promise<T | undefined> {
      if (running) return undefined
      running = true

      try {
        return await task()
      } catch (error) {
        if (error instanceof RedirectingError) return undefined
        throw error
      } finally {
        running = false
      }
    },
  }
}

export async function favoriteSelection(
  selection: string[],
  hearts: string[],
  on: boolean,
  send: (key: string, on: boolean) => Promise<boolean>,
): Promise<Outcome> {
  const targets = selection.filter((key) => hearts.includes(key) !== on)
  const failed = await eachKey(targets, (key) => send(key, on))

  if (!failed.length) return { failed, message: on ? 'gallery.favoriteSaved' : 'gallery.favoriteRemoved' }

  const all = allFailed(targets.length, failed.length)

  return {
    failed,
    message: on ? (all ? 'gallery.favoritesFailed' : 'gallery.favoritesPartlyFailed') : all ? 'gallery.favoritesRemoveFailed' : 'gallery.favoritesPartlyRemoved',
  }
}

export async function listSelection(selection: string[], onList: string[], send: (key: string) => Promise<boolean>): Promise<Outcome> {
  const targets = selection.filter((key) => !onList.includes(key))
  const failed = await eachKey(targets, send)

  if (!failed.length) return { failed, message: null }

  return { failed, message: allFailed(targets.length, failed.length) ? 'gallery.listFailed' : 'gallery.listPartlyFailed' }
}

export type PrivateOutcome = Outcome & { changed: string[]; private: string[] | null }

export async function privateInChunks(
  keys: string[],
  on: boolean,
  send: (chunk: string[], on: boolean) => Promise<PrivateResult | null>,
): Promise<PrivateOutcome> {
  const changed: string[] = []
  const failed: string[] = []
  let current: string[] | null = null

  for (let start = 0; start < keys.length; start += PRIVATE_CHUNK) {
    const chunk = keys.slice(start, start + PRIVATE_CHUNK)
    let result: PrivateResult | null

    try {
      result = await send(chunk, on)
    } catch (error) {
      if (error instanceof RedirectingError) throw error
      result = null
    }

    if (result === null) {
      failed.push(...chunk)
      continue
    }

    changed.push(...result.changed)
    current = result.private
  }

  const message = !failed.length ? null : on && !allFailed(keys.length, failed.length) ? 'gallery.privatePartlyFailed' : 'gallery.privateFailed'

  return { changed, failed, private: current, message }
}
