const SECTIONS: Record<string, string> = {
  contract: 'vertraege',
  other: 'kontakte',
}

export const MAX_FILE_BYTES = 10 * 1024 * 1024

/** Mirrors App\Documents\Enums\LegacyDocumentType::section(). */
export function legacyDocumentUrl(type: string, id?: string, suffix = ''): string {
  return `/${SECTIONS[type]}/dokumente${id ? `/${id}` : ''}${suffix}`
}
