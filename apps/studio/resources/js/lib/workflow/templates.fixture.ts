// Templates 1–14 as graphs, structure only. The shipped wording belongs to WF-7, WF-8, WF-10 and WF-11.

interface Spec {
  type: 'trigger' | 'action' | 'wait' | 'branch' | 'end'
  params: Record<string, unknown>
  then?: Spec[]
  else?: Spec[]
  on_event?: Spec[]
  on_timeout?: Spec[]
}

export function flow(...specs: Spec[]) {
  const nodes: Record<string, unknown>[] = []
  const chain = (list: Spec[]): string => {
    const base = nodes.length
    const ids = list.map((_, i) => `n${base + i + 1}`)
    const own = list.map((spec, i) => {
      const node: Record<string, unknown> = { id: ids[i], type: spec.type, params: spec.params }
      nodes.push(node)
      return node
    })
    list.forEach((spec, i) => {
      for (const edge of ['then', 'else', 'on_event', 'on_timeout'] as const) {
        if (spec[edge]) own[i][edge] = chain(spec[edge])
      }
      if (i + 1 < list.length) own[i].next = ids[i + 1]
    })
    return ids[0]
  }
  chain(specs)
  return { schema_version: 1, nodes }
}

const end = (): Spec => ({ type: 'end', params: {} })
const on = (event: string, filters: unknown[] = []): Spec => ({ type: 'trigger', params: { kind: 'event', event, filters } })
const yearly = (anchor: string): Spec => ({ type: 'trigger', params: { kind: 'yearly', anchor, filters: [] } })
const mail = (subject: string, body: string, stop_on_reply = false): Spec => ({
  type: 'action',
  params: { kind: 'message', channel: 'mail', subject, body, stop_on_reply },
})
const task = (title: string, due_in_days = 0): Spec => ({ type: 'action', params: { kind: 'task', title, due_in_days } })
const wait = (amount: number, unit = 'days'): Spec => ({ type: 'wait', params: { kind: 'duration', amount, unit } })
const at = (amount: number, unit: string, direction: string, anchor: string): Spec => ({
  type: 'wait',
  params: { kind: 'relative_date', amount, unit, direction, anchor, time: '09:00' },
})
const until = (event: string, amount: number, unit: string, onEvent: Spec[], onTimeout: Spec[]): Spec => ({
  type: 'wait',
  params: { kind: 'event', event, timeout: { amount, unit } },
  on_event: onEvent,
  on_timeout: onTimeout,
})
const when = (condition: string, is: boolean, then: Spec[], otherwise: Spec[]): Spec => ({
  type: 'branch',
  params: { match: 'all', rules: [{ condition, is }] },
  then,
  else: otherwise,
})
const followUp = (n: number) => mail('Dein Termin am {Wunschtermin}', `Hallo {Vorname}, Nachfrage ${n}.\n\n{Signatur}`, true)

