<?php

declare(strict_types=1);

namespace App\Services\Xlsform;

/**
 * Whether ODK reads an XLSForm `default` cell as a formula or as a literal, and how this product writes and reads
 * one so that both sides mean the same thing (docs/xlsform-interop-spec.md §2; M273, `R-ddbf337d`).
 *
 * A formula Default value is worked out ONCE, when the form opens (`D154`). ODK has the same idea, its dynamic
 * default: pyxform turns a `default` it judges dynamic into a `setvalue` on `odk-instance-first-load` (and
 * `odk-new-repeat` inside a repeat), while a `calculation` on a visible question is recomputed whenever an answer
 * changes, overwriting what the respondent typed. So a formula default goes to `default`, never to `calculation`.
 *
 * ODK decides "dynamic" by pyxform's `utils.default_is_dynamic()` over the lexer in `parsing/expression.py`, ported
 * here exactly from pyxform 5.0.0: a cell is a formula when one of its tokens is a math operator, `|`, a `${…}`
 * reference or a function call — brackets alone are not — except that on a `date`, `dateTime` or geo `type` cell a
 * `-` operator met first makes it a literal. The lexer takes, at each position, the FIRST terminal by priority that
 * matches (Lark's ordered alternation), not the longest. `tests/fixtures/pyxform-dynamic-default.json` is pyxform's
 * own output and pins the port.
 *
 * Two shapes cannot travel as they are, so the export rewrites them and the import undoes the second:
 *  - a formula ODK would read as a literal (`'abc'`, `5 > 3`) is written `concat(…)`; a plain number is the same
 *    value either way and stays as it is;
 *  - a literal ODK would read as a formula (`Mon - Fri`, `a + b`) is written as `concat('…')`, which ODK works out
 *    to the same words; this grammar's strings have no escapes, so an apostrophe is its own `"'"` piece.
 */
final class XlsformDynamicDefault
{
    /** pyxform's tokens that make a default dynamic. `XPATH_PRED` is in its set but names no terminal. */
    private const DYNAMIC = ['OPS_MATH', 'OPS_UNION', 'XPATH_PRED', 'PYXFORM_REF', 'FUNC_CALL'];

    /** The `type` cells on which a `-` is a hyphen, not a minus. */
    private const HYPHEN_TYPES = ['date', 'dateTime', 'geopoint', 'geotrace', 'geoshape'];

    /** @var list<array{0: string, 1: string}>|null pyxform's terminals, highest priority first, as anchored patterns. */
    private static ?array $terminals = null;

