<?php

// This map is the allow-list (see CaseActivity), so an absence here is a
// decision, not an oversight. Left out on purpose, grouped by why: drafting
// churn on a quote in progress (quote.created, quote.updated); per-field or
// per-item writes whose milestone is already represented by a call site above
// — a form filled in one field at a time, a shot list ticked one row at a
// time (form_instance.updated, form_instance_field.answered,
// shot_list_item.checked, shot_list_item.unchecked); task completion, because
// Task.audience marks a task client-facing or internal and the event key
// carries no such distinction, so labelling it would put internal notes into
// what reads as the project's shared history (task.completed, task.reopened);
// and a booking attempt that failed rather than one that happened
// (project.booking_attempted).
return [
    'lead.captured' => 'Anfrage eingegangen',
    'lead.stage_changed' => 'Phase: :to',
    'lead.lost' => 'Anfrage verloren',
    'quote.sent' => 'Angebot gesendet',
    'quote.sent_numbered' => 'Angebot :number gesendet',
    'quote.followed_up' => 'Angebot nachgefasst',
    'quote.followed_up_numbered' => 'Angebot :number nachgefasst',
    'quote.revised' => 'Angebot überarbeitet',
    'quote.revised_numbered' => 'Angebot :number überarbeitet',
    'quote.accepted' => 'Angebot angenommen',
    'quote.accepted_numbered' => 'Angebot :number angenommen',
    'quote.accepted_studio' => 'Angebot vom Studio als angenommen markiert',
    'quote.accepted_studio_numbered' => 'Angebot :number vom Studio als angenommen markiert',
    'quote.accepted_client' => 'Angebot von der Kundin angenommen',
    'quote.accepted_client_numbered' => 'Angebot :number von der Kundin angenommen',
    'quote.acceptance_revoked' => 'Annahme von Angebot zurückgenommen',
    'quote.acceptance_revoked_numbered' => 'Annahme von Angebot :number zurückgenommen',
    'project.booked' => 'Projekt gebucht',
    'project.fields_changed' => 'Details geändert',
    'project.portal_shown' => 'Portal freigegeben',
    'project.portal_hidden' => 'Portal verborgen',
    'project.completed' => 'Projekt abgeschlossen',
    'project.reopened' => 'Projekt wieder geöffnet',
    'payments.invoice.issued' => 'Rechnung ausgestellt',
    'payments.invoice.sent' => 'Rechnung gesendet',
    'payments.invoice.issued_numbered' => 'Rechnung :number ausgestellt',
    'payments.invoice.sent_numbered' => 'Rechnung :number gesendet',
    'payment_plan.created' => 'Zahlungsplan angelegt',
    'payment_plan.updated' => 'Zahlungsplan geändert',
    'payment_plan.deleted' => 'Zahlungsplan gelöscht',
    'payment_installment.paid' => 'Zahlung erhalten',
    'payment_installment.paid_numbered' => 'Zahlung zu :number erhalten',
    'shoot.status_changed' => 'Shooting-Status: :to',
    'shoot.primary_designated' => 'Haupttermin festgelegt',
    'shoot.cancelled' => 'Shooting abgesagt',
    'form_instance.created' => 'Fragebogen angelegt',
    'voucher.issued' => 'Gutschein ausgestellt',
    'voucher.updated' => 'Gutschein geändert',
    'voucher.redeemed' => 'Gutschein eingelöst',
    'voucher.deleted' => 'Gutschein gelöscht',
    // Two or more of one event by one person on one day, folded into a row.
    'lead.captured_grouped' => ':count Anfragen eingegangen',
    'lead.stage_changed_grouped' => ':count Phasenwechsel',
    'lead.lost_grouped' => ':count Anfragen verloren',
    'quote.sent_grouped' => ':count Angebote gesendet',
    'quote.followed_up_grouped' => ':count Angebote nachgefasst',
    'quote.revised_grouped' => ':count Angebote überarbeitet',
    'quote.accepted_grouped' => ':count Angebote angenommen',
    'quote.acceptance_revoked_grouped' => ':count Annahmen zurückgenommen',
    'project.booked_grouped' => ':count Buchungen',
    'project.fields_changed_grouped' => ':count Änderungen an Details',
    'project.portal_shown_grouped' => ':count Portalfreigaben',
    'project.portal_hidden_grouped' => ':count Portal verborgen',
    'project.completed_grouped' => ':count Abschlüsse',
    'project.reopened_grouped' => ':count Wiedereröffnungen',
    'payments.invoice.issued_grouped' => ':count Rechnungen ausgestellt',
    'payments.invoice.sent_grouped' => ':count Rechnungen gesendet',
    'payment_plan.created_grouped' => ':count Zahlungspläne angelegt',
    'payment_plan.updated_grouped' => ':count Änderungen am Zahlungsplan',
    'payment_plan.deleted_grouped' => ':count Zahlungspläne gelöscht',
    'payment_installment.paid_grouped' => ':count Zahlungen erhalten',
    'shoot.status_changed_grouped' => ':count Änderungen am Shooting-Status',
    'shoot.primary_designated_grouped' => ':count Haupttermine festgelegt',
    'shoot.cancelled_grouped' => ':count Shootings abgesagt',
    'form_instance.created_grouped' => ':count Fragebögen angelegt',
    'voucher.issued_grouped' => ':count Gutscheine ausgestellt',
    'voucher.updated_grouped' => ':count Gutscheine geändert',
    'voucher.redeemed_grouped' => ':count Gutscheine eingelöst',
    'voucher.deleted_grouped' => ':count Gutscheine gelöscht',
    // Not audit events: ReadStudioActivity reads them from GalleryView and DocumentView.
    'gallery.viewed' => 'Galerie geöffnet',
    'quote.viewed' => 'Angebot geöffnet',
    'invoice.viewed' => 'Rechnung geöffnet',
];
