const STATUS_KEYS: Record<number, string> = {
  403: 'common.uploadForbidden',
  404: 'common.uploadMissing',
  413: 'common.uploadTooLarge',
}

/** Router-Optionen, die einen Fehlschlag am Feld melden statt auf einer Fehlerseite. */
export function uploadHandlers(t: (key: string) => string, show: (message: string) => void) {
  return {
    onError: (errors: Record<string, string>) => show(errors.image ?? t('common.uploadFailed')),
    onHttpException: (response: { status: number }) => {
      show(t(STATUS_KEYS[response.status] ?? 'common.uploadFailed'))

      return false
    },
    onNetworkError: () => {
      show(t('common.uploadFailed'))

      return false
    },
  }
}
