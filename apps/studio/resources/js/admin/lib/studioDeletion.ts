export type StudioDeletionCounts = {
  projects: number
  invoices: number
  contacts: number
  galleries: number
  files: number
}

function germanCount(count: number, singular: string, plural: string): string {
  return `${count.toLocaleString('de-DE')} ${count === 1 ? singular : plural}`
}

export function deletionSummarySentence(counts: StudioDeletionCounts): string {
  const parts = [
    germanCount(counts.projects, 'Projekt', 'Projekte'),
    germanCount(counts.invoices, 'Rechnung', 'Rechnungen'),
    germanCount(counts.galleries, 'Galerie', 'Galerien'),
    germanCount(counts.contacts, 'Kontakt', 'Kontakte'),
    germanCount(counts.files, 'Datei', 'Dateien'),
  ]

  return `Das löscht ${parts.slice(0, -1).join(', ')} und ${parts[parts.length - 1]}.`
}

export function canSubmitDeletionCode(digits: string[], processing: boolean): boolean {
  if (processing || digits.length !== 6) return false
  return digits.every((digit) => /^\d$/.test(digit))
}
