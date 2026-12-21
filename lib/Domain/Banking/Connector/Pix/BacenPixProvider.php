<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Banking\Connector\Pix;

use Closure;
use DateTimeImmutable;
use DomainException;
use OCA\LibreFinance\Domain\Banking\Connector\ConnectionBinding;
use OCA\LibreFinance\Domain\Banking\Connector\FailureCodes;
use OCA\LibreFinance\Domain\Banking\Connector\Http\HttpFailure;
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;
use OCA\LibreFinance\Domain\Banking\Providers\PixProviderInterface;
use OCA\LibreFinance\Domain\Banking\Providers\PixRefund;
use OCA\LibreFinance\Domain\Banking\Providers\ReceivedPix;
use Throwable;

/**
 * Core Pix capability (received Pix and refunds) for any bank that follows the
 * BACEN Pix API: the bank app gives a resolver that returns its BacenPixApi client
 * for a context. Binding is checked on both sides, every failure becomes a fresh
 * closed pix_* code, and nothing from the bank (text, paths, payloads) is chained.
 */
final class BacenPixProvider implements PixProviderInterface {
    private const NOT_SENT_MESSAGES = ['bank_pix_refund_not_sent', 'bank_request_not_sent', 'invalid_pix_refund',
        'invalid_pix_end_to_end_id', 'invalid_pix_refund_id'];

    /** @param Closure(BankConnectionContext):?object $resolver */
    public function __construct(private readonly string $providerId, private readonly Closure $resolver) {
    }

    public function receivedPix(BankConnectionContext $context, DateTimeImmutable $from, DateTimeImmutable $through): array {
        return $this->read(function () use ($context, $from, $through): array {
            $out = [];
            foreach ($this->client($context)->pixReceived($from, $through) as $item) {
                $pix = BacenPix::receivedFrom($item);
                // The bank's window is inclusive at both ends; the core's is [from, through).
                if ($pix->receivedAt >= $from->getTimestamp() && $pix->receivedAt < $through->getTimestamp()) {
                    $out[] = $pix;
                }
            }
            return $out;
        });
    }

    public function receivedPixById(BankConnectionContext $context, string $endToEndId): ?ReceivedPix {
        try {
            return $this->read(fn (): ReceivedPix => BacenPix::receivedFrom($this->client($context)->pixByEndToEndId($endToEndId)));
        } catch (DomainException $e) {
            if ($e->getMessage() === 'pix_not_found') {
                return null;
            }
            throw $e;
        }
    }

    public function refundPix(BankConnectionContext $context, string $endToEndId, string $refundId,
        int $amountCents, string $description): PixRefund {
        try {
            $client = $this->client($context);
        } catch (Throwable $e) {
            throw new DomainException($e->getMessage() === 'pix_binding_mismatch' ? 'pix_binding_mismatch' : 'pix_refund_not_sent');
        }
        try {
            $refund = BacenPix::refundFrom($client->pixRefund($endToEndId, $refundId, $amountCents, $description));
        } catch (Throwable $e) {
            throw new DomainException(self::refundFailureCode($e));
        }
        if ($refund->refundId !== $refundId) {
            throw new DomainException('pix_refund_unconfirmed');
        }
        return $refund;
    }

    public function pixRefund(BankConnectionContext $context, string $endToEndId, string $refundId): PixRefund {
        return $this->read(fn (): PixRefund => BacenPix::refundFrom($this->client($context)->pixRefundStatus($endToEndId, $refundId)));
    }

    /** Pure rule: closed code for a failed refund PUT. Only an answer from the bank proves nothing moved. */
    public static function refundFailureCode(Throwable $e): string {
        if ($e instanceof HttpFailure) {
            return match (true) {
                $e->status === 429 => 'pix_rate_limited',
                in_array($e->status, [401, 403], true) => 'pix_access_rejected',
                $e->status === 404 => 'pix_not_found',
                in_array($e->status, [400, 409, 422], true) => 'pix_refund_rejected',
                default => 'pix_refund_unconfirmed',
            };
        }
        return in_array($e->getMessage(), self::NOT_SENT_MESSAGES, true) ? 'pix_refund_not_sent' : 'pix_refund_unconfirmed';
    }

    /** Pure rule: closed code for a failed read. */
    public static function readFailureCode(Throwable $e): string {
        return FailureCodes::read('pix', $e);
    }

    private function client(BankConnectionContext $context): BacenPixApi {
        return ConnectionBinding::client($context, $this->providerId, 'pix', $this->resolver, BacenPixApi::class,
            static fn (BacenPixApi $client): BankConnectionContext => $client->boundContext());
    }

    /**
     * @template T
     * @param callable():T $call
     * @return T
     */
    private function read(callable $call): mixed {
        try {
            return $call();
        } catch (Throwable $e) {
            throw new DomainException(self::readFailureCode($e));
        }
    }
}
