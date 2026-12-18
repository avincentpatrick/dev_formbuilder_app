<?php

declare(strict_types=1);

namespace App\Services\Expressions;

use App\Enums\ComparisonOperator;
use App\Enums\ExpressionKind;
use App\Enums\LogicOperator;
use App\Exceptions\Expressions\ExpressionSyntaxException;
use App\Services\Expressions\Ast\ArithmeticNode;
use App\Services\Expressions\Ast\CellReferenceNode;
use App\Services\Expressions\Ast\ComparisonNode;
use App\Services\Expressions\Ast\FieldReferenceNode;
use App\Services\Expressions\Ast\FunctionCallNode;
use App\Services\Expressions\Ast\LiteralNode;
use App\Services\Expressions\Ast\LogicalNode;
use App\Services\Expressions\Ast\Node;
use App\Services\Expressions\Ast\NotNode;
use App\Services\Expressions\Ast\RowCellReferenceNode;
use App\Services\Expressions\Ast\SelfReferenceNode;

/**
 * Recursive-descent parser: Token[] → AST (technical-architecture.md §4.3 §3). Precedence, lowest→highest
 * (grammar v2.0 / Increment G3 inserts the two arithmetic tiers + unary minus below comparison):
 *
 *   `or` < `and` < `not(…)` < comparison (`= != > < >= <=`, non-associative — a single comparator, no
 *   chaining) < additive (`+ -`, left-assoc) < multiplicative (`* /`, left-assoc) < unary `-` < primary.
 *
 * Enforces operand result-kind typing (a Boolean-kind node — a nested comparison, and/or, not, or a
 * membership predicate — is rejected as a comparison / arithmetic operand or a `selected()` first argument,
 * §3) and an anti-DoS parse-depth cap. Parses are memoised in a bounded LRU keyed by source string — sound
 * because a published version is immutable so an expression's parse never changes (§9).
 */
final class ExpressionParser
{
    private const MAX_PARSE_DEPTH = 64;

    private const MAX_MEMO_ENTRIES = 1000;

    /** @var list<Token> */
    private array $tokens = [];

    private int $pos = 0;

    private int $depth = 0;

    /** @var array<string, Node> */
    private array $memo = [];

    public function __construct(
        private readonly ExpressionLexer $lexer,
        private readonly FunctionRegistry $functions,
    ) {}

    /** @throws ExpressionSyntaxException */
    public function parse(string $expression): Node
    {
        return $this->parseWithKey($expression, $expression);
    }

    /** Same, memo key namespaced by form_version_id (for telemetry/clarity; parsing is pure). */
    public function parseForVersion(string $formVersionId, string $expression): Node
    {
        return $this->parseWithKey($formVersionId."\0".$expression, $expression);
    }

