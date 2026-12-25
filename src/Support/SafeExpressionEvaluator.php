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
            'now' => fn () => \Carbon\Carbon::now(),
            'date' => fn ($v) => \Carbon\Carbon::parse($v),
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
     * Reject operators we don't support: `matches` runs a user-supplied regex
     * (ReDoS risk on every row).
     */
    protected function guard(string $expression): void
    {
        $stream = (new Lexer())->tokenize($expression);
        while (! $stream->isEOF()) {
            if ($stream->current->test(Token::OPERATOR_TYPE, 'matches')) {
                throw new SyntaxError('The "matches" operator is not allowed in report formulas.');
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
            $flat[str_replace('.', '_', (string) $key)] = $value;
        }

        return $flat;
    }
}
