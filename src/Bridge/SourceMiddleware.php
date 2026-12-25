<?php

declare(strict_types=1);

namespace ElgiborSolution\AdvancedReports\Bridge;

use Closure;
use ElgiborSolution\AdvancedReports\Sources\SourceRegistry;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Routing\MiddlewareNameResolver;
use Illuminate\Routing\Router;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs the request through a dynamic DataSource's own `middlewares` (as the
 * form-builder data API would) before report data is read from it, so the
 * report endpoints cannot be used to bypass the data source's access rules.
 * Registered (code) sources pass straight through.
 */
final class SourceMiddleware
{
    public function __construct(
        private readonly Container $container,
        private readonly SourceRegistry $sources,
        private readonly Router $router,
    ) {}

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, string $sourceKey, Closure $next): Response
    {
        $source = $this->sources->has($sourceKey) ? $this->sources->get($sourceKey) : null;
        if (! $source instanceof DynamicDataSourceAdapter) {
            return $next($request);
        }

        $pipes = [];
        foreach ((array) ($source->getDataSource()->middlewares ?? []) as $name) {
            if (is_string($name) && trim($name) !== '') {
                array_push($pipes, ...(array) MiddlewareNameResolver::resolve(
                    trim($name), $this->router->getMiddleware(), $this->router->getMiddlewareGroups(),
                ));
            }
        }

        return (new Pipeline($this->container))->send($request)->through($pipes)->then($next);
    }
}