    /** Whether ODK works the cell out as a formula on a question of this `type` cell. */
    public static function isDynamic(string $cell, string $type): bool
    {
        if ($cell === '') {
            return false;
        }

        $hyphenType = in_array($type, self::HYPHEN_TYPES, true);
        foreach (self::tokens($cell) as [$name, $value]) {
            if ($hyphenType && $name === 'OPS_MATH' && $value === '-') {
                return false;
            }
            if (in_array($name, self::DYNAMIC, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The cell as pyxform's lexer splits it, each token its terminal's name and its text.
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function tokens(string $cell): array
    {
        $tokens = [];
        $offset = 0;
        $length = strlen($cell);

        while ($offset < $length) {
            $token = null;
            foreach (self::terminals() as [$name, $pattern]) {
                if (preg_match($pattern, $cell, $match, 0, $offset) === 1 && $match[0] !== '') {
                    $token = [$name, $match[0]];
                    break;
                }
            }
            // `OTHER` takes any one character but a line break, which `WHITESPACE` takes; this is only a backstop.
            $token ??= ['OTHER', (string) mb_substr(substr($cell, $offset), 0, 1)];
            $tokens[] = $token;
            $offset += strlen($token[1]);
        }

        return $tokens;
    }

    /** The `default` cell for a question's Default value, written so that ODK fills in what this product would. */
    public static function forExport(string $value, bool $isFormula, string $type): string
    {
        if (! $isFormula) {
            return self::isDynamic($value, $type) ? self::quoted($value) : $value;
        }

        if (self::isDynamic($value, $type)) {
            return $value;
        }

        $number = trim($value);

        return preg_match('/^-?\d+(?:\.\d+)?$/', $number) === 1 ? $number : 'concat('.$value.')';
    }

    /**
     * A `default` cell read back: the value and whether it is a formula. The export's own spelling of a literal ODK
     * would misread — `concat` of quoted pieces that join into such a literal — comes back as that literal.
     *
     * @return array{0: string, 1: bool}
     */
    public static function fromImport(string $cell, string $type): array
    {
        if (! self::isDynamic($cell, $type)) {
            return [$cell, false];
        }

        $literal = self::unquoted($cell);
        if ($literal !== null && self::isDynamic($literal, $type)) {
            return [$literal, false];
        }

        return [$cell, true];
    }

    /** `concat()` of the text's pieces, each a quoted string, an apostrophe quoted on its own. */
    private static function quoted(string $text): string
    {
        $pieces = [];
        foreach (preg_split("/(')/", $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $piece) {
            $pieces[] = $piece === "'" ? "\"'\"" : "'".$piece."'";
        }

        return 'concat('.implode(', ', $pieces).')';
    }

    /** The text a `concat()` of nothing but quoted strings joins into, or null for any other cell. */
    private static function unquoted(string $cell): ?string
    {
        $string = '\'[^\']*\'|"[^"]*"';
        if (preg_match('/^\s*concat\(\s*((?:'.$string.')(?:\s*,\s*(?:'.$string.'))*)\s*\)\s*$/u', $cell, $call) !== 1) {
            return null;
        }

        preg_match_all('/\'([^\']*)\'|"([^"]*)"/u', $call[1], $strings, PREG_SET_ORDER);

        return implode('', array_map(static fn (array $string): string => $string[2] ?? $string[1] ?? '', $strings));
    }

    /**
     * pyxform 5.0.0's terminals in Lark's order (priority 25 down to 0), each anchored at the offset. PHP's `u` also
     * turns on PCRE2's Unicode classes, so `\d` and `\s` mean what Python's `re` makes them mean (`١٢` is a NUMBER).
     *
     * @return list<array{0: string, 1: string}>
     */
    private static function terminals(): array
    {
        if (self::$terminals !== null) {
            return self::$terminals;
        }

        $start = '(?:[A-Z]|_|[a-z]|[\x{C0}-\x{D6}]|[\x{D8}-\x{F6}]|[\x{F8}-\x{2FF}]|[\x{370}-\x{37D}]|[\x{37F}-\x{1FFF}]'
            .'|[\x{200C}-\x{200D}]|[\x{2070}-\x{218F}]|[\x{2C00}-\x{2FEF}]|[\x{3001}-\x{D7FF}]|[\x{F900}-\x{FDCF}]'
            .'|[\x{FDF0}-\x{FFFD}]|[\x{10000}-\x{EFFFF}])';
        $ncname = $start.'(?:'.$start.'|[\-.0-9\x{B7}\x{300}-\x{36F}\x{203F}-\x{2040}])*';
        $ncnameNs = $ncname.'(?:\:'.$ncname.')?';
        $date = '-?\d{4}-\d{2}-\d{2}';
        $time = '\d{2}:\d{2}:\d{2}(\.\s+)?(((\+|\-)\d{2}:\d{2})|Z)?';

        $rules = [
            'DATETIME' => $date.'T'.$time,
            'DATE' => $date,
            'TIME' => $time,
            'NUMBER' => '-?\d+\.\d*|-?\.\d+|-?\d+',
            'OPS_MATH' => '[\*\+\-]| mod | div ',
            'OPS_COMP' => '\=|\!\=|\<|\>|\<=|>=',
            'OPS_BOOL' => ' and | or ',
            'OPS_UNION' => '\|',
            'OPEN_PAREN' => '\(',
            'CLOSE_PAREN' => '\)',
            'BRACKET' => '[\[\{\}]',
            'PARENT_REF' => '\.\.',
            'SELF_REF' => '\.',
            'PATH_SEP' => '\/',
            'SYSTEM_LITERAL' => '"[^"]*"|\'[^\']*\'',
            'COMMA' => ',',
            'WHITESPACE' => '\s+',
            'PYXFORM_REF' => '\$\{(?:last-saved#)?'.$ncname.'\}',
            'FUNC_CALL' => $ncnameNs.'\(',
            'XPATH_PRED_START' => $ncnameNs.'\[',
            'XPATH_PRED_END' => '\]',
            'URI_SCHEME' => $ncname.':\/\/',
            'NAME' => $ncnameNs,
            'PYXFORM_REF_START' => '\$\{',
            'PYXFORM_REF_END' => '\}',
            'OTHER' => '.+?',
        ];

        $terminals = [];
        foreach ($rules as $name => $rule) {
            $terminals[] = [$name, '/\G(?:'.$rule.')/u'];
        }

        return self::$terminals = $terminals;
    }
}
