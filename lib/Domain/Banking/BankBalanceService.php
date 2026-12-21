<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Banking;

use DomainException;
use OCA\LibreFinance\Domain\Banking\Providers\BalanceProviderInterface;
use OCA\LibreFinance\Domain\Banking\Providers\BankProviderRegistry;
use OCA\LibreFinance\Domain\Banking\Providers\ProviderBalance;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Current bank balance of a connection's account, read live from a provider
 * that implements BalanceProviderInterface (bank.read). Nothing is stored or
 * posted: the caller compares it with the ledger through the statement balance
 * review. The answer also carries the received Pix that are not in the
 * statement yet, because the bank's balance already includes them.
 */
class BankBalanceService {
    public function __construct(
        private BankConnectionService $connections,
        private BankProviderRegistry $providers,
        private IDBConnection $db,
        private ?BankCalendar $calendar = null,
    ) {}

    /** Autowired; resolved lazily so older manual constructions stay valid. */
    private function calendar(): BankCalendar {
        return $this->calendar ??= \OCP\Server::get(BankCalendar::class);
    }

    /** @return array<string,mixed> */
    public function current(int $spaceId, int $connectionId): array {
        $this->connections->requireReadableConnection($spaceId, $connectionId);
        $context = $this->connections->requireExecutionContext($spaceId, $connectionId);
        $provider = $this->providers->provider($context->providerId);
        if (!$provider instanceof BalanceProviderInterface) {
            throw new DomainException('balance_unsupported');
        }
        try {
            $balance = $provider->currentBalance($context);
            if (!$balance instanceof ProviderBalance) {
                throw new DomainException('balance_provider_unavailable');
            }
        } catch (\Throwable $e) {
            $code = $e instanceof DomainException ? $e->getMessage() : '';
            throw new DomainException(in_array($code, ['balance_rate_limited', 'balance_access_rejected', 'balance_binding_mismatch'], true)
                ? $code : 'balance_provider_unavailable');
        }
        return [
            'bankAccountId' => $context->bankAccountId, 'currency' => $context->currency,
            'balanceMinor' => $balance->balanceMinor, 'blockedMinor' => $balance->blockedMinor,
            'limitMinor' => $balance->limitMinor, 'asOf' => $balance->asOf,
            'date' => $this->calendar()->dateOf($balance->asOf, $spaceId, $context->providerId),
            'pixNotInStatementMinor' => $this->provisionalPix($spaceId, $connectionId, $balance->asOf),
        ];
    }

    /** Provisional Pix received up to the bank's balance time (later ones are not in that balance). */
    private function provisionalPix(int $spaceId, int $connectionId, int $asOf): int {
        $q = $this->db->getQueryBuilder();
        $q->select($q->func()->sum('amount'))->from('lfb_pix_received')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('connection_id', $q->createNamedParameter($connectionId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->isNull('transaction_id'))
            ->andWhere($q->expr()->lte('received_at', $q->createNamedParameter($asOf, IQueryBuilder::PARAM_INT)));
        return (int)$q->executeQuery()->fetchOne();
    }
}