    /**
     * Publish-time integrity checks over an already-parsed AST (never at submission time, where an
     * unknown key → EMPTY and an unset self → EMPTY, without throwing):
     *  - every `${key}` must be a known field key of the version being published;
     *  - a `.` self-reference is legal only in a constraint;
     *  - M246: a cell `${key.row.col}` must name a known key (whether that key is a grid with that row and column is
     *    the publish gate's, which knows the field types); a row-relative `${.col}` is legal only where `$rowScope`
     *    says so — a grid column's own rules.
     *
     * @param  array<string, bool>  $knownKeys
     *
     * @throws ExpressionSyntaxException
     */
    public function assertReferencesResolve(Node $node, array $knownKeys, ExpressionKind $kind, ?string $fieldKey = null, bool $rowScope = false): void
    {
        if ($node instanceof FieldReferenceNode || $node instanceof CellReferenceNode) {
            if (! array_key_exists($node->key, $knownKeys)) {
                throw ExpressionSyntaxException::unknownFieldReference($node->key, $fieldKey);
            }

            return;
        }

        if ($node instanceof RowCellReferenceNode) {
            if (! $rowScope) {
                throw ExpressionSyntaxException::rowReferenceOutsideGridColumn($node->column, $fieldKey);
            }

            return;
        }

        if ($node instanceof SelfReferenceNode) {
            if ($kind !== ExpressionKind::Constraint) {
                throw ExpressionSyntaxException::selfReferenceInNonConstraint($fieldKey);
            }

            return;
        }

        if ($node instanceof ComparisonNode || $node instanceof ArithmeticNode) {
            $this->assertReferencesResolve($node->left, $knownKeys, $kind, $fieldKey, $rowScope);
            $this->assertReferencesResolve($node->right, $knownKeys, $kind, $fieldKey, $rowScope);

            return;
        }

        if ($node instanceof LogicalNode) {
            $this->assertReferencesResolve($node->left, $knownKeys, $kind, $fieldKey, $rowScope);
            $this->assertReferencesResolve($node->right, $knownKeys, $kind, $fieldKey, $rowScope);

            return;
        }

        if ($node instanceof NotNode) {
            $this->assertReferencesResolve($node->operand, $knownKeys, $kind, $fieldKey, $rowScope);

            return;
        }

        if ($node instanceof FunctionCallNode) {
            foreach ($node->args as $arg) {
                $this->assertReferencesResolve($arg, $knownKeys, $kind, $fieldKey, $rowScope);
            }
        }
    }

    /**
     * Every distinct `${key}` field reference in an AST, in first-seen order (Increment G4b). Used by the
     * publish gate to reject an expression that references a composite (grid) field — a value shape that has
     * no valid scalar use and would drift between the PHP and TS engines.
     *
     * @return list<string>
     */
    public function referencedKeys(Node $node): array
    {
        /** @var array<string, true> $seen */
        $seen = [];
        $this->collectReferences($node, $seen);

        return array_keys($seen);
    }

    /**
     * M246: every distinct key an AST names as a WHOLE question — `${key}`, never a cell's grid. The publish gate refuses a
     * bare reference to a grid through this, while a cell `${grid.row.col}` is judged on its own.
     *
     * @return list<string>
     */
    public function referencedFieldKeys(Node $node): array
    {
        /** @var list<string> $keys */
        $keys = [];
        $this->walk($node, static function (Node $n) use (&$keys): void {
            if ($n instanceof FieldReferenceNode && ! in_array($n->key, $keys, true)) {
                $keys[] = $n->key;
            }
        });

        return $keys;
    }

    /**
     * M246: every distinct grid cell an AST names, in first-seen order — `${key.row.col}` and `${key.row}`. Each key is
     * also in {@see referencedKeys()}, so what depends on what (calculation order, renames, the step graph) is unchanged.
     *
     * @return list<CellReferenceNode>
     */
    public function referencedCells(Node $node): array
    {
        /** @var array<string, CellReferenceNode> $cells */
        $cells = [];
        $this->walk($node, static function (Node $n) use (&$cells): void {
            if ($n instanceof CellReferenceNode) {
                $cells[$n->path()] ??= $n;
            }
        });

        return array_values($cells);
    }

    /**
     * M246: every distinct column a row-relative `${.col}` names, in first-seen order.
     *
     * @return list<string>
     */
    public function referencedRowColumns(Node $node): array
    {
        /** @var list<string> $columns */
        $columns = [];
        $this->walk($node, static function (Node $n) use (&$columns): void {
            if ($n instanceof RowCellReferenceNode && ! in_array($n->column, $columns, true)) {
                $columns[] = $n->column;
            }
        });

        return $columns;
    }

    /** @param  callable(Node): void  $visit */
    private function walk(Node $node, callable $visit): void
    {
        $visit($node);

        if ($node instanceof ComparisonNode || $node instanceof ArithmeticNode || $node instanceof LogicalNode) {
            $this->walk($node->left, $visit);
            $this->walk($node->right, $visit);

            return;
        }

        if ($node instanceof NotNode) {
            $this->walk($node->operand, $visit);

            return;
        }

        if ($node instanceof FunctionCallNode) {
            foreach ($node->args as $arg) {
                $this->walk($arg, $visit);
            }
        }
    }

