# Compare facilities within an accepted snapshot

The owner approved comparison as the next feature on 5 December 2026. This adds
comparison of two or three facilities from the current municipality, using only
the accepted `nhfr-2026-09` snapshot and the existing public record projection.
It does not rank facilities or compare service quality, current availability or
licensing compliance. Exact coordinates and historical profiles remain deferred.

## Selection and navigation

- Catalog and legacy municipality lists offer a Compare checkbox for each record.
  A tray names the selected facilities, including choices hidden by filters/search
  or another list page. Remove individual choices or clear the comparison there.
- Selection belongs to the municipality explorer, so type/ownership/barangay
  changes and list paging do not discard it. At three selections, other choices
  are disabled with a visible explanation. Unsupported source codes are disabled
  with an explicit label rather than allowed to break navigation. Two or three
  enable the comparison link.
- The bounded facility-view context carries the selected full codes through search,
  clear search, record links and comparison returns. New searches reset pagination
  but retain selections. Reset map/list filters also retains comparison choices;
  Clear comparison is the separate action for removing them.
- Selection is local until a list search or navigation serializes the context.
  It is not a permanent shortlist, cross-municipality selection or account setting.
- The comparison URL identifies its snapshot, municipality and ordered full codes.
  Reloading the comparison preserves the selection. Its return link is validated
  with the existing same-municipality catalog/legacy rules and preserves the list
  context supplied by that link. External/cross-area return destinations fall back
  to the municipality list. Source records are never serialized into the URL.

## Read, display and download contract

Both the page and CSV use the same validated selection and exact record reader.
Reject fewer than two, more than three, duplicate or malformed codes, malformed
municipalities and unsupported snapshots before database reads. Preserve full code
padding and selected order. Every record must belong to the requested municipality.
One missing or failed record prevents a partial comparison. The page explains an
invalid/missing selection; read failures offer retry. The CSV returns 400, 404 or
503 respectively and never downloads a partial file.

Compare name, full code, type, ownership, source barangay, recorded beds and the
snapshot licensing label. Missing values follow the record page's disclosures.
Desktop uses a semantic table; phones group by attribute, repeating each facility's
name alongside its value. Source date, retrieval date and interpretation limits
remain visible. Beds are not available capacity, missing licensing is not unlicensed,
and barangays are not exact addresses.

The CSV contains one row per selected record, explicit unique headings and source
context. Positive bed counts use ungrouped numeric text; missing capacities retain
`Not recorded`. All cells are quoted and spreadsheet-formula prefixes escaped.
No contact fields or extra private source attributes are exposed. No schema, source
load, server setting or new dependency is required.

## Verification

Synthetic tests cover bounded selections, exact padded codes/order, cross-area
records, missing/failed reads, safe returns, off-page choices, the fourth-choice
limit, source/missing-value rendering and actual CSV parsing. Browser journeys
exercise both list routes on phones/desktops, three choices through filtering and
empty search, comparison reload/download/return, filter reset and clear comparison.
Implementation PR receipts record builds, full checks, visual/accessibility review
and live verification separately. No live records or screenshots belong in git.
