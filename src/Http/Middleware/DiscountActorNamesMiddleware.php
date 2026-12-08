<?php

declare(strict_types=1);

namespace Thallo\Commerce\Http\Middleware;

use Glueful\Routing\RouteMiddleware;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Thallo\Commerce\Staff\ActorNameDirectory;

/**
 * `thallo_commerce_actor_names` (manual draft discounts design §5): names who gave each manual
 * discount on Thallo's Commerce admin mount. Commerce records only `actor_uuid`; this adds
 * `actor_name` beside it, resolved now, in one lookup per response:
 *
 * - `data.manual_discount` and `data.lines[].manual_discount` (drafts and orders);
 * - `data.events[]`, the event row's own actor;
 * - `data.events[].payload`, the actor inside the event details (Commerce returns them decoded in
 *   `payload`).
 *
 * A uuid with no user gets "Former staff member". A null actor gets no `actor_name`: no one was
 * recorded, which is different from someone who has since been deleted. Only those paths are
 * read, and a response without an actor there is returned untouched, byte for byte.
 */
final class DiscountActorNamesMiddleware implements RouteMiddleware
{
    public const ALIAS = 'thallo_commerce_actor_names';
    public const FORMER_STAFF = 'Former staff member';

    public function __construct(private readonly ActorNameDirectory $directory)
    {
    }

    public function handle(Request $request, callable $next, mixed ...$params): mixed
    {
        $result = $next($request);
        if (
            !$result instanceof HttpResponse
            || $result instanceof BinaryFileResponse
            || $result instanceof StreamedResponse
            || !str_contains(strtolower((string) $result->headers->get('Content-Type', '')), 'json')
        ) {
            return $result;
        }

        $content = $result->getContent();
        if (!is_string($content) || !str_contains($content, '"actor_uuid"')) {
            return $result;
        }

        $decoded = json_decode($content);
        if (json_last_error() !== JSON_ERROR_NONE || !is_object($decoded)) {
            return $result;
        }

        $holders = self::holders($decoded->data ?? null);
        if ($holders === []) {
            return $result;
        }

        $names = $this->directory->namesFor(array_values(array_unique(array_map(
            static fn (object $holder): string => (string) $holder->actor_uuid,
            $holders,
        ))));
        foreach ($holders as $holder) {
            $holder->actor_name = $names[(string) $holder->actor_uuid] ?? self::FORMER_STAFF;
        }

        $flags = $result instanceof JsonResponse ? $result->getEncodingOptions() : 0;
        $result->setContent(json_encode($decoded, $flags | JSON_THROW_ON_ERROR));

        return $result;
    }

    /**
     * Every object on the known paths with a non-empty string `actor_uuid`.
     *
     * @return list<object>
     */
    private static function holders(mixed $data): array
    {
        if (!is_object($data)) {
            return [];
        }

        $holders = [];
        self::take($data->manual_discount ?? null, $holders);
        foreach (self::listOf($data->lines ?? null) as $line) {
            self::take(is_object($line) ? ($line->manual_discount ?? null) : null, $holders);
        }
        foreach (self::listOf($data->events ?? null) as $event) {
            self::take($event, $holders);
            self::take(is_object($event) ? ($event->payload ?? null) : null, $holders);
        }

        return $holders;
    }

    /** @param list<object> $holders */
    private static function take(mixed $candidate, array &$holders): void
    {
        if (is_object($candidate) && is_string($candidate->actor_uuid ?? null) && $candidate->actor_uuid !== '') {
            $holders[] = $candidate;
        }
    }

    /** @return list<mixed> */
    private static function listOf(mixed $value): array
    {
        return is_array($value) ? array_values($value) : [];
    }
}
