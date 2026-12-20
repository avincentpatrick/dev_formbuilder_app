# LIPH analytics and readability

Phase 0 worksheet, 20 December 2026. New card: Local Investment Plan for Health.

⛔ **Not complete: the source has not been read.** The supplied archive,
`liphis-dataset-20261029-171813.zip`, is password-protected, all 33 files of it. Only the file names
are visible. Every line below marked *expected* is a question for the file, not a finding. No
schema, loader or wording may be built from this page.

Reader question: **What does this LGU plan to invest in health, for which years, and who pays?**

## What the file names show

| Files | What they appear to be (expected) | First question |
| --- | --- | --- |
| `README.md`, `data_dictionary.xlsx`, `manifest.csv` | The extract's own documentation | Issuing office, issuance, coverage, privacy treatment |
| `liph_list`, `liph_details` | The plans and their lines | One row per LGU and plan period? Plan status? |
| `liph_aop_details`, `flat_aop_lines` | Annual operational plan lines, and a flattened copy | Do they hold the same lines? Loading both would double the money. |
| `aop_supplemental` | Supplemental plans | Added to the original or replacing it? |
| `analytics_rollup` | Totals made by the source system | Do they equal the sum of the lines? At what approval status? |
| `ref_funding_source`, `ref_expense_category`, `ref_investment_needs` | Code lists | Full list of payers and their wording |
| `ref_programs`, `ref_subprograms`, `ref_components`, `ppa_lookup` | Programme breakdown | Can one line count under several programmes? |
| `ref_liph_hsa`, `ref_liph_si`, `ref_liph_lhsp` | Plan structure | Meaning of each code |
| `ref_region`, `ref_prov`, `ref_citymun` | Geography | Code series; Maguindanao, Negros Island Region, Manila |
| `liph_aop_monitoring`, `_funding`, `ref_monitoring_*`, `ref_funding_shift_reasons` | Monitoring | Very small files; probably too sparse to publish |
| `*_comments` | Free text | Exclude: may name people |
| `admin_lock_*`, `ref_userlevels` | System administration | Exclude |

## Rules already fixed by the plan

- Planned amounts, never spending. The word "planned" stays beside every amount.
- Plans of different periods are never added together.
- A municipal plan and its province's plan may contain the same money. No roll-up until proved otherwise.
- An LGU without a loaded plan is "no plan loaded", not zero pesos and not "has no plan".
- No per-person amount until a denominator is approved. Population's parent totals are partial.
- The first map shows availability only.
- Only an approved or concurred plan may be released; which status means that is unknown.

## Open

1. An unlocked copy of the extract. (owner)
2. May it be published, at what level of detail, and under what reuse terms? (owner)
3. Everything in the field, unit, denominator, date, geography and state worksheet, once readable.
