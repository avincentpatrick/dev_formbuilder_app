# LGU HSC analytics and readability

Phase 0 worksheet, 20 December 2026. New card: Local Government Unit Health Scorecard.
Audited from the owner-supplied LGU HSC extract. This is an assessment: no table, loader,
route or card exists yet. This repository is public and source data never enters it,
so this page holds rules and field meanings only. It gives no result, count of results or
place-level finding.

Reader question: **How is this LGU doing against the national targets, and in what year?**

## Accepted source (proposed)

| Item | Record |
| --- | --- |
| Publisher | DOH, LGU Health Scorecard information system. The issuing office is not named in the extract. |
| File | `LGU HSC DATASETS AND METADATA.rar`, exported 2026-11-03, with SHA-256 per table |
| Issuance | AO 2021-0002 is recorded in this repository's own notes as current. The extract names no issuance. Confirm. |
| Tables to load | `tbl_indicator_main_data`, `tbl_indicator_main`, `tbl_indicator_list`, `tbl_indicator_accesslevel`, `ref_indicator_category`, `tbl_submitted_scorecard`, `ref_city_2025`, `ref_province_2025` |
| Proposed release | `lgu-hsc-2024`. Submissions for 2024 closed on 2025-12-30. The 2025 profile stays open until 2027-06-30 and is incomplete, so it is provisional and not released. |
| Source date | Value rows for 2024 and 2025 carry no created or updated time. Use the export date and say so. |
| Reuse terms | Public display of the results approved by the owner, 20 December 2026. The extract states no licence, so the card cites the source and claims no wider reuse terms. |

## Findings that change the plan

1. **The source has no rating bands.** It has a baseline and a target. The comparison code
   (`Benchmark::internal`) is mentioned but not supplied. The card shows *met* or *not met* against
   the stated target and invents no colour bands. Whether even that matches the official
   scorecard needs the issuing office's confirmation.
2. **TB case notification cannot be rated.** Its stored target is a placeholder token with a
   number in a different unit from the results, so comparing them would mark almost everyone as met.
   Show the value with no verdict.
3. **Some percentages exceed 100,** a few by a very large factor, because the denominators are
   estimates or the entries are wrong. Show the source value with a plain warning. Never cap it
   silently and never draw it to scale beside ordinary values.
4. **Several topics also appear on the FHSIS card** (immunization, prenatal care, water,
   sanitation). Definitions and dates differ, so the two cards may disagree. Each states its own.

## Field worksheet

| Stored field | Meaning and public use |
| --- | --- |
| `Indicator_Profile_Year` | Reporting year. Not the submission or export year. |
| `Indicator_ID` → `tbl_indicator_main.DataID` | The indicator *as defined for one year*. Not to be confused with `Indicator_Title`, which links to the lasting indicator list. |
| `Indicator_Value` | Text. A number, or a state below. Unit depends on the indicator. |
| `ND` | No data. Shown as "not reported". Never failed, never zero. |
| `NA` | Not applicable. Shown as such and left out of the "of N" count. |
| NULL or empty | Not reported, recorded separately in the loader's report. |
| `WITHHELD_…` markers | Replaced by the exporter (2023 only). Never loaded as text or recovered. |
| `0` and `100` on yes/no indicators | No and yes. Display the words, never "100%". |
| `Target_Value`, `Target_Display` | Calculation target and its display text. They disagree in places; only a plain number in the indicator's own unit is used. |
| `BaseLine_Value`, `BaseLine_Display` | National baseline. Unclear for several indicators; held back from the first release. |
| `Internal_Benchmark_Checking` | Direction: 2 = lower is better, otherwise higher is better. Every 2024 indicator is higher-is-better. The loader refuses a code it does not know. |
| `Indicator_Multiplier`, `Min_/Max_Acceptable_Value`, `Acceptable_Ratio` | Calculation settings, not shown. Stored values are already multiplied. |
| `Indicator_Status` | 1 active, 0 inactive. Inactive indicators are not displayed even when they hold values. |
| `tbl_indicator_accesslevel.UserType` | Which LGU level an indicator applies to: 4 province, 5 highly urbanized or independent city, 6 municipality or component city. A value at a level not listed is not displayed. |
| `Indicator_Category` | The scorecard's own grouping. For 2024 it is the DOH 8-Point Action Agenda plus governance. English wording in full. |
| `DataConsolidation` | Every 2024 indicator is coded 1 ("Province"). Province rows are the source's own; never add or average municipal rows to make or check one. |
| `DataSource` | Who supplies it: 1 LGU, 2 national agency, 3 FHSIS. Shown in the indicator's fold. |
| `ContinuityStatus`, `PreviousIndicatorID` | Year-to-year links. An identical title does not prove an identical definition. |
| `tbl_submitted_scorecard` | Submission list with LGU level and name. Used for level and coverage. Earlier years have duplicate submissions. |
| `tbl_indicator_sub`, `_sub_data` | Numerators, denominators and checklists. Wording is used for definitions. Values are not loaded: they can include small counts of patients. |
| `tbl_infosheet_*` | Demographics, causes of illness and death. Excluded; not scorecard results. |
| DRRM, EMR, stunting, BARMM budget, population, NHTS, IP and GIDA tables | Inputs of other vintages. Excluded. |
| `tbl_indicator_main_excludeloc` | Locations excluded from an indicator, ending at 2022. Not applicable to 2024. |

