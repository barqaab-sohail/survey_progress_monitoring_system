# InstMymMeter generation

Each transformer produces exactly two InstMymMeter rows: YearNumber 0 and YearNumber 1. Both take their SectionId from the corresponding InstMeterPoints row, which references the first E waypoint's section. Saved year-range overrides do not add or remove these two required rows.

All other column values retain the configured InstMymMeter values. Duplicate SectionId/YearNumber pairs are not generated. The standard MDB primary keys and enforced meter relationships are preserved, and native readback checks the saved values, counts, schema, and references.

Export revision `first-e-annual-meter-unique-v1` prevents reuse of older generated MDBs containing duplicated annual meter rows.
