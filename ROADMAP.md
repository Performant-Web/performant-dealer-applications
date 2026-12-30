# Roadmap

**Now: v0.1**, then **v0.3** (below). v0.1 is (the free scope in SPEC §7, and every **v0.1** row of the parity table in SPEC §4). The planner fills this repo's queue with `ready` issues from SPEC.md; the developer takes the highest-priority, then oldest, pickable one (factory DECISIONS rows 90, 94 and 108).

**Build order:** Milestone 1: `Lifecycle`, `Settings`, `Applications`, `Roles` with PHPUnit (the table, the status rules, which roles may be granted). Milestone 2: `Form`, `Submission`, `SpamGuard` (F1), with the cached-page and same-response tests. Milestone 3: `Admin\ApplicationsScreen`, `Admin\SettingsScreen`, `Approval` (the only code that touches users). Milestone 4: `Mailer`. Milestone 5: `Privacy`, `Retention`. Milestone 6: Site Health, Copy diagnostics, the multisite and uninstall suites (§14).

**v0.3 build order** (free, `priority:3` banked work; SPEC §4 rows marked v0.3, flows F9 to F11; the planner files the issues once this SPEC change merges): 1. F10 `EmailTemplates` (settings only, no schema change). 2. F11 `Admin\CsvExport`. 3. F9 `CustomFields` (adds the `extra` column, so a migration through CORE C12; then the form, list, owner email, exporter and eraser). Each ships with its PHPUnit test named in SPEC §12. Decided 2026-12-30 (#100): file upload, approval by an email link, auto-approve, email confirmation, CSV import and a mobile app are not doing.

**Next:** feedback from the first users, then the pay-on-account tickbox (SPEC §7, F5) once Performant Purchase Orders documents the function to call, then the Pro candidates in SPEC §7 (in the Pro repo, once v0.1 ships).
