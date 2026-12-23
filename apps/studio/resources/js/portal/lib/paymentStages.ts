/*
 * Q-11's distribution rule, for the figure the client watches move while the
 * slider does. App\Quotes\Support\PaymentStageSplitter is the authority: it
 * writes the installments at booking and the PDF prints its split. Same
 * arithmetic, rounded the same way (to the cent first, then to the euro), and
 * tests/Fixtures/payment-stage-splits.json holds both sides to it.
 */
export type Stage = { label: string; percent: number; minimum: number }

const ROUNDING = 100

export function splitStages(total: number, stages: Stage[]): { label: string; amount: number }[] {
  let rest = total
  const last = stages.length - 1

  return stages
    .map((stage, index) => {
      const amount =
        index === last
          ? Math.max(0, rest)
          : Math.min(Math.max(roundToEuros(Math.round((total * stage.percent) / 100)), stage.minimum), Math.max(0, rest))

      rest -= amount

      return { label: stage.label, amount }
    })
    .filter((row) => row.amount > 0)
}

function roundToEuros(minorUnits: number): number {
  return Math.round(minorUnits / ROUNDING) * ROUNDING
}
