# T-1040620014 — generated MDB review

Reviewed on 14 December 2026.

**The first-span elevation policy is applied correctly in this MDB. No extremely inflated LT conductor lengths or elevation conflicts were found among its seven distribution spans.** All nine stored section lengths, including the two logical source links, match the current exporter calculation from the selected transformer's frozen JSON within 0.000001 m.

## Reviewed sources and scope

- MDB: `C:/Users/sohai/Downloads/12803_t-1040620014_batch-94_r368.mdb`.
- Matching JSON: `C:/Users/sohai/Downloads/synergee_t-1040620014_batch-94_r368.json`.
- Batch 94, revision 368, selected transformer **#135 / T-1040620014**, pole mode.
- The JSON includes multiple batch transformers. This review explicitly selected scope transformer #135, rather than the first transformer listed in the JSON.
- MDB SHA-256: `23bf29c32d1fddae72922881c8e866106fdb9346a94ddaeba88ab71884550d0b`.

DAO inspection opened tables read-only, without running saved Access queries/macros. MDB checksums before and after extraction matched. Source JSON integrity reading passed and its SHA-256 remained unchanged.

## First span 014 → 017

| Item | Result |
| --- | --- |
| SectionId | `01280308141126017` |
| Original registered/KMZ starting elevation | **0 m**, retained in frozen source |
| First E GPX elevation | **1,062.8549 m** |
| Modelled elevations at S and E | **1,062.8549 / 1,062.8549 m** |
| Stored conductor length | **6.824680 m** |
| Geographic preview distance | **6.810283 m** |
| Previous false kilometre-scale rise | **Absent** |

The approximately 1.4 cm difference between preview and stored distance is the existing geographic-versus-projected calculation difference. The stored value exactly matches the projected source-coordinate calculation. No sag allowance or measured override is configured here.

The new level-span policy is a modelling assumption, not a measurement of waypoint 014's altitude. Regenerated provenance identifies `first_e_level_first_span_v1`, preserves the original zero, and identifies GPX waypoint 017 as the assumed elevation source. Both original locations remain preserved.

The first span's final MDB Node distance is 4.830038 m because the established model offsets its logical secondary terminal by 2 m. The conductor length uses the original source coordinates. That difference is not evidence of elevation inflation; the independent source/export comparison confirms 6.824680 m.

## All LT lengths and elevations

| S → E | Model start elevation, m | GPX end elevation, m | Stored conductor length, m |
| --- | ---: | ---: | ---: |
| 014 → 017 | 1,062.8549, assumed level | 1,062.8549 | **6.82** |
| 017 → 018 | 1,062.8549 | 1,062.5670 | **5.03** |
| 017 → 019 | 1,062.8549 | 1,063.5391 | **26.64** |
| 019 → 023 | 1,063.5391 | 1,061.0426 | **60.93** |
| 023 → 050 | 1,061.0426 | 1,060.6061 | **24.95** |
| 050 → 056 | 1,060.6061 | 1,058.9078 | **49.78** |
| 056 → 077 | 1,058.9078 | 1,058.7906 | **12.99** |

- Total LT distribution conductor: **187.145861 m**.
- Corresponding horizontal source-coordinate distances: approximately **187.044336 m**.
- Difference from valid GPX elevation adjustments: approximately **0.10 m** in total.
- Total stored section length, including two 1 m logical source links: **189.145861 m**.
- Used GPX elevations: **1,058.7906–1,063.5391 m**. No out-of-range elevation or suspicious vertical jump was detected on these spans.

This check does not independently certify field accuracy of each GPX elevation; it establishes that the file no longer has the previously identified zero-altitude/huge-length defect, and that its remaining lengths agree with the frozen inputs.

## Other checks

- 10 Nodes and 9 sections form one connected tree.
- 8 Loads rows and 15 annual load rows are present.
- No missing SectionId references were found among Loads, InstMymLoads, InstMeterPoints, InstMymMeter or InstMeterDmd.
- No stored numeric NaN/infinity or literal NaN result strings were found.
- Customer equivalents: **73**; connected load: **223 kVA**, retained in the annual base year.
- Operating kW/kvar remain zero before allocation. Connected kVA alone is not a completed operating-load allocation or proof of actual transformer overload.
- The enabled secondary meter already contains R/Y/B currents **43.68 / 138.72 / 138.72 A** at **80% PF**. Its note identifies calculated values, not field measurements.

## Acceptance boundary

The elevation/length check passes for this file. Native SynerGEE allocation and load flow were not executed locally. Confirm the intended load-allocation method/year, demand assumptions, equipment libraries and solver convergence before accepting electrical results.

The frozen JSON inspection also reports existing project approval/library/mapping warnings in simple generation mode; passing the geometry check does not resolve those engineering approvals. The inspection was run without the user's generation-time meter-input selection, so its blank-meter preview warning is not applicable to the physical MDB: the actual MDB's populated meter readings were checked separately above.

No original MDB, JSON, application code or database record was changed during this review.

Evidence: [all section lengths](section-lengths.csv), [summary](summary.json), [source/export comparison](source-validation.json), [read-only MDB extract](generated.json).
