# Transformer T-1140217398 — MDB elevation and length review

Reviewed on 14 December 2026. Source MDB: `C:/Users/sohai/Downloads/12803_t-1140217398_batch-60_r754 (3).mdb`. Matching frozen source: `C:/Users/sohai/Downloads/synergee_t-1140217398_batch-60_r754 (3).json`, batch 60, revision 754, pole mode.

**Finding: this MDB contains a severely inflated first LT span caused by mixing a registered KMZ altitude of zero with a GPX elevation near 1,006 m.** The other GPX elevations do not contain the 20,000 m/13,715 m values found in the earlier T-1190117021 model.

## Main error: starting pole 398 → first E waypoint 001

| Item | Value |
| --- | --- |
| MDB SectionId | `01280303121126001` |
| Registered transformer | `T-1140217398`, registered ID 1151 |
| Starting coordinate source | `registered_transformer` |
| Frozen starting elevation | **0 m** |
| Waypoint 001 GPX elevation | **1,006.3679 m** |
| Source-coordinate horizontal distance | **4.749437 m** |
| Exported conductor length | **1,006.379107 m** |
| Horizontal distance between final MDB Nodes | **5.304155 m** |

The slightly different final Node distance reflects the export's existing 2 m horizontal offset for the logical secondary terminal. The source-coordinate distance is the one used in the original length calculation.

The application's own `ProjectionService::lengthDetails()` was run against the exact frozen coordinates and returned:

```json
{"length_m":1006.3791071473646,"horizontal_length_m":4.749437052633234,"elevation_status":"elevation_adjusted"}
```

This exactly reproduces the stored MDB length. The calculation is `sqrt(horizontal_distance² + elevation_difference²)`. The length is therefore dominated by an apparent 1,006 m vertical rise between adjacent points.

The retained City Mansehra KMZ was also inspected read-only. Its transformer `T-1140217398`, feature `ID_00326`, has latitude `34.34734238805775`, longitude `73.19280818299245`, and altitude **0**. Those coordinates agree with the registered starting choice frozen in revision 754. The zero comes from the KMZ; it is not a zero elevation recorded for GPX waypoint 001. Whether that KMZ zero is a placeholder or a verified elevation must be established from source evidence; it must not automatically be combined with the GPX's elevation as a reliable vertical measurement.

## Network length results

| Check | Result |
| --- | ---: |
| LT distribution spans | 23 |
| Stored LT distribution length | **1,954.23 m** |
| LT horizontal distances between MDB Node endpoints | **937.70 m** |
| Stored length including two 1 m logical source links | **1,956.23 m** |
| Largest span after excluding the affected first span | **86.04 m** |
| GPX elevation range across the matching source | **997.6503–1,041.549 m** |
| GPX elevations outside -500 to 9,000 m | None |

Horizontal lengths are diagnostic comparisons, not approved replacement conductor lengths. The first span alone has approximately **1,001.63 m** of excess compared with its source-coordinate horizontal distance. The remaining stored distribution spans total **947.85 m**; their final Node horizontal distances total **932.39 m**. Small 3D increases can be valid where elevations are trustworthy.

Two short spans also merit a source check:

| S → E | Horizontal distance, m | Vertical difference, m | Stored length, m |
| --- | ---: | ---: | ---: |
| 001 → 002 | 0.72 | 4.02 | 4.08 |
| 001 → 006 | 7.83 | 15.31 | 17.19 |

These are not kilometre-scale inflation. Check waypoint selection, physical spans and GPS vertical accuracy before deciding whether these short distances and elevation differences are appropriate. No automatic correction was applied.

## Why existing checks missed the first-span error

`StartingPoleCoordinates::capture()` preserves finite registered altitude values, including zero. `SurveyWaypoint::network()` uses that frozen elevation for the registered start. `ProjectionService` treats two numeric elevations as suitable for a 3D calculation.

`ExportPayloadBuilder` currently falls back from an implausible elevation only when the first span has an elevation below -500 m or above 9,000 m. Both **0 m** and **1,006.3679 m** pass that absolute range, so this first span is accepted as elevation-adjusted. The earlier T-1190117021 issue also showed that later spans lack this first-span safeguard.

The required protection is therefore broader than an absolute elevation range: distinguish unverified KMZ altitude from verified elevation, check vertical changes against horizontal span and provenance for every segment, and require an approved correction or measured length when the inputs conflict. A numeric zero must not be universally discarded because real zero elevations can exist; this model's mixed-source mismatch is the problem.

## Other MDB checks

- 26 Nodes and 25 InstSection rows form one connected tree; no orphan SectionId references were found among Loads, InstMymLoads, InstMeterPoints, InstMymMeter and InstMeterDmd.
- 24 Loads rows and 47 annual load rows are present. All 23 distribution spans were matched to the frozen source survey.
- Total customer equivalents: **267**. Connected load: **801 kVA**, also retained in the annual base year.
- kW, kvar and kWh are zero throughout Loads and the base year. These are connected-load inputs, not a completed operating-load allocation. Successful allocation using the intended connected-kVA method and reviewed demand is still needed before interpreting load flow.
- The enabled secondary current meter has R/Y/B readings **470.88 / 375.84 / 306.72 A**, with **80% PF** on each phase. Its note identifies these as calculated (`year 0 phase kVA x 1.44 A/kVA`), not field measurements. The annual meter rows retain those readings.
- No stored NaN, infinity, or literal `nan`/`-nan(ind)` values were found.

## Recommended correction

1. Keep the registered transformer's verified latitude/longitude. Establish a trustworthy starting elevation, or explicitly treat its KMZ altitude as unknown through a reviewed modelling policy. Do not alter all GPX elevations to zero.
2. For span **398 → 001**, record an approved measured conductor length if reliable starting elevation is unavailable. Review the two short spans noted above.
3. Reverify the changed inputs and create a fresh frozen revision/JSON, then regenerate the MDB. Reusing revision 754 retains its frozen zero starting elevation.
4. Inspect the corrected first-span length, run Load Allocation with the intended basis/year and reviewed meter demand, inspect the allocation warnings, and then run load flow. The 801 connected kVA total alone does not establish simultaneous demand or transformer overload.

The attached MDB is **not yet suitable for acceptance as an electrically verified model** because its first span remains incorrect. This is a confirmed input/validation defect; no native SynerGEE run was performed, so a solver-verified repair or a sole cause for any NaNs is not claimed.

No original MDB, JSON, KMZ, application record or generation code was changed. DAO inspection checked the MDB SHA-256 before and after reading. Detailed evidence: [section-lengths.csv](section-lengths.csv), [summary.json](summary.json), [MDB extract](generated.json). The reproducible read-only comparison is [audit.py](audit.py).
