// Meridian icon set — hand-authored line-art glyphs (24×24, stroke-based, no external icon
// dependency so the embeddable guest runtime stays request-free). Each value is SVG path `d`
// data rendered with fill:none / stroke:currentColor by Icon.vue. Add glyphs here as the app needs
// them; keep the geometry simple/technical to match the blueprint concept. See the DSR "Icon System"
// appendix for the sizing + a11y conventions.

export const icons = {
    dashboard: 'M4 4h6v6H4z M14 4h6v6h-6z M4 14h6v6H4z M14 14h6v6h-6z',
    forms: 'M7 3h7l4 4v13a1 1 0 0 1-1 1H7a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1z M14 3v4h4 M9 13h6 M9 17h6',
    submissions:
        'M9 6h11 M9 12h11 M9 18h11 M4.5 6l1 1 2-2 M4.5 12l1 1 2-2 M4.5 18l1 1 2-2',
    settings:
        'M3 6h18 M3 12h18 M3 18h18 M6 6a2 2 0 1 0 4 0a2 2 0 1 0-4 0 M12 12a2 2 0 1 0 4 0a2 2 0 1 0-4 0 M4 18a2 2 0 1 0 4 0a2 2 0 1 0-4 0',
    bell: 'M6 8a6 6 0 1 1 12 0c0 7 3 9 3 9H3s3-2 3-9z M10.5 21a1.5 1.5 0 0 0 3 0',
    menu: 'M4 6h16 M4 12h16 M4 18h16',
    close: 'M6 6l12 12 M18 6l-12 12',
    'chevron-down': 'M6 9l6 6 6-6',
    sun: 'M7 12a5 5 0 1 0 10 0a5 5 0 1 0-10 0 M12 2v2 M12 20v2 M2 12h2 M20 12h2 M4.9 4.9l1.4 1.4 M17.7 17.7l1.4 1.4 M19.1 4.9l-1.4 1.4 M6.3 17.7l-1.4 1.4',
    moon: 'M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z',
    monitor: 'M3 4h18v12H3z M8 20h8 M12 16v4',
    user: 'M8 8a4 4 0 1 0 8 0a4 4 0 1 0-8 0 M4 20c1-4 4-6 8-6s7 2 8 6',
    logout: 'M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4 M16 17l5-5-5-5 M21 12H9',
    feedback: 'M21 15a2 2 0 0 1-2 2H8l-4 4V5a2 2 0 0 1 2-2h13a2 2 0 0 1 2 2z',
    check: 'M5 12l4 4 10-10',
    alert: 'M12 3L2 20h20L12 3z M12 10v5 M12 18v.5',
    info: 'M12 3a9 9 0 1 0 0 18a9 9 0 0 0 0-18 M12 11v5 M12 8v.5',
    shield: 'M12 3l7 3v5c0 5-3 8-7 10-4-2-7-5-7-10V6l7-3z M9 12l2 2 4-4',
    plus: 'M12 5v14 M5 12h14',

    // ── Actions ──────────────────────────────────────────────────────────────
    search: 'M11 4a7 7 0 1 0 0 14a7 7 0 0 0 0-14z M20 20l-4.2-4.2',
    filter: 'M3 5h18 M6 12h12 M10 19h4',
    edit: 'M4 20h4L18 10l-4-4L4 16z M14 6l4 4',
    trash: 'M4 7h16 M9 7V5a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2 M6 7l1 13a1 1 0 0 0 1 1h8a1 1 0 0 0 1-1l1-13 M10 11v6 M14 11v6',
    download: 'M12 4v11 M8 11l4 4 4-4 M4 20h16',
    upload: 'M12 20V9 M8 13l4-4 4 4 M4 4h16',
    'external-link': 'M14 4h6v6 M20 4l-9 9 M18 13v6a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1h6',
    'chevron-right': 'M9 6l6 6-6 6',
    'chevron-left': 'M15 6l-6 6 6 6',
    // M131 — the forms list's folders (filing a form, and the folder caption on its card).
    folder: 'M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z',

    // ── People & places ──────────────────────────────────────────────────────
    users: 'M8 9a3.2 3.2 0 1 0 6.4 0a3.2 3.2 0 1 0-6.4 0 M2.5 20c.8-3.2 2.9-4.8 5.7-4.8s4.9 1.6 5.7 4.8 M17 5.4a3.2 3.2 0 0 1 0 6.2 M18.5 20c-.4-2.1-1.3-3.6-2.7-4.5',
    'user-plus': 'M9 8a4 4 0 1 0 8 0a4 4 0 1 0-8 0 M3 20c.9-3.4 3.3-5.3 6-5.3 M18 13.5v5 M15.5 16h5',
    // I8a — "change this person's role". Same person + badge construction as user-plus above, so the two
    // read as one family in the Members row actions; the badge is a gear rather than a plus because the
    // action re-grades an existing member instead of adding one.
    'user-cog':
        'M9 8a4 4 0 1 0 8 0a4 4 0 1 0-8 0 M3 20c.9-3.4 3.3-5.3 6-5.3 M16.2 16a1.8 1.8 0 1 0 3.6 0a1.8 1.8 0 1 0-3.6 0 M18 12.9v1.3 M18 17.8v1.3 M14.9 16h1.3 M19.8 16h1.3',
    building: 'M4 21h16 M6 21V4h8v17 M14 21V9h4v12 M9 8h2 M9 12h2 M9 16h2',

    // ── Metrics & data ───────────────────────────────────────────────────────
    'trend-up': 'M3 17l6-6 4 4 8-8 M16 7h5v5',
    // The mirror of trend-up, added by H24b1: a period-over-period delta needs both directions, and
    // colour alone must never be what tells them apart (WCAG 1.4.1).
    'trend-down': 'M3 7l6 6 4-4 8 8 M16 17h5v-5',
    activity: 'M3 12h4l2.5 7 4-15 2.5 8H21',
    // H24b2 — the /analytics destination. `activity` is already the Webhooks nav item, and below 1024px
    // the sidebar collapses to icons only, where the glyph is the SOLE signifier: two destinations sharing
    // one mark is a real navigation defect there, not a tidiness question.
    'chart-bar': 'M4 20h16 M7.5 20v-8 M12 20V5 M16.5 20v-5',
    // M236 — the /explore destination. A pie with one slice lifted: beside `chart-bar` in an icons-only
    // sidebar the two must not read as the same page.
    'chart-pie': 'M11 4a8.5 8.5 0 1 0 8.5 8.5H11z M14 3.5V10h6.5A8.5 8.5 0 0 0 14 3.5z',
    inbox: 'M4 13l2.5-8h11L20 13v6H4z M4 13h5a3 3 0 0 0 6 0h5',

    // ── Comms & time ─────────────────────────────────────────────────────────
    mail: 'M3 6h18v12H3z M3 7l9 6 9-6',
    calendar: 'M4 6h16v14H4z M4 10h16 M8 3v4 M16 3v4',
    clock: 'M12 3a9 9 0 1 0 0 18a9 9 0 0 0 0-18z M12 8v4l3 2',

    // ── Builder — reorder / history / duplicate ────────────────────────────────
    grip: 'M9 6h.01 M9 12h.01 M9 18h.01 M15 6h.01 M15 12h.01 M15 18h.01',
    'chevron-up': 'M6 15l6-6 6 6',
    copy: 'M9 9h9a1 1 0 0 1 1 1v9a1 1 0 0 1-1 1H9a1 1 0 0 1-1-1v-9a1 1 0 0 1 1-1z M5 15a1 1 0 0 1-1-1V5a1 1 0 0 1 1-1h9a1 1 0 0 1 1 1',
    undo: 'M9 7L4 12l5 5 M4 12h11a5 5 0 0 1 5 5v1',
    redo: 'M15 7l5 5-5 5 M20 12H9a5 5 0 0 0-5 5v1',

    // ── Builder — field-type category glyphs (palette grouping) ────────────────
    type: 'M4 6V4h16v2 M12 4v16 M9 20h6',
    hash: 'M9 4L7 20 M17 4l-2 16 M4 9h16 M3 15h16',
    list: 'M8 6h13 M8 12h13 M8 18h13 M3.5 6h.01 M3.5 12h.01 M3.5 18h.01',
    'map-pin': 'M12 21c4-4.5 7-7.8 7-11a7 7 0 1 0-14 0c0 3.2 3 6.5 7 11z M9.5 10a2.5 2.5 0 1 0 5 0a2.5 2.5 0 1 0-5 0',
    image: 'M4 5h16v14H4z M8.5 11a1.5 1.5 0 1 0 0-.01 M4 16l5-4 4 3 3-2 4 3',
    layout: 'M4 5h16v14H4z M4 9h16 M10 9v10',
    sliders: 'M4 7h12 M4 12h8 M4 17h14 M18 5v4 M14 10v4 M8 15v4',

    // ── Integrations (H15b) ───────────────────────────────────────────────────
    // A two-pin plug: prongs, body, cord. Deliberately generic rather than a vendor mark — the set is
    // hand-authored line art (see the header), and a brand logo would be neither line art nor ours.
    plug: 'M9 3v5 M15 3v5 M6 8h12v3a6 6 0 0 1-12 0z M12 17v4',
    // The post-submit confirmation message (Increment H6a) — the `feedback` speech bubble with a check
    // inside. Distinct from bare `check`, which the builder's Publish action already owns.
    'message-check': 'M21 15a2 2 0 0 1-2 2H8l-4 4V5a2 2 0 0 1 2-2h13a2 2 0 0 1 2 2z M8.5 10l2.5 2.5 4.5-4.5',

    // ── Custom domains (H22b) ─────────────────────────────────────────────────
    // A globe: circle, equator, and one meridian drawn as opposing arcs. Its OWN glyph rather than a
    // borrowed `external-link` or `building`, because below 1024px the sidebar is icons only and there the
    // mark is the only thing telling this destination apart from Integrations and Scopes.
    globe: 'M12 3a9 9 0 1 0 0 18a9 9 0 1 0 0-18 M3 12h18 M12 3c2.5 2.4 3.8 5.4 3.8 9s-1.3 6.6-3.8 9 M12 3c-2.5 2.4-3.8 5.4-3.8 9s1.3 6.6 3.8 9',

    // ── Share surface (I1) ────────────────────────────────────────────────────
    // Three nodes joined by two edges — the conventional share mark, drawn as a graph so it reads at 16px
    // where a filled arrow would blot. Its own glyph rather than `external-link`: that one means "this
    // navigates away", and the Share toolbar button opens a modal that goes nowhere.
    share: 'M18 8a2.5 2.5 0 1 0 0-5a2.5 2.5 0 0 0 0 5z M6 15a2.5 2.5 0 1 0 0-5a2.5 2.5 0 0 0 0 5z M18 21a2.5 2.5 0 1 0 0-5a2.5 2.5 0 0 0 0 5z M8.2 11.3l7.6-3.8 M8.2 13.2l7.6 3.8',
    // Two chain links at 45°, the standard "copy link" mark. Distinct from `copy` (two stacked sheets),
    // because the share panel puts both on screen at once and they must not read as the same control.
    link: 'M10.5 13.5a4 4 0 0 0 5.7 0l2.8-2.8a4 4 0 1 0-5.7-5.7l-1.4 1.4 M13.5 10.5a4 4 0 0 0-5.7 0l-2.8 2.8a4 4 0 1 0 5.7 5.7l1.4-1.4',
    // A QR code reduced to its three finder patterns plus one data module — the part of a QR a person
    // actually recognises. Not a literal code: at 24×24 real modules would alias into grey mush.
    qr: 'M4 4h6v6H4z M14 4h6v6h-6z M4 14h6v6H4z M14 14h2v2h-2z M18 18h2v2h-2z M14 20h2 M20 14h.01',
    // ── Achievements (K1e) ───────────────────────────────────────────────────
    // A medal: a disc on a ribbon, drawn as a circle plus the two straps folding to a V. Added because the
    // registry had NO award, trophy, medal or star and K1b had to borrow `trend-up` for the badge-earned
    // notification, leaving a note that K1e should come back for this. Registry growth is what DSR
    // Appendix B asks for ("add glyphs to icons.ts as features need them"), so this is conformance rather
    // than a deviation and spends no exceptions-log entry -- the I1 precedent, which added share/link/qr
    // the same way.
    //
    // Its own glyph rather than any of the four near-misses, and each refusal matters below 1024px where
    // the sidebar is icons-only and the mark is the SOLE signifier: `trend-up` means a rising metric (and
    // MdsStatTile spends it on every positive delta, so a nav item wearing it would read as a chart);
    // `check` means done, which is a checklist rather than an achievement; `shield` is the audit ledger's;
    // `activity` is Webhooks'. The ribbon V is the part that survives 16px -- the disc alone would read as
    // `user` with its shoulders cropped.
    award: 'M7 9a5 5 0 1 0 10 0a5 5 0 1 0-10 0 M9.4 13.3L8.5 21l3.5-2.1 3.5 2.1-.9-7.7',

    // ── Help (M162) ───────────────────────────────────────────────────────────
    // The user manual's destination: a circle with a question mark. Its own glyph rather than `info`, which
    // shares the circle but is MdsCallout's "note" mark — a sidebar item wearing it would read as a notice,
    // and the manual's own pages put callouts on screen beside the header icon. The hook and dot are drawn
    // as `info`'s stem and dot are, so the two read as one family without being the same mark.
    help: 'M12 3a9 9 0 1 0 0 18a9 9 0 0 0 0-18 M9.5 9.5a2.5 2.5 0 1 1 3.6 2.24c-.66.33-1.1 1-1.1 1.76v.5 M12 17v.5',

    // ── What's new (M181) ─────────────────────────────────────────────────────────────────────────────────────────
    // The release notes' destination in the sidebar's rail: a four-point spark with a small one beside it — "new",
    // which no glyph above says (`bell` is notifications, `info` the callout's note mark, `award` achievements).
    sparkle: 'M10 3l1.6 4.4L16 9l-4.4 1.6L10 15l-1.6-4.4L4 9l4.4-1.6z M18 14l.8 2.2L21 17l-2.2.8L18 20l-.8-2.2L15 17l2.2-.8z',
} as const;

export type IconName = keyof typeof icons;

/**
 * The few glyphs drawn heavier than the set's 1.5 stroke, and why (DSR "Icon System" appendix).
 *
 * `grip` (M263, `R-56c2127b`): its six dots are zero-length strokes, so a dot is exactly as wide as the stroke — at
 * 1.5 in a 24-unit box that is about 1px at `sm`, which testers could not see (M148's `R-91c1792e`). At 3 a dot is
 * about 2px at `sm` and 2.5px at `md`. It is a weight on the path rather than new geometry, so the builder's two grips,
 * which already stroke their svg at 3 themselves (M150), compute the same 3 and look exactly as before.
 */
export const iconStrokeWidths: Partial<Record<IconName, number>> = {
    grip: 3,
};
