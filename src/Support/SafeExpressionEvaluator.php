<?php

declare(strict_types=1);

namespace ElgiborSolution\AdvancedReports\Support;

use ElgiborSolution\AdvancedReports\Contracts\ExpressionEvaluator;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
use Symfony\Component\ExpressionLanguage\Lexer;
use Symfony\Component\ExpressionLanguage\SyntaxError;
use Symfony\Component\ExpressionLanguage\Token;

/**
 * Safe expression evaluator built on Symfony ExpressionLanguage. NEVER uses
 * eval(). Variables must be in the allow-list passed to {@see evaluate()};
 * unknown identifiers are detected statically and rejected at validate time.
 *
 * Dotted field names ("customer.name") are flattened to underscores
 * ("customer_name") so they are valid identifier tokens.
 */
final class SafeExpressionEvaluator implements ExpressionEvaluator
{
    private const MAX_LENGTH = 500;

    protected ExpressionLanguage $language;

    /** @var array<string,callable> */
    protected array $functions = [];

    public function __construct()
    {
        // Skip Symfony's built-ins: constant()/enum() read arbitrary PHP constants.
        $this->language = new class extends ExpressionLanguage
        {
            protected function registerFunctions(): void {}
        };
        $this->registerSafeFunctions();
    }

    public function evaluate(string $expression, array $context): mixed
    {
        $expression = $this->normalize($expression);
        $context = $this->flattenKeys($context);

        try {
            $this->guard($expression);

            return $this->language->evaluate($expression, $context);
        } catch (\Throwable $e) {
            throw new \RuntimeException("Failed to evaluate formula [{$expression}]: ".$e->getMessage(), previous: $e);
        }
    }

    public function validate(string $expression, array $knownVariables): array
    {
        $expression = $this->normalize($expression);
        $errors = [];

        // 1) Syntax check
        try {
            $this->guard($expression);
            $parsed = $this->language->parse($expression, array_merge($knownVariables, ['date', 'now', 'sum', 'avg', 'min', 'max', 'round', 'abs', 'int', 'float', 'string']));
        } catch (\Throwable $e) {
            $errors[] = 'Syntax error: '.$e->getMessage();

            return $errors;
        }

        // 2) Detect unknown identifiers by feeding fake values.
        // parse() already enforces variable allow-list, so unknown vars throw.
        return $errors;
    }

    protected function registerSafeFunctions(): void
    {
        // The ExpressionLanguage ships with arithmetic/logic; we add helpers.
        foreach ([
            // Scalars only: Carbon objects would expose their methods to formulas.
            'now' => fn () => \Carbon\Carbon::now()->toIso8601String(),
            'date' => fn ($v) => \Carbon\Carbon::parse($v)->toIso8601String(),
            'round' => fn (...$args) => round(...$args),
            'abs' => fn ($v) => abs($v),
            'int' => fn ($v) => (int) $v,
            'float' => fn ($v) => (float) $v,
            'string' => fn ($v) => (string) $v,
            'sum' => fn (...$args) => array_sum($args),
            'avg' => fn (...$args) => count($args) ? array_sum($args) / count($args) : 0,
            'min' => fn (...$args) => min($args),
            'max' => fn (...$args) => max($args),
        ] as $name => $callback) {
            $this->language->register(
                $name,
                fn (ExpressionLanguage $el, ...$args) => null,
                static fn (array $vars, ...$args) => $callback(...$args)
            );
        }
    }

    /**
     * Reject what we don't support: `matches` runs a user-supplied regex
     * (ReDoS), `..` builds ranges (1..1e9 exhausts memory), `**` makes huge
     * numbers; member access could call methods on objects.
     */
    protected function guard(string $expression): void
    {
        if (strlen($expression) > self::MAX_LENGTH) {
            throw new SyntaxError('Formula is longer than '.self::MAX_LENGTH.' characters.');
        }

        $stream = (new Lexer())->tokenize($expression);
        while (! $stream->isEOF()) {
            foreach (['matches', '..', '**'] as $operator) {
                if ($stream->current->test(Token::OPERATOR_TYPE, $operator)) {
                    throw new SyntaxError("The \"{$operator}\" operator is not allowed in report formulas.");
                }
            }
            // "." / "?." only lex as punctuation for member access (numbers lex whole).
            if ($stream->current->test(Token::PUNCTUATION_TYPE, '.') || $stream->current->test(Token::PUNCTUATION_TYPE, '?.')) {
                throw new SyntaxError('Method calls and property access are not allowed in report formulas.');
            }
            $stream->next();
        }
    }

    /**
     * Replace PHP-style operators with ExpressionLanguage equivalents if
     * needed and trim stray whitespace.
     */
    protected function normalize(string $expression): string
    {
        return trim($expression);
    }

    /** @param array<string,mixed> $context */
    protected function flattenKeys(array $context): array
    {
        $flat = [];
        foreach ($context as $key => $value) {
            // Objects never reach the expression: dates become ISO strings, others are dropped.
            if ($value instanceof \DateTimeInterface) {
                $value = \Carbon\Carbon::instance($value)->toIso8601String();
            } elseif (is_object($value)) {
                continue;
            }
            $flat[str_replace('.', '_', (string) $key)] = $value;
        }

        return $flat;
    }
}
