# Recorded missing transformers: database reconciliation

Checked: 2026-12-14T18:18:44+05:00 (Asia/Karachi). Database: `hazeco_losses`.

Read-only check of all current missing-transformer reports, including completed reports, against the transformer registry, original source codes and stored aliases. Optional T/T- prefixes, whitespace, case and Unicode hyphen styles were normalized. Leading zeros were preserved for exact matching and checked separately as possible matches. No database records or report statuses were changed.

Registry rows checked: **5576**. Missing-transformer reports: **124** (115 pending and 9 completed).

| Database finding | All reports | Pending reports | Completed reports |
|---|---:|---:|---:|
| Available on the correct feeder | 1 | 1 | 0 |
| Leading-zero candidate on the correct feeder | 22 | 13 | 9 |
| No registry code match | 101 | 101 | 0 |

## Findings

- Report #7: transformer `14030919329` is already available as `T-14030919329`, registry #5278, feeder 82902 THAKOT, 50 kVA. It also has a survey record.
- All 22 leading-zero candidates are on feeder 12815 LASSAN NAWAB. Each has one same-feeder numeric candidate with confirmed code/capacity statuses. Nine completed reports already document the leading-zero issue; 13 remain pending. These are candidates for reconciliation, rather than evidence that another transformer should be imported.
- The 101 unmatched reports have no matching current code, source code or alias anywhere in the registry, and no same-feeder leading-zero candidate. Their codes also have no exact/prefix-normalized same-feeder match in LT survey records or HT update records.
- There are 8 repeated report groups, representing 8 extra reports. The 124 reports cover 116 distinct feeder/reported-code pairs after prefix/whitespace normalization. The 101 unmatched reports represent 93 distinct such pairs; this is not a certified count of physically different transformers. Some reported codes may need correction.
- On feeder 85703, the current missing register lists report #128: `T-01101117036`. It has no registry match. The previously checked `T-1011217201` is a different code and is available as registry #5568.
- Report #2 contains `401` as both feeder code and transformer code. Check its original PDF before treating it as a transformer identifier.

## Interpretation and next action

The missing register is a follow-up list recorded by operators; a pending report does not prove that import failed. The controller saves the supplied reference without checking whether a registry match already exists. Completed status records survey follow-up, not an automatic KMZ inventory reconciliation.

Use existing registry records for clear matches. Verify leading-zero candidates against the PDF/GPX and existing location before linking; retain the original source identity. For unmatched codes, compare the exact reported reference and source evidence with the original feeder KMZ before reimporting. This audit alone cannot distinguish a transformer absent from the source KMZ from one skipped during import or a mistyped survey reference. No new transformer should be created solely because a missing report exists.

## All reports

