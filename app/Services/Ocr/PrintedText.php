<?php

declare(strict_types=1);

namespace App\Services\Ocr;

/**
 * The printed text that can sit inside ONE question's region, by where the paper sets it (M285, `R-23f29a9e`).
 *
 * A region is every line between a question's label and the next question's, so besides what was written it holds what the
 * paper printed there: the question's hint, above its answer; the notes after it, the next section's heading and
 * description, and on the last question the footer, below its answer. Until M285 the reader had only the strings, so a
 * written answer that repeated a run of printed words ("THIS FORM", above a footer that says "Scans of this form…") read as
 * printed text and the question as blank. A phone photo carries no printed coordinates, so the place known here is the
 * printed ORDER: {@see OcrAnswerReader} takes the text above from the top of the region down and the text below from the
 * bottom up, each printed word at most once, so the copy it takes is the one the paper set, and a second copy is an answer.
 *
 * Every string is in {@see OcrText::normal()} form.
 */
final readonly class PrintedText
{
    /**
     * @param  list<list<string>>  $above  set between the question's label and its answer, in printed order: its hint. Each entry
     *                                     is the alternatives a sheet carries one of.
     * @param  list<list<string>>  $below  set after its answer, in printed order: notes, the next section's heading and
     *                                     description, the footer. Each entry is the alternatives a sheet carries one of: the
     *                                     footer's three scanning sentences are one entry, because the paper outlives the
     *                                     form's scanning setting.
     * @param  list<string>  $anywhere  printed text whose place in the region is not known, dropped wherever it is.
     */
    public function __construct(
        public array $above,
        public array $below,
        public array $anywhere,
    ) {}

    /**
     * Every string dropped wherever it is, the rule before M285. Kept for a region the next question was not found in: it
     * then runs on through that question's label, hint and answer, so where each printed line sits in it is not known.
     *
     * @param  list<string>  $printed
     */
    public static function anywhere(array $printed): self
    {
        return new self([], [], $printed);
    }
}