## The 2024 indicators

| Indicator (short reader label) | Applies to | Unit | Target | Verdict? |
| --- | --- | --- | --- | --- |
| Share of the LGU budget allocated to health | Province, HUC/ICC | % | none stated | Value only |
| Share of the LGU budget allocated to health | Municipality, component city | % | none stated | Value only |
| Health investment plan concurred by the DOH regional office | Province, HUC/ICC | yes/no | Yes | Yes |
| Health investment plan endorsed to the province | Municipality, component city | yes/no | Yes | Yes |
| Working local health board | All | yes/no | Yes | Yes |
| Working local AIDS council | All | yes/no | Yes | Yes |
| Accredited Konsulta providers | All | count | not set | Value only |
| Fully immunized children | All | % | 95 | Yes |
| At least four prenatal check-ups | All | % | 88.2 | Yes |
| Adults risk-assessed with PhilPEN | All | % | 30 | Yes |
| TB cases notified | All | per 100,000 people | placeholder | **Value only** |
| TB treatment success | All | % | 90 | Yes |
| Approved nutrition action plan | All | yes/no | Yes | Yes |
| Nutrition action officer with staff | Province | yes/no | Yes | Yes |
| Nutrition action officer with staff | HUC/ICC, municipality, component city | yes/no | Yes | Yes |
| Households using safely managed drinking water | All | % | 73.62 | Yes |
| Households using safely managed sanitation | All | % | 74.58 | Yes |
| Electronic medical records in use | HUC/ICC, municipality, component city | unclear: holds both small numbers and 100 | none stated | Held back |
| Disaster risk management for health in place | All | yes/no | Yes | Yes |
| Health promotion policies carried out | All | yes/no | Yes | Yes |
| Localized mental health program | All | yes/no | Yes | Yes |
| Full hazard pay and allowances for health workers | All | yes/no | Yes | Yes |
| Working epidemiology and surveillance unit | no level assigned | yes/no | none stated | Held back |
| Physician, nurse and midwife ratios (three) | inactive | ratio | none stated | Not shown |

The headline is "met N of M indicators with a target". M counts only the rateable indicators
that apply to this LGU and were reported. Not-reported ones are counted in the same sentence.
With TB case notification set aside, 15 rateable indicators apply to each LGU level. N is our count, not an
official score, and says so. LGUs are not ranked by it.

## Geography

| Case | Rule |
| --- | --- |
| Cities and municipalities | Nine-digit-series code → current code through `ref_city_2025`, then `dim_geo`. |
| Provinces | `ref_province_2025` returns two or more codes when an independent city was once inside the province. Take the province's own code; refuse an ambiguous match. |
| City of Manila | Province node `13806` only. |
| Cotabato City | `1908703`. Absent from the crosswalk; needs a named mapping. |
| Maguindanao del Norte / del Sur | Separate results in 2024. Source `1538` → `19087`, `1539` → `19088`. The supplied crosswalk gives `1538` a code that does not exist in `dim_geo`. Through 2022 the source code `1538` means undivided Maguindanao, and in 2023 both codes carry the old name, so this mapping must never be applied to those years. |
| Special Geographic Area | Source `1599` → `19999`. Its municipalities `159901`–`159907` map by name to `1999901`–`1999907`. An eighth code, `159908`, has no submission or name in the source and is refused until identified. |
| Region and national | The source has no such rows. Show the number of LGUs meeting each target, by LGU level. Never average the LGU values, and never mix provinces with municipalities. |
| Barangay, district | Unsupported, with the reason shown. |

## States and comparison

Met; not met; reported with no target; not reported; not applicable; withheld; inactive;
unsupported geography; failed read. Colour never carries the state alone.

The indicator set, baselines and targets changed in 2023 (baseline 2023, target 2028). Years up to
2022 are a different series. A 2023 to 2024 comparison is possible only indicator by indicator,
after checking that the definition, unit and target match. The first release shows 2024 alone.
Same-region peers must be of the same LGU level.

## Open before release

1. ~~May it be published?~~ Yes (owner, 20 December 2026).
2. Which office issues it, and is AO 2021-0002 the issuance for 2024? (owner)
3. Is "value reaches the target" the official meaning of met? Are there official bands? (issuing office)
4. What is the true TB case notification target? (issuing office)
5. Are the 2024 results final? The export has no approval status. (issuing office)
6. What unit is the electronic medical records value? (issuing office)
