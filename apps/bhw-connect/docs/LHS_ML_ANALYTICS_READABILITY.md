# LHS ML analytics and readability

Phase 0 worksheet, 20 December 2026. New card: Local Health Systems Maturity Levels.
Audited from the owner-supplied LHSMLIS extract. This is an assessment: no table, loader,
route or card exists yet. This repository is public and source data never enters it,
so this page holds rules and field meanings only. It gives no result, count of results or
place-level finding.

Reader question: **How mature is the local health system here, and in what year?**
A general reader needs the level and year. An LGU or programme reader needs which of the ten
characteristics hold the level back. An analyst needs the rule that produces the level.

## Accepted source (proposed)

| Item | Record |
| --- | --- |
| Publisher | DOH, Bureau of Local Health Systems Development (BLHSD), LHSMLIS |
| File | `lhsmlis-datasets_2026.zip`, extract of 2026-11-04 10:59 Manila, one-time snapshot of a live system |
| Issuance | DOH AO 2020-0037 and the LHS ML monitoring tool, as named by the extract's own README. The issuance itself has not been read here. |
| Tables to load | `v_summary_status_result`, `v_summary_status`, `general_information_for_monitoring_forms`, `characteristics`, `health_systems_building_blocks`, `v_uhc_is`, `bhw_connect_area_map` (geography only) |
| Proposed release | `lhs-ml-2025`, fiscal year 2025, the newest year with every form tagged Validated |
| Reuse terms | Public display of the results approved by the owner, 20 December 2026. The extract states no licence, so the card cites the source and claims no wider reuse terms. The README marks the submission "[For Review]". |

## Meaning of the level

Each LGU-year has ten characteristic results. Each characteristic carries three flags:
preparatory, organizational and functional achieved. The source's overall result follows this
rule. It was recomputed for every row and agrees everywhere except one row of the 2025 file:

| Source column | Rule found | Plain label (proposed) |
| --- | --- | --- |
| `functional` | All ten characteristics have preparatory, organizational and functional achieved | Functional |
| `organized` | All ten have preparatory and organizational achieved | Organizational |
| `ready_to_integrate` | All ten have preparatory achieved | Preparatory |
| `ongoing` | At least one characteristic has not achieved preparatory | Preparatory level not yet completed |

The weakest characteristic therefore decides the level. That belongs beside the headline.
A row in which all four columns are 0 has **no level**. It is shown as "level not stated by the
source", never recomputed and never counted as the lowest level. The exception is a row whose
characteristic flags skip the organizational step. BLHSD has to rule on it.

## Field worksheet

| Data point / stored field | Meaning, population and public use |
| --- | --- |
| Level (four columns above) | Ordered category per LGU-year. Headline. Labels await BLHSD confirmation because the source says "ready to integrate", not "Preparatory". |
| `fiscal_year` | Year monitored. Distinct from the validation date, which falls early in the following year, and from the extract date. |
| `preparatory_achieved`, `organizational_achieved`, `functional_achieved` | Per characteristic. Detail grid of ten rows. Flags are independent, so a later step can be achieved without an earlier one. Show all three; never reduce them to "highest step". |
| `characteristic_id`, `tool_code`, `characteristic_name` | The ten characteristics, natural source order 1–10. Names in full, codes only in the sources fold. The source spells one "Disaster Risk Deduction Management"; display "Disaster Risk Reduction Management" and note the correction. |
| `health_systems_building_block_id` and name | Six blocks grouping the ten characteristics. Grouping only: the source has no block-level result, so none is calculated. |
| `lgu_type_id` | 1 = province, 2 = highly urbanized or independent component city. |
| `v_uhc_is` | Register of UHC integration sites. The denominator of "of N monitored systems". Coverage is stated as reported / registered; a site absent from a year is "no form for this year", not the lowest level. |
| `review_status_id` | 1 encoding, 2 CHD validation, 3 Central Office validation, 4 validated. Only years in which every included characteristic is 4 may be released. **Fiscal year 2026 is not validated and must not be loaded as a result.** |
| `monitoring_period_date_from`, `_to` | Not displayed. Contains implausible dates for some earlier forms. |
| `date_approved`, `date_validated_1/2`, `date_noted`, signed-form flag | Workflow fields. Not displayed. |
| KRA results (`v_kra_status`, `*_tools`) | Requirements under each step. Not displayed in the first release: some rows are blank or carry two statuses, and they do not reproduce every characteristic flag. Use the source's flags. |
| MOV results (`v_mov_status`, `v_file_repository`) | Evidence-document workflow. Excluded. |
| `KRA 2.4` review (`bhw_connect_lgu_review`, `lhsml_received_bhws`) | Figures BHW Connect itself sent to LHSMLIS. Excluded: republishing them would present our own data as an outside source. |
| `apex_hospitals`, `ordinances`, `interventions`, `priority_areas` | Supporting detail, no approved question. Excluded. |
| `population`, `income_class` in the reference tables | Other vintages of data the site already has. Excluded. |
| `users_summary`, `userlevels`, `offices` | System administration. Excluded. |
| `v_summary_status_dummy`, `*_orig`, `v_count_status*` | Duplicates or working views. Excluded. One view has a row with no year or LGU; the loader must refuse such rows. |

## Geography

| Case | Rule |
| --- | --- |
| Provinces | Source code (3–4 digits) → `provcode` through `bhw_connect_area_map`, then `dim_geo`. |
| Highly urbanized and independent cities | Source city code → seven-digit `citycode`. |
| Negros Occidental, Siquijor, Bacolod | Two regional codes each, old and Negros Island Region. Only the current code exists in `dim_geo`; use it. |
| City of Manila | One record for the city. `dim_geo` has Manila at province node `13806`. Place it there only; never repeat it on the fourteen districts. |
| Maguindanao | The source still has one pre-split record. It cannot be given to Maguindanao del Norte or del Sur. Show it in neither, and say why on both. |
| Cities monitored as their own system | A province's level does not describe an independent city inside it, and the reverse. Say so. |
| Municipalities, component cities, barangays | Unsupported. They inherit no level. |
| Region and national | The source publishes no regional or national level. Show counts of systems at each level, never an "average level". |
| Districts | Unsupported, with the reason shown. |

## States and comparison

Level available; level not stated by the source; registered but no form for the year; not an
integration site; unsupported geography; failed read. Each has its own sentence. None is zero.

Earlier years 2021–2025 are all validated and use the same 72 requirements, so their
definitions are comparable on paper. The number of reporting systems changes from year to year,
so a year-on-year chart must follow the same systems or show coverage beside each year.
Fiscal year 2026 uses a changed requirement set, so it starts a new series until BLHSD says otherwise.

## Supported views

Headline count by level; ordered bar of the four groups (never a pie); ten-characteristic grid
at a place; movement between two validated years for systems in both; map of provinces and
independent cities on the ordered scale with a text legend. No ranking, score or regional average.

## Open before release

1. ~~May it be published?~~ Yes (owner, 20 December 2026).
2. Are the four plain labels right, above all "ready to integrate" = Preparatory? (BLHSD)
3. What level applies when the steps are achieved out of order? (BLHSD)
4. Are validated results final, or can the live system still revise them? (BLHSD)
