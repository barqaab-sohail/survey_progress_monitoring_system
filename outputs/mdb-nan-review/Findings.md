# City Mansehra NaN investigation — 14 December 2026

The attached generated MDB has a confirmed section-length defect caused by implausible source elevations. It also contains connected-load allocation inputs rather than populated operating kW/kvar loads. Both must be addressed in the analysis workflow. The exact operation that first produces NaN inside SynerGEE has not been reproduced locally; no native solver result or complete load-allocation settings were available.

## Files examined

Both user-supplied MDB files were opened read-only using Microsoft DAO. Saved Access queries, macros and modules were not executed. SHA-256 checks before and after extraction confirmed the source bytes were unchanged.

| File | SHA-256 |
| --- | --- |
| `12803_t-1190117021_batch-65_r949 (6).mdb` | `5dc75c7b3631d73213b90e09522c46a747cf5014d3abdb39c1248c7a6b35bb9f` |
| `CholistanT-1140518422.mdb` | `c1e09a7147d19d904ecd15b9d0723e8ac4a1c8d8a39e5e2ca2b2ffee47bbc8a5` |

The locally retained revision-949 JSON exports were also read. The latest matching source is `C:/Users/sohai/Downloads/synergee_t-1190117021_batch-65_r949 (3).json`, with scope `poles`. Earlier copies contain the same problematic elevations. These JSON files were used as supporting source evidence, not imported or edited.

## 1. Confirmed defect: invalid elevations inflate LT conductor lengths

The generated MDB has 40 Secondary Distribution spans. Their endpoint distances on the map sum to **1,457.33 m**, but all stored section lengths, including the two 1 m source links, sum to **55,137.84 m**. Endpoint distances are diagnostics, not approved replacement conductor lengths.

| Survey S → E | Generated SectionId | Stored length, m | Horizontal endpoint distance, m | Source elevations, m |
| --- | --- | ---: | ---: | --- |
| 224 → 417 | 01280303081126417 | 18,791.16 | 36.21 | 20,000 → 1,208.875 |
| 233 → 287 | 01280303081126287 | 11,357.20 | 5.95 | 13,715.877 → 2,358.6758 |
| 233 → 257 | 01280303081126257 | 7,463.57 | 58.39 | 13,715.877 → 6,252.5322 |
| 225 → 233 | 01280303081126233 | 6,284.37 | 55.81 | 20,000 → 13,715.877 |
| 233 → 254 | 01280303081126254 | 4,927.25 | 104.37 | 13,715.877 → 8,789.7334 |

For example, `sqrt(36.207722² + (20000 - 1208.875)²)` produces the stored 18,791.16 m length. This directly ties the erroneous model length to the elevation inputs rather than an MDB display-format issue.

The approved Cholistan file's longest span is 69.32 m, and its displayed long-span lengths agree with its map distances. It is a different transformer survey; its lengths and loads should not be copied into City Mansehra.

The excessive conductor lengths distort impedance and voltage-drop calculations and are a strong candidate for load-flow failure. A native rerun is required to establish whether this is the sole cause of the reported NaNs.

### Why the exporter accepted this

- `app/Services/Mdb/ProjectionService.php`, `lengthFromProjected()`, uses the elevation difference in the 3D length whenever both elevations are numeric. It does not reject implausible numeric elevations or extreme vertical differences.
- `app/Services/Mdb/ExportPayloadBuilder.php` has an elevation-range fallback only for the **first survey span** in the explicit node modes. Later spans still use the bad values.
- `app/Services/Mdb/InstSectionGeneration.php` accepts later spans as elevation-adjusted when numeric elevation data exists.
- `app/Services/Mdb/ModelReadiness.php` checks that section lengths are finite and nonnegative. An 18,791 m span passes that structural check.

Thus database generation/readback can succeed while the electrical model remains unsuitable for analysis.

## 2. Allocation inputs need the correct allocation method

The generated model contains **473 allocated customer equivalents and 1,429 connected kVA**. Every `Loads` kW, kvar and kWh value is zero. Base-year `InstMymLoads` also has zero kW/kvar on every row. By comparison, the approved Cholistan file contains populated operating kW/kvar values on many load rows.

