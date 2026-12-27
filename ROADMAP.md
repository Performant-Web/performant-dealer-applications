# Roadmap

**Now: v0.1** (the free scope in SPEC §7, and every **v0.1** row of the parity table in SPEC §4). The planner fills this repo's queue with `ready` issues from SPEC.md; the developer takes the highest-priority, then oldest, pickable one (factory DECISIONS rows 90, 94 and 108).

**Build order:** Milestone 1: `Lifecycle`, `Settings`, `Applications`, `Roles` with PHPUnit (the table, the status rules, which roles may be granted). Milestone 2: `Form`, `Submission`, `SpamGuard` (F1), with the cached-page and same-response tests. Milestone 3: `Admin\ApplicationsScreen`, `Admin\SettingsScreen`, `Approval` (the only code that touches users). Milestone 4: `Mailer`. Milestone 5: `Privacy`, `Retention`. Milestone 6: Site Health, Copy diagnostics, the multisite and uninstall suites (§14).

**Next:** feedback from the first users, then the **later** rows of the parity table, the pay-on-account tickbox (SPEC §7, F5) once Performant Purchase Orders documents the function to call, then the Pro candidates in SPEC §7 (in the Pro repo, once v0.1 ships).
