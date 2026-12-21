<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Banking\Connector;

use Closure;
use DomainException;
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;
use Throwable;

/**
 * Pure rules every connector part applies before talking to the bank: the context
 * names this provider, in the currency the bank works in, with the operator-bound
 * account reference; and the client a resolver gives back is bound to exactly that
 * context (same space, account, credential reference and account reference).
 * A mismatch is "<capability>_binding_mismatch"; a resolver that fails or gives
 * no client is "<capability>_provider_unavailable".
 */
final class ConnectionBinding {
    /** Capability prefixes of the core failure codes. */
    public const CAPABILITIES = ['sync', 'pix', 'balance', 'charge', 'payment'];

    private function __construct() {
    }

    /** @throws DomainException <capability>_binding_mismatch */
    public static function assertContext(BankConnectionContext $context, string $providerId, string $capability,
        string $currency = 'BRL', bool $accountRefRequired = true): void {
        self::capability($capability);
        if ($context->providerId !== $providerId || $context->currency !== $currency
            || ($accountRefRequired && $context->providerAccountRef === null)) {
            throw new DomainException($capability . '_binding_mismatch');
        }
    }

    /** True when two contexts name the same connection and binding. */
    public static function same(BankConnectionContext $a, BankConnectionContext $b): bool {
        return $a->spaceId === $b->spaceId && $a->bankAccountId === $b->bankAccountId
            && $a->providerId === $b->providerId && $a->currency === $b->currency
            && $a->credentialReference === $b->credentialReference
            && $a->providerAccountRef === $b->providerAccountRef;
    }

    /**
     * Checks the context, resolves the client and checks the client's own binding.
     *
     * @template T of object
     * @param Closure(BankConnectionContext):?object $resolver
     * @param class-string<T> $type
     * @param Closure(T):BankConnectionContext $boundContext how to read the context the client is bound to
     * @return T
     */
    public static function client(BankConnectionContext $context, string $providerId, string $capability,
        Closure $resolver, string $type, Closure $boundContext, string $currency = 'BRL'): object {
        self::assertContext($context, $providerId, $capability, $currency);
        try {
            $client = $resolver($context);
        } catch (DomainException $e) {
            if ($e->getMessage() === $capability . '_binding_mismatch') {
                throw new DomainException($capability . '_binding_mismatch');
            }
            throw new DomainException($capability . '_provider_unavailable');
        } catch (Throwable) {
            // Fresh exception: paths, file names and provider text are never chained.
            throw new DomainException($capability . '_provider_unavailable');
        }
        if (!$client instanceof $type) {
            throw new DomainException($capability . '_provider_unavailable');
        }
        if (!self::same($boundContext($client), $context)) {
            throw new DomainException($capability . '_binding_mismatch');
        }
        return $client;
    }

    private static function capability(string $capability): void {
        if (!in_array($capability, self::CAPABILITIES, true)) {
            throw new \InvalidArgumentException('invalid_connector_capability');
        }
    }
}