    /** @param  array<string, true>  $seen */
    private function collectReferences(Node $node, array &$seen): void
    {
        // M246: a cell names its grid's key, so everything keyed on what an expression depends on sees the grid.
        if ($node instanceof FieldReferenceNode || $node instanceof CellReferenceNode) {
            $seen[$node->key] = true;

            return;
        }

        if ($node instanceof ComparisonNode || $node instanceof ArithmeticNode || $node instanceof LogicalNode) {
            $this->collectReferences($node->left, $seen);
            $this->collectReferences($node->right, $seen);

            return;
        }

        if ($node instanceof NotNode) {
            $this->collectReferences($node->operand, $seen);

            return;
        }

        if ($node instanceof FunctionCallNode) {
            foreach ($node->args as $arg) {
                $this->collectReferences($arg, $seen);
            }
        }
    }

    private function parseWithKey(string $memoKey, string $source): Node
    {
        if (array_key_exists($memoKey, $this->memo)) {
            $node = $this->memo[$memoKey];
            unset($this->memo[$memoKey]);
            $this->memo[$memoKey] = $node; // LRU touch: move to most-recent

            return $node;
        }

        $this->tokens = $this->lexer->tokenize($source);
        $this->pos = 0;
        $this->depth = 0;

        $ast = $this->parseExpr();
        $this->expect(TokenType::Eof); // trailing tokens (e.g. a chained comparison) are unexpected

        return $this->remember($memoKey, $ast);
    }

    private function remember(string $key, Node $node): Node
    {
        $this->memo[$key] = $node;

        if (count($this->memo) > self::MAX_MEMO_ENTRIES) {
            array_shift($this->memo); // evict least-recently-used
        }

        return $node;
    }

    private function parseExpr(): Node
    {
        return $this->parseOr();
    }

    private function parseOr(): Node
    {
        $left = $this->parseAnd();

        while ($this->isWord('or')) {
            $this->advance();
            $left = new LogicalNode(LogicOperator::Or, $left, $this->parseAnd());
        }

        return $left;
    }

    private function parseAnd(): Node
    {
        $left = $this->parseNot();

        while ($this->isWord('and')) {
            $this->advance();
            $left = new LogicalNode(LogicOperator::And, $left, $this->parseNot());
        }

        return $left;
    }

    private function parseNot(): Node
    {
        if (! $this->isWord('not')) {
            return $this->parseComparison();
        }

        $this->advance(); // 'not'

        if (! $this->check(TokenType::LParen)) {
            throw $this->unexpected();
        }

        $this->descend();
        $this->advance(); // '('
        $inner = $this->parseExpr();
        $this->expect(TokenType::RParen);
        $this->ascend();

        return new NotNode($inner);
    }

    private function parseComparison(): Node
    {
        $left = $this->parseAdditive();

        $op = match ($this->peek()->type) {
            TokenType::Eq => ComparisonOperator::Eq,
            TokenType::Neq => ComparisonOperator::Neq,
            TokenType::Gt => ComparisonOperator::Gt,
            TokenType::Lt => ComparisonOperator::Lt,
            TokenType::Gte => ComparisonOperator::Gte,
            TokenType::Lte => ComparisonOperator::Lte,
            default => null,
        };

        if ($op === null) {
            return $left;
        }

        $this->advance();
        $right = $this->parseAdditive();

        if ($left->kind() !== NodeKind::Value || $right->kind() !== NodeKind::Value) {
            throw ExpressionSyntaxException::nonValueOperand('a comparison operand');
        }

        return new ComparisonNode($op, $left, $right);
    }

