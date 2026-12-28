import { followRedirect, RedirectingError } from './expiredRedirect'

export type PrivateResult = { changed: string[]; private: string[] }

const SEEN = 'gallery-private-sheet'

function storage(): Storage | null {
  try {
    return globalThis.localStorage ?? null
  } catch {
    return null
  }
}

/** Das Sheet erscheint einmal pro Gerät; ohne Speicher bei jedem Mal. */
export function sheetPending(store: Storage | null = storage()): boolean {
  try {
    return store?.getItem(SEEN) !== '1'
  } catch {
    return true
  }
}

export function markSheetSeen(store: Storage | null = storage()): void {
  try {
    store?.setItem(SEEN, '1')
  } catch {
    // Speicher gesperrt: das Sheet kommt dann wieder.
  }
}

/** Welche der gewählten Bilder die Aktion ändern würde. */
export function toChange(selected: string[], isPrivate: Set<string>, on: boolean): string[] {
  return selected.filter((key) => isPrivate.has(key) !== on)
}

export async function setPrivate(base: string, keys: string[], on: boolean): Promise<PrivateResult | null> {
  try {
    const response = await fetch(`${base}/privat`, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        Accept: 'application/json',
        'X-CSRF-TOKEN': document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '',
      },
      body: JSON.stringify({ keys, private: on }),
    })

    if (await followRedirect(response)) throw new RedirectingError()

    return response.ok ? await response.json() : null
  } catch (error) {
    if (error instanceof RedirectingError) throw error
    return null
  }
}
