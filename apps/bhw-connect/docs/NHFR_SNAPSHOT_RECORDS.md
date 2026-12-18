# Facility records within an accepted snapshot

This increment implements the next step from [the post-release review](NHFR_POST_RELEASE_REVIEW.md).
A record is addressed by `/facilities/records/<dataset-slug>/<full-facility-code>`.
Only the accepted `nhfr-2026-09` snapshot is supported. This is not a permanent
facility identity or a historical profile.

## Read and display contract

- Require the exact accepted slug with published metadata, then query the exact
  `(dataset_id, facility_code)` pair through the existing anonymous public reader.
  Never look up by name, trim padding or substitute another snapshot.
- Display the already published name, type, ownership, barangay, recorded beds and
  source licensing label, plus full code, municipality and source/snapshot notes.
  No contact fields, service claims, precise coordinates or personal records are
  added to the projection. No schema or ingestion changes are needed.
- Unsupported snapshots and absent records use the record not-found view. Failed
  metadata/record reads and duplicate/inconsistent results use the retryable error
  view; they are not reported as absent records.
- Zero/nonpositive bed capacity is “Not recorded,” not available capacity. Blank
  barangay is “Not stated.” Missing licensing status is not unlicensed; the label
  is explicitly tied to the historical snapshot, not current compliance.
- The record is server-rendered. List links have prefetch disabled so a large
  inventory does not trigger a read for every visible record before selection.

## Return navigation

Both mobile cards and desktop rows link to the same record. Each link carries
bounded navigation context: catalog/legacy municipality route, validated NHFR map
return context, facility search, type/ownership filters, selected barangay,
barangay search/order/page and facility sort/page. No source record is placed in
that context.

The record reconstructs only a same-municipality NHFR catalog or legacy list URL,
stripping unrelated parameters. External, malformed and cross-area destinations
fall back to the record's municipality list. This return context never scopes the
record query. Reloading a record retains its return link; returning to the list
restores the section state. New list searches reset list pagination while retaining
section filters and sorting. Reset clears restored navigation state as well as
list search. Other figure cards retain their independent scope.

## Verification

Unit tests cover exact snapshot/code lookup, published metadata, absent versus
failed reads, public field projection, unsafe return destinations, filter
round-trips, padded codes and later-page return links. Rendering tests cover source
notes and missing-value disclosures. Browser tests cover catalog and legacy
list → record → reload → list journeys on phone and desktop, filter restoration,
reset after return, direct links, unmatched barangays and unsupported/missing records.

CI/build and live verification evidence belongs in the implementation PR. No live
source records or screenshots are committed. Full profiles, cross-snapshot aliases,
operational status and exact facility locations remain deferred.

Follow-up: [facility comparison](NHFR_FACILITY_COMPARISON.md) reuses this exact
record reader and public projection for up to three choices in one municipality.
