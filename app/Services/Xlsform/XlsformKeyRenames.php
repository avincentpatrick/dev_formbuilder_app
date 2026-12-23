<?php

declare(strict_types=1);

namespace App\Services\Xlsform;

use App\Services\Expressions\ExpressionKeyRewriter;
use App\Services\Expressions\ExpressionLexer;
use App\Services\Forms\KeyReferenceRewriter;
use App\Services\Templates\TemplateParser;
use App\Services\Xlsform\Dto\FieldSpec;
use App\Services\Xlsform\Dto\SectionSpec;
use App\Services\Xlsform\Dto\ValidationSpec;

/**
 * M282 (`R-c260bb0b`) — when the import renames a name that is not a valid key (`Age` → `age`, `q1-a` → `q1_a`), every
 * `${old}` in the parsed form is re-pointed to `${new}` before the draft is written, so the form publishes without a
 * reference fixed by hand. Before this the references dangled and the publish gates refused them.
 *
 * The sites are the ones {@see KeyReferenceRewriter} covers for stored rows, read here off the parsed specs:
 * - expressions: a section's and a field's `relevantExpression`, a field's `defaultValue` when it is an expression,
 *   `config.calculated_formula`, and each validation row's `expression`;
 * - templates: a field's `label`, `hint` and `placeholder`, a section's `label` and `description`, and their
 *   translations.
 * `XlsformImportRenamedKeyPublishTest` pins the two lists together, so a site added to one reddens there.
 *
 * NOT {@see ExpressionKeyRewriter} or {@see TemplateParser::rewriteKeys()}: both read a key
 * as `[A-Za-z_][A-Za-z0-9_]*`, and an ODK name may hold `-` and `.` — exactly the names the import renames — so
 * `${q1-a}` would not even lex. This reads `${…}` up to its closing brace and keeps their two rules:
 * - in an expression, a quoted string is text, as {@see ExpressionLexer} reads it (no escapes), so `'${a}'` stays;
 * - in a template, `$${` is the escape for a literal `${`, as in {@see TemplateParser}.
 * One pass, left to right: `Age → age` beside `age → age_2` cannot chain.
 */
final class XlsformKeyRenames
{
    /**
     * Rewrite every reference in place and count, per old name, how many were rewritten.
     *
     * @param  list<SectionSpec>  $sections
     * @param  list<FieldSpec>  $fields
     * @param  array<string, string>  $map  old name ⇒ new key
     * @return array<string, int> old name ⇒ references rewritten
     */
    public function carry(array $sections, array $fields, array $map): array
    {
        $counts = array_fill_keys(array_keys($map), 0);

        if ($map === []) {
            return $counts;
        }

        foreach ($sections as $section) {
            $section->relevantExpression = $this->expression($section->relevantExpression, $map, $counts);
            $section->label = $this->template($section->label, $map, $counts) ?? '';
            $section->labelTranslations = $this->translations($section->labelTranslations, $map, $counts);
            $section->description = $this->template($section->description, $map, $counts);
            $section->descriptionTranslations = $this->translations($section->descriptionTranslations, $map, $counts);
        }

        foreach ($fields as $field) {
            $field->relevantExpression = $this->expression($field->relevantExpression, $map, $counts);

            if ($field->defaultValueIsExpression) {
                $field->defaultValue = $this->expression($field->defaultValue, $map, $counts);
            }

            if (isset($field->config['calculated_formula']) && is_string($field->config['calculated_formula'])) {
                $field->config['calculated_formula'] = $this->expression($field->config['calculated_formula'], $map, $counts);
            }

            // A loop, not array_map: an arrow function would count into a copy of $counts.
            foreach ($field->validations as $i => $rule) {
                $field->validations[$i] = $this->validation($rule, $map, $counts);
            }

            $field->label = $this->template($field->label, $map, $counts) ?? '';
            $field->labelTranslations = $this->translations($field->labelTranslations, $map, $counts);
            $field->hint = $this->template($field->hint, $map, $counts);
            $field->hintTranslations = $this->translations($field->hintTranslations, $map, $counts);
            $field->placeholder = $this->template($field->placeholder, $map, $counts);
        }

        return $counts;
    }

    /**
     * The same row with its expression re-pointed, or the row itself when nothing in it changes. A row with no
     * expression (a structured rule) is never rebuilt. A rebuilt row copies every property it has, so a property a
     * later change adds to {@see ValidationSpec} rides along without this file knowing its name.
     *
     * @param  array<string, string>  $map
     * @param  array<string, int>  $counts
     */
    private function validation(ValidationSpec $rule, array $map, array &$counts): ValidationSpec
    {
        $expression = $this->expression($rule->expression, $map, $counts);

        if ($expression === $rule->expression) {
            return $rule;
        }

        return new ValidationSpec(...[...get_object_vars($rule), 'expression' => $expression]);
    }

    /**
     * @param  array<string, string>  $map
     * @param  array<string, int>  $counts
     */
    private function expression(?string $text, array $map, array &$counts): ?string
    {
        return $this->scan($text, $map, $counts, true);
    }

    /**
     * @param  array<string, string>  $map
     * @param  array<string, int>  $counts
     */
    private function template(?string $text, array $map, array &$counts): ?string
    {
        return $this->scan($text, $map, $counts, false);
    }

    /**
     * @param  array<string, mixed>|null  $translations  locale ⇒ text
     * @param  array<string, string>  $map
     * @param  array<string, int>  $counts
     * @return array<string, mixed>|null
     */
    private function translations(?array $translations, array $map, array &$counts): ?array
    {
        if ($translations === null) {
            return null;
        }

        foreach ($translations as $locale => $text) {
            if (is_string($text)) {
                $translations[$locale] = $this->template($text, $map, $counts);
            }
        }

        return $translations;
    }

    /**
     * @param  array<string, string>  $map
     * @param  array<string, int>  $counts
     */
    private function scan(?string $text, array $map, array &$counts, bool $expression): ?string
    {
        if ($text === null || ! str_contains($text, '${')) {
            return $text;
        }

        $out = '';
        $length = strlen($text);
        $i = 0;

        while ($i < $length) {
            $char = $text[$i];

            if ($expression && ($char === "'" || $char === '"')) {
                $close = strpos($text, $char, $i + 1);
                // An unclosed quote runs to the end, as the lexer reads it: nothing after it is a reference.
                $end = $close === false ? $length : $close + 1;
                $out .= substr($text, $i, $end - $i);
                $i = $end;

                continue;
            }

            if (! $expression && $char === '$' && substr($text, $i, 3) === '$${') {
                $out .= '$${';
                $i += 3;

                continue;
            }

            if ($char === '$' && ($text[$i + 1] ?? '') === '{') {
                $close = strpos($text, '}', $i + 2);
                if ($close === false) {
                    $out .= substr($text, $i);

                    break;
                }

                $name = substr($text, $i + 2, $close - $i - 2);
                if (isset($map[$name])) {
                    $out .= '${'.$map[$name].'}';
                    $counts[$name]++;
                } else {
                    $out .= substr($text, $i, $close + 1 - $i);
                }
                $i = $close + 1;

                continue;
            }

            $out .= $char;
            $i++;
        }

        return $out;
    }
}
