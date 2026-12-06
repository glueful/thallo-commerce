<?php

declare(strict_types=1);

namespace Thallo\Commerce\Shop;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Extensions\Commerce\Cart\CartRepository;
use Glueful\Extensions\Commerce\Cart\CartService;
use Glueful\Validation\ValidationException;

/**
 * The shop's view of a cart, without the lines that can no longer be bought.
 *
 * {@see CartService::view()} refuses a whole cart when one line's product was archived, its variant
 * deactivated, or its product deleted (a `lines.{n}` "no longer available" 422; archived products
 * since glueful/commerce 1.17.1). The shop must still open that cart: each such line is removed,
 * and the caller is told how many, so the page can say so. The engine's own refusal stays the
 * authority on what is unavailable; nothing here decides it.
 */
final class AvailableCartView
{
    public function __construct(
        private readonly CartService $carts,
        private readonly CartRepository $lines,
    ) {
    }

    /**
     * @param array<string,mixed> $cart
     * @return array{view: array<string,mixed>, removed: int}
     */
    public function view(ApplicationContext $context, array $cart): array
    {
        $removed = 0;
        // One removal per unavailable line, so the loop ends: a cart has finitely many lines, and
        // a refusal this class can't act on is rethrown.
        while (true) {
            try {
                return ['view' => $this->carts->view($context, $cart), 'removed' => $removed];
            } catch (ValidationException $e) {
                $lineUuid = $this->refusedLine($context, $cart, $e);
                if ($lineUuid === null) {
                    throw $e;
                }
                $cart = $this->carts->setLineQuantity($context, $cart, $lineUuid, 0);
                $removed++;
            }
        }
    }

    /** @param array<string,mixed> $cart */
    private function refusedLine(ApplicationContext $context, array $cart, ValidationException $e): ?string
    {
        foreach (array_keys($e->errors()) as $field) {
            if (preg_match('/\Alines\.(\d+)\z/', (string) $field, $m) !== 1) {
                continue;
            }
            // The index is the line's position in the cart's lines as CartService::pricedLines()
            // read them (CartRepository::lines(), oldest first).
            $line = $this->lines->lines($context, (string) $cart['uuid'])[(int) $m[1]] ?? null;
            if (is_array($line) && is_string($line['uuid'] ?? null)) {
                return $line['uuid'];
            }
        }

        return null;
    }
}