    /** `+`/`-`, left-associative; below comparison, above `*`/`/`. */
    private function parseAdditive(): Node
    {
        $left = $this->parseMultiplicative();

        while ($this->check(TokenType::Plus) || $this->check(TokenType::Minus)) {
            $op = $this->advance()->type === TokenType::Plus ? ArithmeticOperator::Add : ArithmeticOperator::Sub;
            $right = $this->parseMultiplicative();
            $left = $this->arithmetic($op, $left, $right);
        }

        return $left;
    }

    /** `*`/`/`, left-associative; above `+`/`-`, below unary minus. */
    private function parseMultiplicative(): Node
    {
        $left = $this->parseUnary();

        while ($this->check(TokenType::Star) || $this->check(TokenType::Slash)) {
            $op = $this->advance()->type === TokenType::Star ? ArithmeticOperator::Mul : ArithmeticOperator::Div;
            $right = $this->parseUnary();
            $left = $this->arithmetic($op, $left, $right);
        }

        return $left;
    }

    /**
     * Unary minus. `-<number>` folds to a negative Number literal (byte-compatible with grammar v1.0, where
     * that was the only use of `-`); `-<operand>` for any other Value-kind operand lowers to `0 - operand`.
     */
    private function parseUnary(): Node
    {
        if ($this->check(TokenType::Minus)) {
            $this->advance();

            if ($this->check(TokenType::Number)) {
                $number = $this->advance();

                return new LiteralNode(LiteralKind::Number, -1.0 * (float) $number->lexeme);
            }

            $operand = $this->parseUnary();

            if ($operand->kind() !== NodeKind::Value) {
                throw ExpressionSyntaxException::nonValueOperand('an arithmetic operand');
            }

            return new ArithmeticNode(ArithmeticOperator::Sub, new LiteralNode(LiteralKind::Number, 0.0), $operand);
        }

        return $this->parsePrimary();
    }

    private function arithmetic(ArithmeticOperator $op, Node $left, Node $right): ArithmeticNode
    {
        if ($left->kind() !== NodeKind::Value || $right->kind() !== NodeKind::Value) {
            throw ExpressionSyntaxException::nonValueOperand('an arithmetic operand');
        }

        return new ArithmeticNode($op, $left, $right);
    }

    private function parsePrimary(): Node
    {
        $token = $this->peek();

        if ($token->type === TokenType::LParen) {
            $this->descend();
            $this->advance();
            $inner = $this->parseExpr();
            $this->expect(TokenType::RParen);
            $this->ascend();

            return $inner;
        }

        if ($token->type === TokenType::Word) {
            return $this->parseWordOperand($token);
        }

        if ($token->type === TokenType::FieldRef) {
            $this->advance();

            return new FieldReferenceNode($token->lexeme);
        }

        // M246: `key.row.col` / `key.row` — the lexer has already proved the shape, so the split cannot misread.
        if ($token->type === TokenType::CellRef) {
            $this->advance();
            $parts = explode('.', $token->lexeme);

            return new CellReferenceNode($parts[0], $parts[1] ?? '', $parts[2] ?? null);
        }

        if ($token->type === TokenType::RowCellRef) {
            $this->advance();

            return new RowCellReferenceNode(substr($token->lexeme, 1));
        }

        if ($token->type === TokenType::SelfRef) {
            $this->advance();

            return new SelfReferenceNode;
        }

        if ($token->type === TokenType::Number) {
            $this->advance();

            return new LiteralNode(LiteralKind::Number, (float) $token->lexeme);
        }

        if ($token->type === TokenType::String) {
            $this->advance();

            return new LiteralNode(LiteralKind::String, $token->lexeme);
        }

        throw $this->unexpected();
    }

    private function parseWordOperand(Token $token): Node
    {
        $followedByCall = $this->tokens[$this->pos + 1]->type === TokenType::LParen;

        if (! $followedByCall) {
            throw $this->unexpected(); // a bare word is never a valid operand
        }

        if (! $this->functions->isPublic($token->lexeme)) {
            throw ExpressionSyntaxException::unknownFunction($token->lexeme);
        }

        // `selected` keeps its bespoke shape (arg1 must be a string LITERAL); every other library function
        // takes full-expression arguments validated generically below.
        return $token->lexeme === 'selected'
            ? $this->parseSelected()
            : $this->parseCall($token->lexeme);
    }

