# Horizontal pole-span length

Engineering Configuration → Equipment libraries and line construction → **Pole-span length method** now offers **Horizontal length — ignore elevation** and **3D length — use elevation**.

Select horizontal mode for surveys whose elevation observations are unreliable. Save the configuration (confirm/apply Simple mode settings when applicable), reverify and approve the survey, download fresh SynerGEE JSON, and regenerate the MDB. No database migration is required. Update both the source application and the local Windows converter before using new exports.

The frozen field is `configuration.settings.engineering.length_method`, with values `horizontal` or `elevation`. Snapshots without the field keep the existing elevation behavior. Uploading old JSON again does not opt it into horizontal mode. Historical revisions and original GPX/KMZ elevations are not changed.

Horizontal mode calculates projected distances along every saved route vertex. PDF entry displays an approximate geographic distance; small differences from final projected MDB metres are expected. Latitude/longitude validity, waypoint identity, route connectivity and other source checks still apply. Elevation source notes remain visible but do not block submission or generation in this mode. Recorded elevations are not set to zero or removed.

Configured sag allowance is applied after the horizontal base length. Approved measured-length overrides take priority and do not receive additional sag. Logical feeder/transformer links and consumer service-cable rules retain their existing behavior. Positive first survey spans use their calculated horizontal lengths even in the older section-generation layout; established fallback lengths remain for zero/unresolved first spans.

The selected method appears in the offline review, payload settings, validation topology and per-span provenance. A measured override is identified as `approved_measured`; calculated horizontal spans have `elevation_status: horizontal_configured`. Export cache versions were advanced to prevent reuse of pre-change artifacts.

For the supplied GPX coordinates, horizontal estimates are 55.93 m for 225 → 233 and 7.86 m for 233 → 244, before sag or measured overrides. Excluding elevation eliminates the reported vertical inflation, but cannot correct wrong coordinates, waypoint selection, route geometry or measured overrides. It does not establish a solution to SynerGEE NaN/load-allocation issues.
