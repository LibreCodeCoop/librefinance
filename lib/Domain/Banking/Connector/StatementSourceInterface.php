<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Banking\Connector;

use DateTimeImmutable;
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;
use OCA\LibreFinance\Domain\Banking\Providers\BankStatementEntry;

/**
 * Statement capability of a bank connector: BankProviderInterface::fetch()
 * without the provider identity, which BankConnector owns. Same window and
 * failure codes as BankProviderInterface::fetch().
 */
interface StatementSourceInterface {
    /**
     * @return iterable<BankStatementEntry>
     * @throws \DomainException with a closed core sync_* failure code
     */
    public function fetch(BankConnectionContext $context, DateTimeImmutable $from, DateTimeImmutable $through): iterable;
}
