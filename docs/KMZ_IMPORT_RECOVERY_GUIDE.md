# Recovering missing transformer imports

Review date: 14 December 2026.

## Findings from this installation

The current importer was checked against all 29 KMZ files retained under `storage/app/private/transformer-kmz-imports`. Every transformer point recognized by the current parser validated successfully: zero skipped invalid records in each file. This is a source-file inspection, not confirmation that those records currently exist in MySQL. MySQL at `127.0.0.1:3306` was unavailable during the review, so no application records were changed or recovered.

The following are counts in the retained files, grouped by source feeder name. These source names must be explicitly linked to the correct Excel feeder; they are not proof of the current database mapping.

| KMZ source feeder | Recognized transformer points |
| --- | ---: |
| CMP_MakhdumPur_City | 74 |
| BAGNOTER | 142 |
| CANTT | 201 |
| Dhamtour | 174 |
| Kehal | 162 |
| Link | 154 |
| Nshehr | 140 |
| Rawalkot | 111 |
| REPCO | 142 |
| Sherwan | 191 |
| Town | 110 |
| City_Mansehra | 161 |

City_Mansehra includes repeated source codes `T-10220322132` (two points) and `T-1220322431` (three points). It also includes an unknown/zero capacity for `T-1180724088`. The current importer can register all 161 points, keeping repeated codes as separate pending references and marking the unknown capacity for field verification. These are source identity questions; do not delete distinct points merely because their equipment numbers match.

Validation used an isolated SQLite in-memory database. The City Mansehra sample test passed: the first import created 161 records, the second created zero and updated 161, and internal IDs were preserved. Across the two relevant test files, 22 of 23 tests passed (185 assertions in total); one access-control test failed because a management viewer request redirected (302) instead of returning the expected forbidden response (403). No importer code was changed during this review. Raw evidence is available in the [source inspection report](../outputs/kmz-import-review/saved-kmz-inspection.json) and [test log](../outputs/kmz-import-review/tests.log).

Older documentation describes an earlier count-only import path. A recorded transformer count does not establish that usable transformer detail rows were created.

## Recover safely

1. Identify the affected Excel feeder and some missing transformer codes or GPS waypoints. In **Administration → Transformer KMZ Imports**, open its previous import and review **Transformers**, **New**, **Updated**, **Skipped**, **Pending verification**, **Removed**, and the warnings. Also check **Transformer GIS** for that same feeder, including pending references and original source codes.
2. Back up the database and retained source KMZ before recovery.
3. Inspect the complete original feeder KMZ with the current code:

   ```powershell
   php artisan hazeco:inspect-kmz "C:\path\complete-feeder.kmz"
   ```

   This command does not import transformer data. Check the source feeder, transformer count, validated count, skipped count, and each warning. A successful command exit alone does not mean there are no skipped records or verification issues.
4. Compare the source points with existing records for the selected feeder before replaying the import. Check feature IDs, original equipment codes, GPS waypoints and coordinates, especially if the file has been edited, IDs regenerated, codes corrected locally, or field transformers added. Resolve ambiguous matches first. The current UI has no dedicated **add missing only** mode or comparison preview.
5. Once the complete source has been reconciled with existing records, use **Bulk import KMZ files**, select the **same existing Excel feeder**, and upload the complete original KMZ. Existing matching points are updated and missing valid points are created. Replaying an unchanged file preserves matching internal IDs in the tested scenarios. Client-confirmed codes and field-verified capacities are preserved.
6. Review the result immediately. Require **Skipped = 0** and **New + Updated = Transformers** for every recognized source point to have been processed. Investigate any **Removed** count. Confirm individual previously missing points exist in Transformer GIS. Review pending codes/capacities separately; pending records are already registered.

**Do not upload a file containing only the missing subset through the current normal importer.** A clean import can delete eligible existing rows absent from that file and set the feeder total to the subset count. Warning/provisional imports preserve absent rows, but that is conditional behaviour and is not an add-only workflow. Existing survey, MDB and verification protections do not turn every reimport into an additive import. A changed baseline is also blocked when HT field updates require reconciliation.

## Confirm every future import

- Keep one complete original source KMZ per feeder and consistently select its existing Excel feeder.
- Before importing, compare the inspector count against an independent source inventory or the client's expected transformer count. The parser currently recognizes Point placemarks whose HTML description table identifies **Equipment Type = Transformer** (including supported field aliases). It does not establish completeness for transformer symbols encoded only in names, folders or ExtendedData, or features without point coordinates. Such features need explicit format support or corrected source data.
- Treat **completed** as an import execution status. It can coexist with skipped invalid records. The feeder total is a source count and can include skipped records; it is not proof of registered detail coverage.
- After importing, reconcile **New + Updated = Transformers**, require **Skipped = 0**, review warnings and removals, and compare registered source identities with the source inventory. A total count alone cannot detect one missing point balanced by an extra point.
- Keep duplicate client numbers as separate points only when they represent distinct physical transformers. Confirm their identities with the client and verify unknown capacities through the existing verification workflow.

For stronger future protection, add a dedicated additive recovery mode, a pre-import comparison of new/matched/conflicting/absent points, and a downloadable per-point result report. These capabilities are recommendations; they were not added by this review.
