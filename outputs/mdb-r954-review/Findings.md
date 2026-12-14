# T-1190117021, batch 65 revision 954: LT length review

Reviewed on 14 December 2026. **No extremely inflated LT conductor lengths were found.** The saved horizontal method is applied correctly in this MDB.

## Evidence

- Source MDB: `C:/Users/sohai/Downloads/12803_t-1190117021_batch-65_r954.mdb`.
- Matching JSON: `C:/Users/sohai/Downloads/synergee_t-1190117021_batch-65_r954.json`; selected scope transformer #98, T-1190117021, pole mode.
- MDB SHA-256: `91b8de1e4cb87d487e6509689a93ad42bc42173ab7ed6481026ed9d376483c2a`.
- JSON SHA-256: `0dfee15a8ef37327a5da48cd3550d6d0a4f71f1e34c3cfffa4216c7648dcf7c0`.

DAO read all 51 user tables and 42 relationships read-only without executing saved queries or macros. MDB and JSON hashes remained unchanged. The matching JSON passed integrity reading and produced a payload with zero blocking inspection issues. All 42 MDB section IDs and stored lengths match that payload within 0.000001 m.

## Lengths

| Item | Result |
|---|---:|
| LT distribution spans | 40 |
| Total LT length | 1,457.98 m |
| Shortest LT span | 5.95 m |
| Longest LT span, 233 → 254 | 104.37 m |
| Two logical source/transformer links | 1 m each |
| All 42 sections, including links | 1,459.98 m |
| LT spans exceeding 2,000 m | 0 |
| LT lengths exceeding twice their MDB horizontal endpoint distance | 0 |

The source has no measured-length overrides and no configured sag addition. Every survey-span provenance record identifies `horizontal` / `horizontal_configured`.

| Previously affected span | Previous revision 949 MDB | New revision 954 MDB |
|---|---:|---:|
| 225 → 233 | 6,284.37 m | 55.81 m |
| 233 → 244 | 1,950.41 m | 7.84 m |
| 233 → 287 | 11,357.20 m | 5.95 m |
| 224 → 417 | 18,791.16 m | 36.21 m |

The new final MDB uses projected UTM metres. Small differences from the earlier geographic previews (55.93 m and 7.86 m) are expected; no unexplained discrepancy exists against the actual exporter calculation.

## Other observations and limits

Original questionable elevations remain preserved in the JSON. Fifteen survey spans carry elevation review notes, all non-blocking under horizontal mode. These observations no longer contribute vertical distance to generated conductor lengths.

The extracted MDB has no non-finite numeric values or explicit NaN/Infinity strings. Its 43 nodes and 42 sections form a connected tree, with no duplicate section IDs. These are stored-data checks; native SynerGEE load allocation/load flow was not run. This review confirms the length calculation against the saved inputs, rather than independently surveying physical cable lengths or certifying electrical analysis.

Details: [section lengths](section-lengths.csv), [summary](summary.json), [source/export comparison](source-validation.json).