export const TEMPLATES: Record<string, ReturnType<typeof flow>> = {
  '1 Anfrage': flow(
    on('inquiry_received'),
    mail('Deine Anfrage', 'Hallo {Vorname}, danke für deine Anfrage.\n\n{Signatur}'),
    task('Antwort mit Angebot oder Rückruf', 1),
    { type: 'action', params: { kind: 'notify_team', text: 'Neue Anfrage: {Fall-Link}' } },
    until('customer_replied', 1, 'days', [end()], [
      followUp(1),
      until('customer_replied', 3, 'days', [end()], [
        followUp(2),
        until('customer_replied', 10, 'days', [end()], [
          followUp(3),
          until('customer_replied', 20, 'days', [end()], [followUp(4), end()]),
        ]),
      ]),
    ]),
  ),
  '2 Angebot': flow(
    on('quote_sent'),
    at(3, 'days', 'before', 'quote_valid_until'),
    when('quote_accepted', false, [
      mail('Dein Angebot', 'Hallo {Vorname}, dein Angebot gilt noch drei Tage: {Angebot-Link}\n\n{Signatur}', true),
      at(0, 'days', 'after', 'quote_valid_until'),
      when('quote_accepted', false, [task('Nachfassen oder schließen'), end()], [end()]),
    ], [end()]),
  ),
  '3 Buchung': flow(
    on('quote_accepted'),
    mail('Danke für deine Buchung', 'Hallo {Vorname}, dein Zahlungsplan steht im Portal: {Portal-Link}\n\n{Signatur}'),
    task('Projekt als gebucht markieren'),
    task('Vertrag prüfen', 2),
    end(),
  ),
  '4 Fragebogen': flow(
    on('quote_accepted'),
    at(6, 'weeks', 'before', 'shoot_date'),
    { type: 'action', params: { kind: 'release_questionnaire' } },
    until('questionnaire_submitted', 7, 'days', [task('Antworten prüfen', 1), end()], [
      mail('Dein Fragebogen', 'Hallo {Vorname}, der Fragebogen wartet: {Fragebogen-Link}\n\n{Signatur}'),
      until('questionnaire_submitted', 14, 'days', [task('Antworten prüfen', 1), end()], [end()]),
    ]),
  ),
  '5 Vorbereitung vor dem Shooting': flow(
    on('shoot_scheduled'),
    at(14, 'days', 'before', 'shoot_date'),
    task('Location und Ablauf klären'),
    at(7, 'days', 'before', 'shoot_date'),
    mail('Eine Woche noch', 'Hallo {Vorname}, am {Shooting-Datum} ist es soweit.\n\n{Signatur}'),
    at(3, 'days', 'before', 'shoot_date'),
    task('Ausrüstung packen'),
    at(1, 'days', 'before', 'shoot_date'),
    when('appointment_exists', true, [mail('Bis morgen', 'Hallo {Vorname}, bis morgen.\n\n{Signatur}'), end()], [end()]),
  ),
  '6 Nach dem Shooting': flow(
    on('shoot_completed'),
    wait(1),
    mail('Danke', 'Hallo {Vorname}, danke für den schönen Tag.\n\n{Signatur}'),
    wait(2),
    task('Vorschau liefern', 1),
    wait(18),
    mail('Zwischenstand', 'Hallo {Vorname}, wir sind mitten in der Auswahl.\n\n{Signatur}'),
    wait(3, 'weeks'),
    task('Galerie liefern', 3),
    { type: 'action', params: { kind: 'notify_team', text: 'Galerie überfällig: {Fall-Link}' } },
    end(),
  ),
  '7 Lieferung und Folgegeschäft': flow(
    on('gallery_published'),
    mail('Deine Galerie', 'Hallo {Vorname}, deine Galerie ist da: {Galerie-Link}\n\n{Signatur}'),
    wait(7),
    when('review_marked', true, [mail('Eine Bitte', 'Hallo {Vorname}, magst du uns bewerten?\n\n{Signatur}'), end()], [end()]),
  ),
  '8 Zahlungen': flow(
    on('installment_created'),
    at(3, 'days', 'before', 'installment_due'),
    when('payment_open', true, [
      mail('Rate fällig am {Fälligkeit}', 'Hallo {Vorname}, die Rate von {Betrag} ist am {Fälligkeit} fällig.\n\n{Signatur}'),
      until('payment_received', 4, 'days', [mail('Zahlung erhalten', 'Hallo {Vorname}, danke für deine Zahlung.\n\n{Signatur}'), end()], [
        task('Überfällige Rate klären', 1),
        wait(3),
        when('payment_open', true, [mail('Rate offen', 'Hallo {Vorname}, die Rate von {Betrag} ist noch offen.\n\n{Signatur}'), end()], [end()]),
      ]),
    ], [end()]),
  ),
  '9 Offene Kundennachrichten': flow(
    on('message_received'),
    until('studio_replied', 24, 'hours', [end()], [task('Nachricht beantworten'), end()]),
  ),
  '10 Hochzeitstag': flow(
    yearly('wedding_date'),
    at(7, 'days', 'before', 'recurring_date'),
    when('care_mail_allowed', true, [
      when('first_occurrence', true, [
        when('sales_opt_in', true, [
          mail('Alles Gute zum Hochzeitstag', 'Hallo {Vorname}, alles Gute. Lust auf ein Paarshooting?\n\n{Abmelde-Link}'),
          end(),
        ], [mail('Alles Gute zum Hochzeitstag', 'Hallo {Vorname}, alles Gute.\n\n{Abmelde-Link}'), end()]),
      ], [mail('Alles Gute zum Hochzeitstag', 'Hallo {Vorname}, alles Gute.\n\n{Abmelde-Link}'), end()]),
    ], [end()]),
  ),
  '11 Kinder und Familie': flow(
    yearly('birth_date'),
    at(4, 'weeks', 'before', 'recurring_date'),
    when('first_occurrence', true, [task('Familienshooting anbieten'), end()], [task('Jahresfoto anbieten'), end()]),
  ),
  '12 Shooting-Jahrestag': flow(
    on('shoot_completed', [{ condition: 'project_type', values: ['Paar', 'Familie'] }]),
    wait(11, 'months'),
    task('Wiederholung anbieten'),
    end(),
  ),
  '13 Saison und Aktionen': flow(
    on('campaign_created'),
    at(6, 'weeks', 'before', 'campaign_date'),
    task('Kundenliste für die Aktion prüfen', 3),
    end(),
  ),
  '14 Studio intern': flow(
    { type: 'trigger', params: { kind: 'schedule', every: 'quarter' } },
    task('Alte Galerien prüfen', 7),
    end(),
  ),
}
