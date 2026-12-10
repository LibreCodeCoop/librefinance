<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);
namespace OCA\LibreFinance\Domain\Banking\Providers;
use InvalidArgumentException;
/**
 * $providerAccountRef is an optional, non-secret provider account identifier
 * (1-20 ASCII digits) the operator authorized for this connection. It is an
 * authorization, NOT proof of account ownership: a provider that needs a
 * confirmed account must compare it with the account it is provisioned to read
 * and fail closed when it is null (legacy connection) or different.
 */
final readonly class BankConnectionContext {
    public const PROVIDER_ACCOUNT_REF_PATTERN = '/^[0-9]{1,20}$/D';

    public function __construct(public int $spaceId,public int $bankAccountId,
        public string $providerId,public string $currency,
        public string $credentialReference,public ?string $providerAccountRef = null) {
        if($spaceId<1 || $bankAccountId<1 ||
            !preg_match('/^[a-z][a-z0-9_]{1,40}$/D',$providerId) ||
            !preg_match('/^[A-Z]{3}$/D',$currency) ||
            $credentialReference!=="{$providerId}/space-{$spaceId}/account-{$bankAccountId}") {
            throw new InvalidArgumentException('invalid_bank_connection_context');
        }
        if($providerAccountRef!==null && !preg_match(self::PROVIDER_ACCOUNT_REF_PATTERN,$providerAccountRef)) {
            throw new InvalidArgumentException('invalid_provider_account_ref');
        }
    }
}
