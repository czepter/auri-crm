export type WorkflowMode = 'off' | 'draft' | 'automatic'
export type RunStatus = 'running' | 'waiting' | 'done' | 'stopped' | 'failed'
export type LastRun = { at: string; failed: boolean; status: RunStatus; case: string | null }

export const isActive = (mode: WorkflowMode) => mode === 'draft' || mode === 'automatic'

export type Stopped = { reason: string | null; failures: number }

type Sortable = { name: string; mode: WorkflowMode; stopped: Stopped | null; lastRun: LastRun | null }

const rank = (workflow: Sortable) => (workflow.stopped || workflow.lastRun?.failed ? 0 : isActive(workflow.mode) ? 1 : 2)

/** Stopped or failed last run first, then active, then off; by name within each group. */
export function sortWorkflows<T extends Sortable>(workflows: T[]): T[] {
  return [...workflows].sort((a, b) => rank(a) - rank(b) || a.name.localeCompare(b.name, 'de'))
}

const UNITS: [Intl.RelativeTimeFormatUnit, number][] = [['year', 31_536_000], ['month', 2_592_000], ['day', 86_400], ['hour', 3600], ['minute', 60]]

/** "vor 2 Std.", "vor 1 Tag"; null under a minute. */
export function relativeAgo(at: string, now = Date.now()): string | null {
  const seconds = Math.max(0, (now - new Date(at).getTime()) / 1000)
  const [unit, size] = UNITS.find(([, size]) => seconds >= size) ?? [null, 0]

  return unit === null ? null : new Intl.RelativeTimeFormat('de-DE', { numeric: 'always', style: 'short' }).format(-Math.floor(seconds / size), unit)
}
