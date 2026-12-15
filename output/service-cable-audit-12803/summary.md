# Feeder 12803 (CITY MANSEHRA): service cable length audit

Inspected the current local application database without changing survey data. The audit includes 4,857 service cable records across 22 survey batches and 49 transformer records. These are database records, not a deduplicated customer count. Draft and awaiting-verification batches are included.

All 4,857 lengths were resolved successfully using the same service cable length calculation as the application. None has a manually measured length or recorded route; lengths come from the linked E-pole and meter GPX coordinates.

| Review threshold | Records |
|---|---:|
| Above 50 m | 754 |
| Above 100 m | 173 |
| Above 200 m | 7 |
| Above 500 m | 0 |

These thresholds identify records for review; distance alone does not prove an entry is incorrect.

## Largest entries

| Transformer | Batch/status | E pole | Meter | Length (m) | PDF/page |
|---|---|---|---|---:|---|
| T-1040620010 | 94: approved | 08141126013 | 08141126014 | 337.647 | H_141126_33.pdf, page 13 |
| T-1040620010 | 94: approved | 08141126013 | 08141126015 | 335.576 | H_141126_33.pdf, page 13 |
| T-1130217312 | 86: draft | 03131126532 | 03131126601 | 245.433 | C_131126_2.pdf, page 29 |
| T-1130217312 | 86: draft | 03131126532 | 03131126600 | 231.534 | C_131126_2.pdf, page 29 |
| T-1130217312 | 86: draft | 03131126532 | 03131126599 | 231.455 | C_131126_2.pdf, page 29 |
| T-1130217312 | 86: draft | 03131126532 | 03131126598 | 205.522 | C_131126_2.pdf, page 29 |
| T-1130217312 | 86: draft | 03131126532 | 03131126597 | 202.897 | C_131126_2.pdf, page 29 |

The two largest records are SC consumers 1 and 2 linked to pole 013 of T-1040620010 (batch 94, approved). The original GPX source is not available in the local source-file storage, so this audit verifies the saved coordinates and calculated distances; it does not confirm the surveyed cable route or correct pole association.

The next five entries are RS consumers 65?69 linked to pole 532 of T-1130217312 (batch 86, draft). Their pole-to-meter links should be checked against the survey before correction. A nearer pole is not by itself evidence of the correct connection.

## Earlier MDB for transformer T-1190117021

The retained attached-r949 InstSection readback contains 472 customer connection sections, with a maximum service cable length of 140.476 m (pole 372, meter 398). Its much larger 18,791.160 m value is the unsuffixed pole section 01280303081126417, not a customer service cable. This older MDB readback is separate evidence from the current database audit. The approved revision 949 stores pole 224 elevation as 20,000 m and pole 417 elevation as 1,208.875 m; their horizontal separation is only 36.208 m, but the elevation-adjusted length is 18,791.160 m. Other examples are pole 233 to 287 (5.952 m horizontal versus 11,357.203 m with elevation) and 233 to 257 (58.394 m horizontal versus 7,463.573 m with elevation). These saved elevations and the selected span-length method require review before correcting pole lengths.

## Files

- `long-service-cables.csv`: the 173 records above 100 m, sorted longest first.
- `service-cables.csv`: all 4,857 evaluated records.
- `audit.json`: complete calculated results and batch/transformer summaries.

No application code or survey records were modified by this audit.