| Base-year quantity | R | Y | B |
| --- | ---: | ---: | ---: |
| City Mansehra connected kVA | 498.833333 | 501.833333 | 428.333333 |
| City Mansehra operating kW | 0 | 0 | 0 |
| City Mansehra operating kvar | 0 | 0 | 0 |
| Cholistan connected kVA | 65.166667 | 117.666667 | 65.166667 |
| Cholistan operating kW | 21.913298 | 24.380045 | 21.913298 |
| Cholistan operating kvar | 16.503802 | 18.370483 | 16.503802 |

Connected kVA and operating demand are distinct. Zero kW/kvar before a successful connected-kVA allocation is not, by itself, proof of corrupt load records. The [ArcFM SynerGEE integration documentation](https://resources.arcfmsolution.com/10.2.1b/DesktopSDK/topic84.html) explicitly distinguishes connected kVA from allocated loads.

For this model, check **Connected kVA** as the allocation basis, with the intended year and phase-demand options. A kWh basis has zero input on every row; an existing-kW proportional basis likewise has zero weights. Those zero-input methods need review because they can leave allocation undefined. The user's exact selected method is unknown, so no particular division-by-zero path is claimed as proven.

Do not interpret the 1,429 connected kVA as measured simultaneous transformer demand or calculate transformer overload from it alone.

## 3. Blank meters do not explain this attached version

The generated secondary meter at `01280301190117021.2` is enabled and has:

| Reading | R | Y | B |
| --- | ---: | ---: | ---: |
| Current, A | 718.32 | 722.64 | 616.80 |
| Power factor, % | 80 | 80 | 80 |

The same readings exist in its year-0 and year-1 `InstMymMeter` rows. The note identifies them as calculated using `year 0 phase kVA x 1.44 A/kVA; PF 80%`. The code path is `SecondaryMeterReadings::apply()`.

These are calculated inputs, not evidence of field-measured current. Their engineering suitability and demand/diversity assumptions still need review, but supplying readings again will not correct the section lengths or establish successful load allocation.

## Checks completed

- No stored numeric NaN/infinity or literal `nan`/`-nan(ind)` values were found in either extracted MDB.
- No missing SectionId references were found for Loads, InstMymLoads, InstMeterPoints, InstMymMeter or InstMeterDmd.
- No positive customer/kVA/kW/kvar allocation was found on an absent section phase.
- The two files share the feeder/secondary meter pattern; both have 2 meter points, 3 annual meter rows and 96 meter-demand rows.
- Generated file: 51 tables/42 relationships. Approved file: 62 tables/50 relationships. A schema difference alone does not prove the NaN cause; table readback is not a native solver acceptance test.

## Correction and confirmation

1. Correct the source elevations for all affected waypoints, checking the original GPX values, elevation units and any manual edits. Use verified measured spans where required. Do not simply set every elevation to zero or replace every length with its map distance.
2. Have the corrected survey verified, freeze a fresh revision, download new JSON and regenerate an MDB. Reusing revision 949 retains its frozen bad elevation values.
3. Confirm the affected `InstSection.SectionLength_MUL` values are now plausible against the approved route/measurement evidence.
4. Review the secondary demand inputs and phase/PF assumptions. In SynerGEE, run allocation with the intended connected-kVA basis and year, inspect its warnings/convergence, and retain the assigned kW/kvar before running load flow. Compare settings with the approved model's workflow rather than copying its demand numbers.
5. If NaNs remain, capture the Load Allocation settings, selected analysis year, allocation warnings/convergence and equipment-library validation results. Those are needed to isolate the first invalid calculation.

Recommended application correction: validate elevations and vertical span changes across **every** route segment, report the affected waypoint/section, and require an approved correction or measured-length override. Surface missing operating demand and incomplete meter/analysis inputs separately from successful database generation. Do not automatically invent diversified demand or silently alter a frozen approval.

No source MDB, source JSON, database record or application generation code was changed during this investigation. SynerGEE allocation/load flow was not executed locally, so the issue is diagnosed but a solver-verified repair is not claimed.

Evidence: [section-lengths.csv](section-lengths.csv), [comparison.txt](comparison.txt), [source-diagnostics.json](source-diagnostics.json), [generated MDB extract](generated.json), [approved MDB extract](approved.json).
