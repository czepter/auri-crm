# Database grants

The application connects as a role that cannot rewrite history. Run once per
environment, as a superuser, after the first migration:

```sql
REVOKE UPDATE, DELETE, TRUNCATE ON TABLE audit_logs FROM studio_app;
GRANT INSERT, SELECT ON TABLE audit_logs TO studio_app;
```

Migrations run as a separate, more privileged role (`studio_migrator`) so that
schema changes remain possible while the request-path role stays constrained.

This is intentionally not applied by a migration: a migration running as the
app role could simply grant the privileges back, which would make the control
decorative.

`studio_app` must neither carry `SUPERUSER` nor own the `audit_logs` table.
Coolify's default `POSTGRES_USER` is both a Postgres superuser and the table
owner, so revoking privileges from that default role has no effect; provision
a distinct unprivileged `studio_app` role for `DB_USERNAME` and run
migrations as `studio_migrator`.

`App\Privacy\Actions\DeleteTenant` deletes every row with `tenant_id` across
all tenant tables, including `audit_logs`, before recording `studio.deleted`.
When `DELETE` on `audit_logs` is revoked from `studio_app`, running studio
deletion (`php artisan studio:delete-due`) requires `studio_migrator` or an
elevated database connection.
