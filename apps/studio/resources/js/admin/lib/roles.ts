import de from '@/locales/de.json'

/*
 * Die Rolle eines Kontakts am Projekt ist Freitext: „Trauredner" steht in
 * keiner Aufzählung. Die fünf bekannten haben eine Beschriftung im Katalog,
 * jede andere steht so da, wie sie getippt wurde.
 *
 * Nicht über $t: main.ts lässt einen fehlenden Schlüssel in der Entwicklung
 * werfen, und eine freie Rolle hat keinen.
 */
const KNOWN: Record<string, string> = de.contacts.role

export function roleLabel(role: string): string {
    return KNOWN[role] ?? role
}

// „Hauptkontakt“ fehlt: der Server weist die Rolle an jeder weiteren Person ab.
export const ROLE_SUGGESTIONS: string[] = Object.entries(KNOWN)
    .filter(([role]) => role !== 'primary')
    .map(([, label]) => label)

/** Was das Feld beim Speichern schickt: unverändert bleibt der gespeicherte Wert, also 'primary' statt „Hauptkontakt“. */
export function roleValue(typed: string, stored: string): string {
    return typed === roleLabel(stored) ? stored : typed
}
