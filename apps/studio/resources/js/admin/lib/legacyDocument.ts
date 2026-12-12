const SECTIONS: Record<string, string> = {
  invoice: 'rechnungen',
  credit_note: 'rechnungen',
  quote: 'angebote',
  contract: 'vertraege',
  other: 'dokumente',
}

export const MAX_FILE_BYTES = 10 * 1024 * 1024

/** Mirrors App\Documents\Enums\LegacyDocumentType::section(). */
export function legacyDocumentUrl(type: string, id?: string, suffix = ''): string {
  return `/${SECTIONS[type]}/archiv${id ? `/${id}` : ''}${suffix}`
}
