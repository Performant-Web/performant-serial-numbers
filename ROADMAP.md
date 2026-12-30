# Roadmap

**Now: v0.1** (the free scope in SPEC §7, and every **v0.1** row of the parity table in SPEC §4). The planner fills this repo's queue with `ready` issues from SPEC.md; the developer takes the highest-priority, then oldest, pickable one (factory DECISIONS rows 90, 94 and 108).

**Build order:** Milestone 1: `Serial\*` (the table and its one reader and writer) and `Entry\Parser` with PHPUnit. Milestone 2: `Order\LineResolver`, `Rest\SerialsController`, `Order\SerialsBox` and its entry panel. Milestone 3: `Order\ReturnsWatcher`, `Order\DeletionWatcher` (mark or unlink, never delete). Milestone 4: `Admin\SearchScreen`, `Lookup\Filter`. Milestone 5: `Privacy\*`. Milestone 6: `Status\Header`, `Compat\WooCommerce`, Site Health, Copy diagnostics, the multisite and uninstall suites (§14).

**Banked for v0.3** (`priority:3`, from #101): strip the minus sign U+2212 in the serial key (SPEC §8), with `KeyTest` and `UniquenessTest` cases. Built in #106, with a migration that recomputes the stored keys.

**Banked for v0.3, continued** (`priority:3`, from #102; SPEC §7 and F10 to F12): in this order, export serials to CSV (F10), recall by range (F11), import a supplier's file for many orders (F12). All free. The planner files the build issues once this SPEC change merges.

**Not doing:** printing serials on packing slips or invoices (§6.1). Entry outside the order screen (a packing app, a phone camera) waits for the first users' feedback.

**Next:** feedback from the first users, then the Pro candidates in SPEC §7 (none named yet; in the Pro repo, once v0.1 ships).
