/**
 * Identität statt Kopie, wenn nichts passiert: der Aufrufer schreibt das
 * Ergebnis in ein Model und würde sonst einen Autosave für eine Bewegung
 * auslösen, die es nicht gab.
 */
export function moveRow<T>(rows: T[], from: number, to: number): T[] {
  if (to < 0 || to >= rows.length || from === to) {
    return rows
  }

  const next = [...rows]
  next.splice(to, 0, ...next.splice(from, 1))

  return next
}

const keys = new WeakMap<object, number>()
let nextKey = 0

/** Bleibt gleich, wenn eine neue Zeile ihre id bekommt — sonst baut Vue die Karte mitten im Tippen neu. */
export function rowKey(row: object): number {
  if (!keys.has(row)) keys.set(row, nextKey++)

  return keys.get(row)!
}
