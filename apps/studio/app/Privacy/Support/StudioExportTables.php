<?php

namespace App\Privacy\Support;

/**
 * Jede Tabelle mit tenant_id steht hier, im Export oder mit Grund nicht.
 * StudioExportTablesTest fällt um, sobald eine neue fehlt.
 */
final class StudioExportTables
{
    /** Tabelle => Datei im Archiv, in der ihre Daten stehen. */
    public const INCLUDED = [
        'assets' => 'Galerie-Archiv',
        'case_contacts' => 'projekte.csv',
        'cases' => 'projekte.csv',
        'contacts' => 'kontakte.csv',
        'credit_note_items' => 'gutschriften/',
        'credit_notes' => 'gutschriften/',
        'galleries' => 'Galerie-Archiv',
        'gallery_sets' => 'Galerie-Archiv',
        'invoice_items' => 'rechnungen/',
        'invoices' => 'rechnungen/',
        'legacy_documents' => 'vertraege/, dokumente/',
        'leads' => 'projekte.csv',
        'messages' => 'nachrichten.json',
        'payment_installments' => 'rechnungen/',
        'quote_acceptances' => 'angebote/',
        'quote_items' => 'angebote/',
        'quote_payment_stages' => 'angebote/',
        'quotes' => 'angebote/',
        'shoots' => 'projekte.csv',
        'stages' => 'projekte.csv',
        'threads' => 'nachrichten.json',
    ];

    /** Grund => Tabellen. */
    public const EXCLUDED = [
        'Zugangsdaten' => [
            'api_tokens', 'client_accesses', 'client_deep_links', 'contact_email_changes', 'gallery_download_links',
            'gallery_email_verifications', 'oauth_clients', 'personal_access_tokens',
            'staff_invitations', 'staff_passkeys', 'studio_integrations', 'user_email_changes', 'user_email_verifications', 'users',
        ],
        'Betriebsdaten' => [
            'audit_logs', 'automation_runs', 'credit_note_drafts', 'credit_note_refund_attempts', 'document_views', 'download_events', 'erased_inbound_messages', 'gallery_former_addresses',
            'gallery_grid_prefs', 'gallery_views', 'idempotency_keys', 'in_app_notifications', 'invoice_drafts', 'message_deliveries', 'multipart_uploads',
            'notification_preferences', 'quote_number_counters', 'recent_views', 'stripe_checkout_sessions', 'stripe_checkout_settlements', 'stripe_events', 'studio_exports', 'telegram_pending',
            'workflow_drafts', 'workflow_events', 'workflow_run_logs', 'workflow_runs', 'zip_build_parts', 'zip_build_waiters', 'zip_builds',
        ],
        'Einstellungen und Vorlagen' => [
            'automation_rules', 'catalog_items', 'document_templates', 'form_fields', 'form_templates',
            'gallery_presets', 'legacy_rule_migrations', 'number_ranges', 'package_items', 'package_payment_stages', 'packages',
            'project_types', 'studio_closures', 'studio_settings', 'task_templates', 'tax_rates', 'workflow_definitions',
            'workflow_versions',
        ],
        'Abgeleitet' => [
            'asset_derivatives', 'external_busy_ranges', 'gallery_versions', 'inbound_messages',
        ],
        'Nicht im Umfang von #489' => [
            'absences', 'asset_comments', 'asset_favorites', 'asset_hides', 'contact_consents', 'contract_signatures', 'contract_signers',
            'contracts', 'crew_assignments', 'dsgvo_requests', 'form_answers', 'form_instance_fields',
            'form_instance_files', 'form_instances', 'gallery_guests', 'gallery_list_items', 'gallery_lists',
            'gallery_prerelease_signups', 'internal_notes', 'payment_plans', 'private_assets', 'project_fields', 'recurring_dates', 'campaigns', 'vouchers',
            'service_suggestions', 'shot_list_items', 'tasks', 'thread_participant_gaps', 'thread_participants', 'timeline_entries',
        ],
    ];

    /** @return list<string> */
    public static function all(): array
    {
        return [...array_keys(self::INCLUDED), ...array_merge(...array_values(self::EXCLUDED))];
    }
}