| Report | Status | Feeder | Reported transformer | Finding | Registry candidate(s) |
|---|---|---|---|---|---|
| 1 | pending | 12803 | `1200117123` | No registry code match | None |
| 2 | pending | 401 | `401` | No registry code match | None |
| 3 | pending | 82902 | `03231126017` | No registry code match | None |
| 4 | pending | 91905 | `20010718075` | No registry code match | None |
| 5 | pending | 82902 | `11030919334` | No registry code match | None |
| 6 | pending | 82902 | `03231126018` | No registry code match | None |
| 7 | pending | 82902 | `14030919329` | Available on the correct feeder | #5278 `T-14030919329` (50.00 kVA, feeder 82902) |
| 8 | pending | 82902 | `03231126017` | No registry code match | None |
| 9 | pending | 82902 | `140309193687` | No registry code match | None |
| 10 | pending | 91905 | `19240118625` | No registry code match | None |
| 11 | pending | 91905 | `06231126126` | No registry code match | None |
| 12 | pending | 91905 | `19250118763` | No registry code match | None |
| 13 | pending | 91905 | `19250118750` | No registry code match | None |
| 14 | pending | 91905 | `19250118742` | No registry code match | None |
| 15 | pending | 91905 | `19250118781` | No registry code match | None |
| 16 | pending | 91905 | `19250118788` | No registry code match | None |
| 17 | pending | 91905 | `19250118719` | No registry code match | None |
| 18 | pending | 82902 | `03241126188` | No registry code match | None |
| 19 | pending | 91905 | `19240118625` | No registry code match | None |
| 20 | pending | 91905 | `6231126126` | No registry code match | None |
| 21 | pending | 91905 | `19150118216` | No registry code match | None |
| 22 | pending | 401 | `T-11120817211` | No registry code match | None |
| 23 | pending | 401 | `T-11102122004` | No registry code match | None |
| 24 | pending | 401 | `T-1112081723` | No registry code match | None |
| 25 | pending | 401 | `T-1112081723` | No registry code match | None |
| 27 | pending | 91905 | `19160118296` | No registry code match | None |
| 28 | pending | 91905 | `T-09241126337` | No registry code match | None |
| 29 | pending | 416 | `11261222014` | No registry code match | None |
| 30 | pending | 416 | `11261222021` | No registry code match | None |
| 31 | pending | 416 | `11291222081` | No registry code match | None |
| 32 | pending | 416 | `112407240533` | No registry code match | None |
| 33 | pending | 416 | `11030223111` | No registry code match | None |
| 34 | pending | 416 | `11240717750` | No registry code match | None |
| 35 | pending | 91905 | `1170726079` | No registry code match | None |
| 36 | pending | 91905 | `08261126464` | No registry code match | None |
| 37 | pending | 91905 | `19160118296` | No registry code match | None |
| 38 | pending | 91905 | `09241126337` | No registry code match | None |
| 39 | pending | 91905 | `T-19220118548` | No registry code match | None |
| 40 | pending | 91905 | `19220118560` | No registry code match | None |
| 41 | pending | 91905 | `T-1170726063` | No registry code match | None |
| 42 | pending | 91905 | `T-18200118398` | No registry code match | None |
| 43 | pending | 91905 | `T-19160118322` | No registry code match | None |
| 44 | pending | 91905 | `T-19200118409` | No registry code match | None |
| 45 | pending | 91905 | `19240118637` | No registry code match | None |
| 46 | pending | 407 | `T-11220717667` | No registry code match | None |
| 47 | pending | 82902 | `14190819010` | No registry code match | None |
| 48 | pending | 82902 | `14190819017` | No registry code match | None |
| 49 | pending | 82902 | `17270919375` | No registry code match | None |
| 50 | pending | 82902 | `12231126067` | No registry code match | None |
| 51 | pending | 82902 | `14190819038` | No registry code match | None |
| 52 | pending | 82902 | `14190819044` | No registry code match | None |
| 53 | pending | 82902 | `122411266169` | No registry code match | None |
| 54 | pending | 91905 | `19120118144` | No registry code match | None |
| 55 | pending | 91905 | `19150118253` | No registry code match | None |
| 56 | pending | 91905 | `19150118278` | No registry code match | None |
| 57 | pending | 407 | `T-11220717667` | No registry code match | None |
| 58 | pending | 91905 | `19150118275` | No registry code match | None |
| 59 | pending | 91905 | `15130825004` | No registry code match | None |
| 60 | pending | 91905 | `T-1915018275` | No registry code match | None |
| 61 | pending | 91905 | `T-15130825004` | No registry code match | None |
| 62 | pending | 85701 | `T-05021226040` | No registry code match | None |
| 63 | pending | 85701 | `15081117620` | No registry code match | None |
| 64 | pending | 85701 | `T-05021226149` | No registry code match | None |
| 65 | pending | 85701 | `T-15081117553` | No registry code match | None |
| 66 | pending | 85701 | `T-15081117575` | No registry code match | None |
| 67 | pending | 85701 | `T-05021226171` | No registry code match | None |
| 68 | pending | 85701 | `T-15130724065` | No registry code match | None |
| 69 | pending | 85701 | `T-15130724044` | No registry code match | None |
| 70 | pending | 85701 | `T-15130724046` | No registry code match | None |
| 71 | pending | 85701 | `T-15130724049` | No registry code match | None |
| 72 | pending | 85701 | `T-15130724061` | No registry code match | None |
| 73 | pending | 85701 | `T-15130724052` | No registry code match | None |
| 74 | pending | 85701 | `T-15130725057` | No registry code match | None |
| 75 | pending | 85701 | `T-1250925190` | No registry code match | None |
| 76 | pending | 91905 | `T-01170726072` | No registry code match | None |
| 77 | pending | 85701 | `T-15151117196` | No registry code match | None |
| 78 | pending | 85701 | `T-15141117166` | No registry code match | None |
| 79 | pending | 85701 | `T-15141117130` | No registry code match | None |
| 80 | pending | 85701 | `T-15141117127` | No registry code match | None |
| 81 | pending | 85701 | `T-15141117122` | No registry code match | None |
| 82 | pending | 85701 | `T-15141117105` | No registry code match | None |
| 83 | pending | 85701 | `T-15141117104` | No registry code match | None |
| 84 | pending | 12815 | `T-03060418260` | Leading-zero candidate on the correct feeder | #2857 `T-3060418260` (50.00 kVA, feeder 12815) |
| 85 | pending | 85701 | `T-15141117086` | No registry code match | None |
| 86 | pending | 12815 | `T-03060418271` | Leading-zero candidate on the correct feeder | #2858 `T-3060418271` (50.00 kVA, feeder 12815) |
| 87 | pending | 12815 | `T-03060418277` | Leading-zero candidate on the correct feeder | #2859 `T-3060418277` (100.00 kVA, feeder 12815) |
| 88 | pending | 85701 | `T-15101117834` | No registry code match | None |
| 89 | pending | 85701 | `T-15101117836` | No registry code match | None |
| 90 | pending | 12815 | `T-03060418286` | Leading-zero candidate on the correct feeder | #2860 `T-3060418286` (50.00 kVA, feeder 12815) |
| 91 | pending | 85701 | `T-15101117839` | No registry code match | None |
| 92 | pending | 12815 | `T-03110418289` | Leading-zero candidate on the correct feeder | #2861 `T-3110418289` (50.00 kVA, feeder 12815) |
| 93 | pending | 85701 | `T-15101117894` | No registry code match | None |
| 94 | pending | 12815 | `T-03110418312` | Leading-zero candidate on the correct feeder | #2862 `T-3110418312` (50.00 kVA, feeder 12815) |
| 95 | pending | 12815 | `T-03110418317` | Leading-zero candidate on the correct feeder | #2863 `T-3110418317` (100.00 kVA, feeder 12815) |
| 96 | pending | 12815 | `T-03040418219` | Leading-zero candidate on the correct feeder | #2844 `T-3040418219` (100.00 kVA, feeder 12815) |
| 97 | pending | 12815 | `T-03040418230` | Leading-zero candidate on the correct feeder | #2854 `T-3040418230` (50.00 kVA, feeder 12815) |
| 98 | pending | 12815 | `T-03040418252` | Leading-zero candidate on the correct feeder | #2856 `T-3040418252` (50.00 kVA, feeder 12815) |
| 99 | pending | 12819 | `2180621054` | No registry code match | None |
| 100 | pending | 12813 | `17160118450` | No registry code match | None |
| 101 | pending | 85701 | `T-15101117864` | No registry code match | None |
| 102 | pending | 85701 | `T-9021226246` | No registry code match | None |
| 103 | pending | 12815 | `T-03010418194` | Leading-zero candidate on the correct feeder | #2842 `T-3010418194` (100.00 kVA, feeder 12815) |
| 104 | pending | 12815 | `T-03160518083` | Leading-zero candidate on the correct feeder | #2868 `T-3160518083` (50.00 kVA, feeder 12815) |
| 105 | completed | 12815 | `T-03110418325` | Leading-zero candidate on the correct feeder | #2865 `T-3110418325` (100.00 kVA, feeder 12815) |
| 106 | completed | 12815 | `T-03110418330` | Leading-zero candidate on the correct feeder | #2866 `T-3110418330` (25.00 kVA, feeder 12815) |
| 107 | completed | 12815 | `T-03110418338` | Leading-zero candidate on the correct feeder | #2867 `T-3110418338` (25.00 kVA, feeder 12815) |
| 108 | completed | 12815 | `T-03160518087` | Leading-zero candidate on the correct feeder | #2869 `T-3160518087` (100.00 kVA, feeder 12815) |
| 109 | completed | 12815 | `T-03160518096` | Leading-zero candidate on the correct feeder | #2870 `T-3160518096` (25.00 kVA, feeder 12815) |
| 110 | completed | 12815 | `T-03160518109` | Leading-zero candidate on the correct feeder | #2871 `T-3160518109` (100.00 kVA, feeder 12815) |
| 111 | completed | 12815 | `T-03150518035` | Leading-zero candidate on the correct feeder | #2968 `T-3150518035` (50.00 kVA, feeder 12815) |
| 112 | pending | 12815 | `T-3150518041` | No registry code match | None |
| 113 | completed | 12815 | `T-03150518027` | Leading-zero candidate on the correct feeder | #2966 `T-3150518027` (100.00 kVA, feeder 12815) |
| 114 | pending | 12815 | `T-03150518022` | Leading-zero candidate on the correct feeder | #2965 `T-3150518022` (50.00 kVA, feeder 12815) |
| 115 | completed | 12815 | `T-03150518012` | Leading-zero candidate on the correct feeder | #2963 `T-3150518012` (50.00 kVA, feeder 12815) |
| 116 | pending | 12815 | `T-03180518141` | No registry code match | None |
| 117 | pending | 12815 | `T-03180518131` | No registry code match | None |
| 118 | pending | 12803 | `T-18220918302` | No registry code match | None |
| 119 | pending | 12815 | `T-03180518131` | No registry code match | None |
| 120 | pending | 12813 | `17250118689` | No registry code match | None |
| 128 | pending | 85703 | `T-01101117036` | No registry code match | None |
| 129 | pending | 12813 | `10151126224` | No registry code match | None |
| 130 | pending | 12813 | `10151126319` | No registry code match | None |
| 131 | pending | 12813 | `17160118436` | No registry code match | None |
| 132 | pending | 12813 | `17200118515` | No registry code match | None |

Full machine-readable details: [JSON](reconciliation.json), [CSV](reconciliation.csv). Import code columns as **text** in spreadsheet software to preserve leading zeros.
