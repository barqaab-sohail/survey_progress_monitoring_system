# Download JSON for one transformer

Implemented locally on 14 December 2026.

## Use

1. Open the verified survey's review/generation page.
2. In **Generate SynerGEE MDB on Windows → Export scope**, select the specific transformer.
3. Click **Download SynerGEE JSON**. The download now contains only the selected transformer and its dependency data.
4. Upload that file in **JSON to SynerGEE MDB** on the updated Windows converter. The preview shows how many transformer records and waypoints are included. Generate the MDB as usual.

Use **Whole feeder** only when the complete batch is intended. That option retains the previous full-snapshot format and consolidated-mapping requirements.

## Included data

- Exactly one selected transformer, its PDF S/E rows, header, sections, consumer loads, PV and recorded service-cable observations.
- Required pole and customer/meter GPX points, explicit reviewed supply nodes and KMZ waypoint dependencies, including approved coordinate/elevation corrections.
- Related PDF/GPX source identities/hashes and generation-input metadata, plus the common project settings and equipment/template references.
- The approved clean MDB template, embedded once to keep conversion self-contained and offline.

Unrelated transformer records, their network mappings, unused waypoints and unrelated source/input records are excluded. Shared PDF/GPX source metadata still describes the original file, including its original page/waypoint count and hash; those counts do not mean that every point is embedded in the download.

Recorded customer meter points are retained even for a pole-mode download so the existing local choice between pole and customer/service-cable models remains available. This is still data belonging to the selected transformer. Matching ambiguous GPX candidates are retained so filtering cannot silently turn an unresolved point reference into a unique match.

## Verified example

Using the approved source JSON for **T-1040620014 / batch 94 / revision 368**:

| Check | Previous download | Compact download |
| --- | ---: | ---: |
| Transformer records | 20 | **1** |
| Waypoints | 248 | **80** |
| File bytes | 2,771,477 | **2,064,926** |
| Size reduction | — | **25.49%** |

The 80 retained points comprise seven pole points and 73 recorded customer meter points for this transformer. Its mapped MDB tables are identical before and after scoping. The original JSON was unchanged. A compact example is available in [the output folder](../../outputs/compact-transformer-json/synergee_t-1040620014_batch-94_r368_compact.json); the [comparison](../../outputs/compact-transformer-json/comparison.json) records the counts and size.

The embedded template accounts for 1,791,320 Base64 characters in this example, so excluding other transformers cannot reduce the total file size in proportion to the transformer count. Keeping the template avoids a separate local template setup step.

## Integrity and compatibility

Single-transformer downloads use package version 2. The original approved full-revision SHA-256 remains the approval reference. The selected snapshot has its own SHA-256, and the full package checksum covers both the data and its provenance. The server verifies the original full revision before extracting data; neither approval records nor frozen observations are rewritten.

The new local reader enforces a single matching transformer and validates the scoped snapshot, package and embedded template hashes. Whole-feeder version-1 packages and older complete JSON downloads retain their existing reader checks and remain usable.

**Update both the production/PDF-entry application and the local Windows converter before using new compact downloads.** An older converter supporting only version 1 will reject version 2. Refresh the browser and clear cached Laravel views after deployment. No database migration or new dependency is required. Existing files are not automatically compacted; download again to receive the smaller format.

## Verification

Twelve focused tests passed (81 assertions), covering selected downloads, approved-source preservation, source/waypoint pruning, duplicate-name ambiguity, reviewed source/KMZ/meter dependencies, scope/checksum failures, old-format reading, whole-feeder compatibility, the local preview and both service-cable choices. A compact package was also converted through the native Windows DAO writer and readback verifier. The real batch-94 comparison retained identical MDB tables.
