# NHFR live journey review and continuation plan

Reviewed 5 December 2026 against the public BHW Connect site, after
[PR #655](https://github.com/avincentpatrick/dev_formbuilder_app/pull/655).
This is the current continuation handoff. Planning PR #642 remains unmerged and
historical; its coordinate-first prompt and pending map/list checklist have been
superseded by the user's decision to proceed without exact coordinates and the
[delivered barangay explorer](NHFR_BARANGAY_EXPLORATION.md).

## Completed and checked

- The barangay explorer and linked list are delivered; representative points are
  explicitly not exact facility locations.
- PR #654 fixed Reset retaining list search and was verified live on both routes.
- PR #655 delivered [snapshot-specific records](NHFR_SNAPSHOT_RECORDS.md).
  [Post-merge CI](https://github.com/avincentpatrick/dev_formbuilder_app/actions/runs/47344535800)
  and [deployment](https://github.com/avincentpatrick/dev_formbuilder_app/actions/runs/47350272096)
  passed. The prior live receipt covers catalog and legacy record/reload/return.
- This review followed the live province map's selected municipality into the
  catalog, applied type/ownership and list search, opened a record, reloaded it,
  returned to the filtered list, recovered from an empty search using Reset, and
  returned to the original map selection. All navigation checks passed at 390px.
- Record checks at 320/390/768/1440px found no page overflow and no automated axe
  WCAG A/AA violations within the record section. The 390px record and empty-list
  screenshots were visually inspected. Missing bed capacity and licensing labels
  clearly distinguish missing information from availability or compliance.

These are sampled usability checks, not a national source-accuracy audit or a
complete accessibility certification. No current operations, licences, beds or
exact addresses were independently verified. Public records and screenshots remain
outside git. No production writes or server changes were needed.

## Small improvements from this review

The live phone empty-result view squeezed the search input beside the Search list
button and Clear search link. The footer also said a facility was “listed” when
there were zero search matches, repeating the pre-search inventory count.

The follow-up UI change gives the input its own row in narrow containers, keeps
search controls at least 44px high, and removes the redundant footer count. The
existing matching/loaded status remains authoritative; incomplete-read warnings
and bed-capacity explanations remain. Filtering and navigation contracts are unchanged.
Implementation verification and release status belong in the follow-up PR; this
review's live observations describe the site before those small changes.

## Approved feature follow-up

After the review, the owner requested additional features and approved
[facility comparison](NHFR_FACILITY_COMPARISON.md): two or three facilities within
one municipality, selection retained across filtering/search/paging, a mobile
comparison view and CSV download. Its implementation PR records release status.

## Next priorities

1. **Owner accuracy spot-check.** Jongsky25 or avincent can compare a few familiar
   facilities against the accepted September 2026 source. Note confusing wording
   or source discrepancies privately with the snapshot and full code. Neither
   needs to deploy or change server settings for this review. A present-day change
   is not automatically a correction to a historical snapshot.
2. **Export column clarity — follow-up implemented.** The exploration
   CSV had duplicate `Ownership` headers: one was a record field and one described
   the selected filter. Metadata now uses `Ownership filter`; the record column
   remains `Ownership`. See [export compatibility and verification](NHFR_BARANGAY_EXPLORATION.md#export-ownership-headings).
   The follow-up PR records its release status. This was identified while preparing
   the read-only check; that earlier verification read record columns by position.
3. **History only when source evidence exists.** A second accepted snapshot,
   immutable import manifest, corrected-release policy and explicit code-reuse
   review are prerequisites. Follow the identity limits in
   [the prior source review](NHFR_POST_RELEASE_REVIEW.md#facility-identity-and-source-history).
   Do not infer continuity, closure, aliases or current operating status from names
   or absence in a later export.

Exact coordinates, full historical profiles, contact fields, routing, service
adequacy and new data loads remain deferred. Do not invent a new feature solely
because the current navigation review found no blocker.

## Continuation prompt

> Read apps/bhw-connect/AGENTS.md and the linked working rules, then this review.
> Check current main and release status. Preserve the delivered map/list/record
> contracts and leave PR #642 unmerged. First address concrete owner feedback if
> available. The export ownership-heading fix and the approved facility comparison
> are implemented; check their release receipts before proposing further changes. Keep real source records out of
> git and use synthetic examples for tests. Exact coordinates and historical profiles remain
> deferred. Report which behavior was actually verified live.