    private function parseSelected(): Node
    {
        $this->descend();
        $this->advance(); // 'selected'
        $this->advance(); // '('

        $first = $this->parseExpr();

        if ($first->kind() !== NodeKind::Value) {
            throw ExpressionSyntaxException::nonValueOperand('a selected() argument');
        }

        if (! $this->check(TokenType::Comma)) {
            throw ExpressionSyntaxException::arityMismatch('selected', 2, 1);
        }
        $this->advance(); // ','

        if (! $this->check(TokenType::String)) {
            throw $this->unexpected(); // the value argument must be a string literal
        }
        $literal = $this->advance();
        $second = new LiteralNode(LiteralKind::String, $literal->lexeme);

        if ($this->check(TokenType::Comma)) {
            throw ExpressionSyntaxException::arityMismatch('selected', 2, 3);
        }

        $this->expect(TokenType::RParen);
        $this->ascend();

        return new FunctionCallNode('selected', [$first, $second]);
    }

    /**
     * The general library-function call `name(arg, …)` (grammar v2.0). Each argument is a full expression;
     * the arity is checked against {@see FunctionRegistry}, then per-function operand-kind rules are applied
     * ({@see validateCallArgs}). `today()`/`now()` take no arguments.
     */
    private function parseCall(string $name): Node
    {
        $this->descend();
        $this->advance(); // name
        $this->advance(); // '('

        /** @var list<Node> $args */
        $args = [];
        if (! $this->check(TokenType::RParen)) {
            $args[] = $this->parseExpr();
            while ($this->check(TokenType::Comma)) {
                $this->advance();
                $args[] = $this->parseExpr();
            }
        }

        $this->expect(TokenType::RParen);
        $this->ascend();

        // M180: an arity is a range — `sum` and `concat` take any number from one.
        [$min, $max] = $this->functions->arity($name) ?? [count($args), count($args)];
        if (count($args) < $min || ($max !== null && count($args) > $max)) {
            throw $max === $min
                ? ExpressionSyntaxException::arityMismatch($name, $min, count($args))
                : ExpressionSyntaxException::arityAtLeast($name, $min, count($args));
        }

        $this->validateCallArgs($name, $args);

        return new FunctionCallNode($name, $args);
    }

    /**
     * Per-function operand typing (§3): `if`'s condition is any kind (coerced with toBool) but its two
     * branches must be Value-kind; `count`/`int` take one Value-kind operand; `today`/`now` take none.
     *
     * @param  list<Node>  $args
     */
    private function validateCallArgs(string $name, array $args): void
    {
        if ($name === 'if') {
            $this->requireValueOperand($args[1], 'an if() branch');
            $this->requireValueOperand($args[2], 'an if() branch');
        } elseif ($name === 'count') {
            $this->requireValueOperand($args[0], 'a count() argument');
        } elseif ($name === 'int') {
            $this->requireValueOperand($args[0], 'an int() argument');
        } elseif ($name === 'date_diff' || $name === 'date_add') {
            // M180: `date_diff(start, end, unit)` and `date_add(date, n, unit)` — the unit is a fixed word.
            $this->requireValueOperand($args[0], "a {$name}() argument");
            $this->requireValueOperand($args[1], "a {$name}() argument");
            $this->requireUnit($name, $args[2]);
        } elseif ($name === 'age') {
            $this->requireValueOperand($args[0], 'an age() argument');
        } elseif ($name === 'round') {
            // M180: `round(n, places)` — the places are a fixed whole number, 0 to 10.
            $this->requireValueOperand($args[0], 'a round() argument');
            $this->requirePlaces($args[1]);
        } elseif ($name === 'sum' || $name === 'coalesce' || $name === 'concat') {
            foreach ($args as $arg) {
                $this->requireValueOperand($arg, "a {$name}() argument");
            }
        }
    }

