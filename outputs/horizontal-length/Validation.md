# Horizontal length implementation validation

Validated locally on 14 December 2026. See [usage and compatibility](../../docs/mdb/HORIZONTAL_LENGTH.md).

- Supplied GPX coordinate regressions: 225 → 233 = approximately 55.93 m; 233 → 244 = approximately 7.86 m before sag/measured overrides.
- Horizontal calculation retains every route vertex and original coordinates/elevations. It handles absent elevation without assuming an altitude of zero.
- Entry source notes remain visible without elevation-only submission errors. Original elevation-mode safeguards remain active.
- Export tests cover first and later spans, the older section layout and explicit pole mode, sag, and approved measured overrides at both the first and later spans.
- Compact production JSON retains its frozen method and raw elevations; upload preview applies the same method. Native Windows DAO generation reopened the resulting MDB and verified payload values and relationships.
- Export calculation and mapping cache versions were advanced; old frozen JSON without the setting retains elevation mode.

## Results

| Check | Result |
|---|---|
| Targeted feature checks: configuration, entry, compact JSON, native MDB, sag and export cache | 18 tests / 140 assertions passed |
| Targeted unit/integration selection, before expanded checks | 9 tests / 99 assertions passed |
| JavaScript calculations and both entry DOM modes | 5 tests passed |
| Broad geometry, projection, review, validation, section, node, service-cable and export run | 129 tests; 109 passed, 19 errors and 1 failure |
| Original-code baseline for the export test class | The same 19 errors and 1 failure reproduced |
| Broader engineering configuration class | 9 unrelated failures; all 9 reproduced with the original configuration service |
| JavaScript syntax and git whitespace checks | Passed |

All 20 broad unit failures are in `MdbExportPayloadTest`: outdated synthetic capacity/conductor identifiers fail the existing approved-warehouse checks, including one expected-message assertion interrupted by that guard. The other 103 tests in the broad run passed. Existing engineering failures concern demand-rate expectations, validation and legacy electrical defaults. Baseline service classes were loaded from Git HEAD in temporary test bootstraps; working source files were not rolled back or overwritten.

Logs are in [test-logs](test-logs). No production GPX, JSON or MDB was edited. These checks do not constitute a native SynerGEE load-flow or load-allocation acceptance run.
