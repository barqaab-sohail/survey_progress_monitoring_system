# InstMymMeter generation

The normal MDB export writes two copies of each InstMymMeter year for every transformer. With the default YearNumber values of 0 and 1, this gives four rows per transformer. Any configured year range is duplicated in the same way. Each SectionId is taken from the corresponding InstPrimaryTransformers record and checked against the current InstSection row.

Each copy keeps the same 15 column values, including YearNumber. The generated MDB permits duplicate `SectionId` and `YearNumber` pairs. The export reopens the file and verifies every copy and its reference to a meter point.

The disposable MDB check generated exactly two rows for SectionId `00040711140223003.1`, whose InstSection Description is `Transformer`. All 15 columns matched the workbook pattern, neither row had blanks, and all 49 other physical tables were unchanged. The focused regression suite passed 74 tests; two environment dependent tests were skipped.
