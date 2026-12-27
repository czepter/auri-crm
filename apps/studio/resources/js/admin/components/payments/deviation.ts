import { formatEuros } from '@/lib/money'

export const deviationText = (
  t: (key: string, values: Record<string, string>) => string,
  deviation: NonNullable<App.Payments.Data.PaymentInstallmentData['deviation']>,
) =>
  t('payments.deviation', {
    number: deviation.quote,
    billed: formatEuros(deviation.billed),
    gross: formatEuros(deviation.gross),
    difference: formatEuros(Math.abs(deviation.difference)),
  })
