<?php

declare(strict_types=1);

namespace App\Kernel\Events;

/** Which handler listens to which event. Modules register here from their service provider. */
final class EventMap
{
    /** @var list<array{string, class-string<EventHandler>, string}> */
    private array $routes = [];

    /**
     * @param  string|list<string>  $types  exact names, or a prefix ending in "*"
     * @param  class-string<EventHandler>  $handler
     */
    public function on(string|array $types, string $handler, string $queue = 'fanout'): void
    {
        foreach ((array) $types as $type) {
            $this->routes[] = [$type, $handler, $queue];
        }
    }

    /** @return list<array{class-string<EventHandler>, string}> */
    public function handlersFor(string $type): array
    {
        $out = [];
        foreach ($this->routes as [$pattern, $handler, $queue]) {
            if ($pattern === $type || (str_ends_with($pattern, '*') && str_starts_with($type, substr($pattern, 0, -1)))) {
                $out[$handler] = [$handler, $queue];
            }
        }

        return array_values($out);
    }
}
