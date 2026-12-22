# The card standard

How a dataset added after the first six is built. The first six cards keep their own code and are
frozen by `components/catalog/six-cards-golden.test.tsx`: a change here must not alter them.

1. **Describe it once.** `lib/cards/types.ts` holds `CardDescriptor`. Title, release slug, first line,
   question, levels, limits, method and links live in that object and nowhere else. Add it to `CARDS`.
2. **Read it once.** A reader in `lib/cards/readers.ts` returns a `CardReading`: one true sentence, up to
   three headline figures, the figures, an optional map and a state. Missing is never zero. A level the
   source does not report is "unsupported", with the descriptor's own sentence.
3. **Drawing, export, map and links come with it.** `components/cards/` draws any reading. Every figure has
   Maximize, Present and six export formats through `/api/export/card`.
   Charts are a second view behind a switch: see `CARD_VISUALS.md`.
4. **Release.** A card exists for the public only when its release row is in `dim_dataset` and its slug is
   not in `HIDDEN_RELEASES`. Until an operator loads the file, nothing shows and nothing is counted.

Wording: a figure's title is a question a reader would ask, and its takeaway is one sentence that answers
it. File names, codes and placeholders never reach the page.
