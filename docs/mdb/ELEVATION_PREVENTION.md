# Preventing inflated conductor lengths during PDF entry

For the explicit horizontal calculation setting added later, see [Horizontal pole-span length](HORIZONTAL_LENGTH.md). In that mode, elevations remain source evidence but are excluded from length and elevation-only reviews do not block submission or generation. The elevation-mode protections below remain available.

Implemented locally on 14 December 2026 using the supplied transformer T-1140217398, batch 60, revision 754 JSON as a regression case.

## First span: equal-elevation modelling policy

At the user's request, a missing or **unverified zero KMZ starting elevation** now uses the **first E GPX elevation** for the first S point in the modelling copy. Both first-span endpoints therefore have equal modelled elevation. This removes the false vertical jump while keeping the original latitude/longitude, original KMZ altitude, GPX observations and frozen source JSON unchanged.

For the reported **014 → 017** span, the model uses **1,062.85 m at both ends** rather than 0 versus 1,062.85 m. Its endpoint-based conductor length becomes approximately the horizontal distance, **6.81 m**, before any configured sag allowance or approved measured-length override. This is an explicit assumed-level model, not a field measurement of waypoint 014's elevation.

The policy applies only to the first registered-start/GPX pair. A nonzero KMZ elevation or an explicitly verified zero takes priority and is not replaced. An invalid/out-of-range or missing first E elevation is never copied. Later GPX spans and intermediate route elevations retain their own evidence and checks.

The entry screen and saved-span table identify the assumption. Export provenance records `first_e_level_first_span_v1`, the original starting altitude, assumed elevation and source GPX point. The current export revision is `first-span-level-assumption-v1`; existing cached MDB output cannot be reused under its previous identity.

## Operator workflow

1. Enter the PDF S/E pair and choose its GPX source as usual. The entry form now shows the endpoint elevations, approximate horizontal distance and approximate 3D conductor length while editing a complete pair. Drafts can still be saved.
2. Check **Span lengths and elevations** below the saved rows. Each saved span has its endpoint elevations and estimated horizontal/3D distances. **Source review required** identifies a span needing correction or an approved field measurement.
3. Use **Review source / measured length** to open that transformer's advanced review. Do not submit a flagged span until its source or measurement has been resolved. Checks run again on submission, verification and MDB generation, including JSON conversion.

The on-screen comparison uses a geographic horizontal estimate; the exporter retains its established projected/elevation/sag calculation. Small differences between the preview and final projected metres are expected. Geometry vertices are checked individually as well as endpoints.

## Resolve the reported batch 60 problem

The initial review flagged **398 → 001**, **001 → 002**, and **001 → 006**. The requested equal-elevation policy now resolves **398 → 001** automatically: its first S uses 1,006.3679 m in the model, matching first E, so its source-coordinate length is approximately **4.75 m**. The two later short GPX spans still have large vertical differences relative to their horizontal distance and need evidence review.

For the first span, a **Super Admin** can open the batch's advanced review and use **Starting pole elevation → Record an approved starting elevation correction**:

- Enter a verified elevation in metres with the reason and evidence; or
- If source evidence establishes that the KMZ zero represents an unrecorded elevation, leave the elevation blank and document that conclusion. This explicitly approves the source elevation as unknown. The first-span modelling policy then shares first E's valid elevation and records that assumption. The original source elevation remains unknown.

The registered latitude/longitude stay unchanged. The original starting elevation, correction evidence, approver and time remain in the header/audit history. The live transformer registry is not overwritten.

For incorrect GPX elevations, use **Inspect extracted GPX waypoints → Correct GPX elevation with evidence**. Original GPX values remain preserved. A coordinate-only correction made later retains an existing approved elevation correction.

Alternatively, record a field-measured span length and measurement evidence in the section form, then obtain **Approve measured length** approval. An approved positive measurement resolves the length conflict for that section. Entering an unapproved measurement does not bypass the safeguard. Unchanged S/E resynchronization preserves this approval; changing an endpoint/source/identity requires fresh measurement approval.

After a source correction, submit the updated survey for verification, approve a **fresh revision**, download new JSON and regenerate the MDB. Do not edit checksummed JSON manually. The new first-span modelling policy also applies when an existing verified JSON is reconverted with the updated converter; source corrections still require a fresh approval. Already approved snapshots and existing MDB files are not silently rewritten.

## Review rules

The same backend rules apply during entry/verification, network validation and payload generation:

- Recorded elevations outside **-500 to 9,000 m** require source review.
- Every consecutive route segment requires review when its vertical change is **at least 3 m** and its calculated 3D distance is **more than twice** the horizontal distance.
- A measured-length exception requires finite positive metres, measurement evidence/reason and a verifier approval.

These are conservative application review thresholds, not electrical design standards or proof that a steep physical span is impossible. Genuine unusual spans can be resolved through documented measurement. Numeric zero is not universally invalid; the dangerous condition is incompatible elevation evidence across the span. Missing elevations are not converted to zero. Later spans with unavailable elevation still require an approved measured length under the existing generation rules.

The previous silent fallback for out-of-range elevations was removed. Old frozen JSON is evaluated with the recorded first-span equal-elevation policy; unresolved GPX conflicts stop payload creation. The normal export cache identity includes the updated exporter revision.

## Deployment

Apply the changed application code, routes, views and JavaScript to **both the PDF-entry installation and the Windows JSON-to-SynerGEE converter**. Clear the Laravel route cache after deployment (`php artisan route:clear`) and refresh the browser. No database migration or new dependency is required. The local workspace route cache has been cleared; deployment to another server was not performed.

Existing source records are not automatically changed. Regenerate an MDB with the updated converter to use the new first-span policy. Reopen/return a batch and verify a new revision when correcting its source data or measured spans. The original shared JSON and MDB were left unchanged.

## Validation

- 104 relevant PHP elevation, geometry, network-validation, sag and export tests passed, including first-span provenance, later-span preservation and native writer/readback checks where supported.
- Five focused workflow tests passed, covering saved-entry flags, completion blocking, measured approval retention/invalidation, original-coordinate preservation, elevation correction evidence, stale revisions, role restrictions and rendered correction forms.
- Three JavaScript tests passed, including a DOM check of the live/saved first-span assumption and preservation of the original source values.
- The initial complete revision-754 inspection identified three conflicts, with its SHA-256 unchanged. The updated policy resolves only the first-span conflict; the two later GPX spans still require review. The initial result remains in [shared JSON validation](../../outputs/mdb-elevation-prevention/shared-json-validation.json); the updated comparison is in [equal-elevation validation](../../outputs/mdb-elevation-prevention/shared-json-level-span-validation.json).
- A broader existing entry JavaScript suite has six failures; all six reproduced against the original HEAD entry script. The existing starting-pole DOM test also has a known asynchronous teardown issue. These are not claimed fixed by this change.

Native SynerGEE analysis of a corrected production model remains necessary. These changes prevent the identified elevation/length conflicts; they do not certify load allocation, equipment data or solver convergence.
