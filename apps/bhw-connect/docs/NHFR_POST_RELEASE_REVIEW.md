# NHFR explorer review and profile readiness

Reviewed 2026-12-04 after the barangay explorer release in PR #643. This follows
[the delivered increment contract](NHFR_BARANGAY_EXPLORATION.md). Exact facility
coordinates remain optional; representative barangay points are sufficient for
the current explorer.

Follow-up implementation: [snapshot-specific facility records](NHFR_SNAPSHOT_RECORDS.md)
documents the delivered read contract and return-to-list behavior (PR #655).
The current continuation plan is in [the live journey review](NHFR_JOURNEY_REVIEW_2026-12-05.md).

## Live review

Read-only checks used the public `https://iconnect.com.de/bhw-connect` pages and
their published downloads. No source records, credentials or live data files are
committed with this review.

| Area code | Review case                                              | Observed result                                                                                      |
| --------- | -------------------------------------------------------- | ---------------------------------------------------------------------------------------------------- |
| `1381300` | Quezon City: large inventory and paginated roster/list   | Complete CSV counts reconcile; unique facility codes; zero-count barangays retained; selection works |
| `1130700` | Davao: facilities without a matched barangay             | Barangay sum plus disclosed unmatched assignments equals the facility download                       |
| `0730600` | Cebu: another large inventory with unmatched assignments | Same reconciliation passes; unmatched records are retained                                           |
| `1380601` | Manila sub-municipality: no usable barangay geometry     | Explicit geometry message; complete roster, facility list and selection remain usable                |
| `1906602` | Jolo: Sulu geography reconciliation                      | Counts, representative points and barangay selection agree                                           |
| `1402706` | Mayoyao: smaller municipality                            | Complete counts and selection agree                                                                  |
| `0102801` | Adams: small roster                                      | Complete counts and selection agree                                                                  |

For all seven areas, the facility CSV contained unique nonempty codes, and its
record count equalled the barangay CSV sum plus disclosed unmatched assignments.
The explorer fit a 390px viewport. Quezon City's catalog view also passed:

- Moving to the second facility-list page while downloads retain the full inventory.
- Combining two facility types with OR, intersecting ownership, and comparing the
  filtered CSV against the same predicates applied to the full public download.
- Selecting a zero-count barangay and receiving no facility records in its CSV
  (the metadata-only row is not counted as a facility).
- XLSX facility rows matching the complete CSV record count.
- Explorer overflow checks at 320, 390, 768 and 1440px.

These are targeted samples, not a national audit. No sampled municipality exceeded
1,000 facilities; retrieval beyond the server page size remains covered by the
synthetic pagination and later-page-failure tests in
[`lib/db/nhfr-reads.test.ts`](../lib/db/nhfr-reads.test.ts). This review did not
independently verify facility operation, source accuracy or current licensing.

## Reproduced issue and fix

Opening a municipality with `facilitySearch=zz-no-match`, then pressing **Reset
map and list filters**, reset the local type/ownership/barangay state but retained
the URL search. The map showed the full inventory while the list still showed no
matches. The matching-facility downloads also retained that search.

Reset now clears the URL search using the existing area route, preserving the
catalog dataset/location scope and scroll position. Local section state resets as
before. Individual **Clear search** behavior remains independent of section
filters. Browser regressions cover both catalog and legacy routes, the URL,
visible list, cleared selections and download query parameters.

## Facility identity and source history

| Existing evidence                                                                                                                              | Safe interpretation                                                                      | Remaining limit                                                                                                        |
| ---------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------- |
| [`fact_nhfr_facility`](../supabase/migrations/20260905090000_fact_nhfr_facility.sql) has `unique (dataset_id, facility_code)`                  | The full registry code identifies a record within one accepted snapshot                  | Does not establish that codes are never reassigned, replaced, merged or split across snapshots                         |
| [`clean_nhfr.py`](../ingestion/clean_nhfr.py) preserves full and short source codes and rejects duplicate full codes                           | Use the full code as text, preserving padding; keep the short form as a source attribute | Do not infer aliases by stripping zeroes, names or location similarity                                                 |
| Dataset slug `nhfr-2026-09` identifies the accepted snapshot                                                                                   | A future record view can use `(dataset slug, full facility code)`                        | The database surrogate row ID is not a public durable identity                                                         |
| [`ingest_nhfr.py`](../ingestion/ingest_nhfr.py) preserves original geography and resolved geography, logs a batch and upserts within a dataset | Source geography can be distinguished from reconciled geography                          | Upserts replace prior field values; facts are not linked to a particular batch; this is not row-level revision history |
| Dataset metadata identifies the source and retrieval date                                                                                      | Display the snapshot and source beside recorded attributes                               | Current ingestion QA does not bind each accepted snapshot to a source-file checksum and transformation version         |

Only one accepted NHFR snapshot is established by the current application
contract. The live sample confirms uniqueness within that snapshot, not stable
identity over time. No second-source match or identity reconciliation was
performed in this review.

## Snapshot record increment — delivered

PR #655 implemented the **snapshot-scoped facility record** contract and was
verified live on 4 December 2026. Items 1–3 below describe that delivered scope;
items 4–5 remain prerequisites for any later historical-profile work:

1. Address records by accepted dataset slug and full facility code. Resolve the
   exact pair and return not-found for an absent record; never substitute a name
   match or silently switch snapshots. Preserve the originating list scope in
   the return link.
2. Limit the first view to already published fields: name, type, ownership,
   barangay, recorded bed capacity, source licensing label and snapshot. Label
   unavailable values explicitly. A representative point is not an address;
   beds are not available beds; licensing text is not a compliance verdict.
3. Keep personal contacts, source email/phone fields and unverified location or
   operating-service claims excluded. Do not expand the public projection merely
   because a field exists in storage.
4. Before adding history or permanent identity links, accept a second snapshot
   with an immutable manifest: source URL, retrieval time, original and cleaned
   file hashes, parser/reconciliation versions, QA totals and acceptance status.
   Link records to that accepted import. Define corrected-release handling so a
   published historical version is not silently overwritten.
5. Compare exact codes across snapshots, flag changed names/geography/type and
   potential code reuse, and review ambiguous aliases explicitly. Absence from a
   later export means “not recorded in that snapshot,” not closure. Never merge
   identities automatically on name or proximity.

Full profiles, source reloads, schema changes, historical trends and identity
aliases were not implemented in this increment. Planning PR #642 remains an
unmerged historical handoff; this review and the delivered contract supersede
its map/list pending-work list.