    /** M180: a date function's unit must be one of {@see DateMath::UNITS}, written as a quoted word. */
    private function requireUnit(string $name, Node $node): void
    {
        if (! $node instanceof LiteralNode || ! $node->isStringLiteral() || ! in_array($node->value, DateMath::UNITS, true)) {
            throw ExpressionSyntaxException::invalidArgument($name, "takes its unit as one of 'years', 'months', 'weeks', 'days', 'hours' or 'minutes'.");
        }
    }

    /** M180: `round()`'s decimal places must be a written whole number from 0 to {@see Rounding::MAX_PLACES}. */
    private function requirePlaces(Node $node): void
    {
        if (! $node instanceof LiteralNode || $node->isStringLiteral() || ! is_float($node->value)
            || floor($node->value) !== $node->value || $node->value < 0 || $node->value > Rounding::MAX_PLACES) {
            throw ExpressionSyntaxException::invalidArgument('round', 'takes its decimal places as a whole number from 0 to '.Rounding::MAX_PLACES.'.');
        }
    }

    private function requireValueOperand(Node $node, string $context): void
    {
        if ($node->kind() !== NodeKind::Value) {
            throw ExpressionSyntaxException::nonValueOperand($context);
        }
    }

    private function descend(): void
    {
        if (++$this->depth > self::MAX_PARSE_DEPTH) {
            throw ExpressionSyntaxException::tooDeeplyNested($this->depth);
        }
    }

    private function ascend(): void
    {
        $this->depth--;
    }

    private function peek(): Token
    {
        return $this->tokens[$this->pos];
    }

    /** @phpstan-impure — advances the mutable cursor; an impure point that resets remembered peek/check results. */
    private function advance(): Token
    {
        $token = $this->tokens[$this->pos];

        if ($this->pos < count($this->tokens) - 1) {
            $this->pos++;
        }

        return $token;
    }

    private function check(TokenType $type): bool
    {
        return $this->peek()->type === $type;
    }

    private function isWord(string $lexeme): bool
    {
        $token = $this->peek();

        return $token->type === TokenType::Word && $token->lexeme === $lexeme;
    }

    private function expect(TokenType $type): Token
    {
        if (! $this->check($type)) {
            throw $this->unexpected();
        }

        return $this->advance();
    }

    private function unexpected(): ExpressionSyntaxException
    {
        $token = $this->peek();

        return ExpressionSyntaxException::unexpectedToken($token->lexeme, $token->position);
    }

    /**
     * The first call written with a hyphen in its name (`count-selected(…)`, `string-length(…)`), as written, or null
     * (M244, `R-bb470c3a`). Such a name is ODK's spelling; this grammar's words have no hyphen, so it lexes as a
     * subtraction and fails as `unexpected_token`. Only for naming that failure: nothing is evaluated.
     */
    public function hyphenatedCall(string $expression): ?string
    {
        try {
            $tokens = $this->lexer->tokenize($expression);
        } catch (ExpressionSyntaxException) {
            return null;
        }

        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            if ($tokens[$i]->type !== TokenType::Word) {
                continue;
            }
            $name = $tokens[$i]->lexeme;
            $end = $tokens[$i]->position + strlen($name);
            $j = $i + 1;
            while ($j + 1 < $count && $tokens[$j]->type === TokenType::Minus && $tokens[$j]->position === $end
                && $tokens[$j + 1]->type === TokenType::Word && $tokens[$j + 1]->position === $end + 1) {
                $name .= '-'.$tokens[$j + 1]->lexeme;
                $end = $tokens[$j + 1]->position + strlen($tokens[$j + 1]->lexeme);
                $j += 2;
            }
            if ($j > $i + 1 && ($tokens[$j]->type ?? null) === TokenType::LParen) {
                return $name;
            }
        }

        return null;
    }
}
