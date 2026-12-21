<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Banking\Connector\Pix;

use DateTimeImmutable;
use DomainException;
use OCA\LibreFinance\Domain\Banking\Connector\Money;
use OCA\LibreFinance\Domain\Banking\Providers\ChargeRequest;
use OCA\LibreFinance\Domain\Banking\Providers\PixRefund;
use OCA\LibreFinance\Domain\Banking\Providers\ProviderCharge;
use OCA\LibreFinance\Domain\Banking\Providers\ReceivedPix;
use RuntimeException;

/**
 * Pure rules between BACEN Pix API payloads (receiving side: pix, devolucao,
 * cob, cobv) and core objects. Shared by every bank that follows the standard;
 * anything unexpected fails closed with bank_api_response_invalid.
 */
final class BacenPix {
    /** Days a Pix with due date can still be paid after it (cobv validadeAposVencimento). */
    public const DAYS_AFTER_DUE = 30;
    public const TXID_PATTERN = '/^[A-Za-z0-9]{26,35}$/D';
    public const REFUND_ID_PATTERN = '/^[A-Za-z0-9]{1,35}$/D';

    private function __construct() {
    }

    /** Received Pix payload to the core object. */
    public static function receivedFrom(mixed $item): ReceivedPix {
        if (!is_array($item) || !is_string($item['endToEndId'] ?? null) || !is_string($item['horario'] ?? null)) {
            throw new RuntimeException('bank_api_response_invalid');
        }
        $at = self::instant($item['horario']);
        $txid = $item['txid'] ?? ($item['txId'] ?? null);
        $txid = is_string($txid) && preg_match('/^[A-Za-z0-9]{1,35}$/D', $txid) ? $txid : null;
        $payer = $item['pagador']['nome'] ?? ($item['nomePagador'] ?? null);
        $payer = is_string($payer) && trim($payer) !== '' ? mb_substr(trim($payer), 0, 200) : null;
        $refunds = [];
        $listed = $item['devolucoes'] ?? [];
        if (!is_array($listed) || !array_is_list($listed)) {
            throw new RuntimeException('bank_api_response_invalid');
        }
        foreach ($listed as $refund) {
            $refunds[] = self::refundFrom($refund);
        }
        try {
            return new ReceivedPix($item['endToEndId'], Money::centsFromDecimal($item['valor'] ?? null), $at, $txid, $payer, $refunds);
        } catch (\InvalidArgumentException) {
            throw new RuntimeException('bank_api_response_invalid');
        }
    }

    /** Refund payload to the core object. An unknown status counts as processing. */
    public static function refundFrom(mixed $item): PixRefund {
        if (!is_array($item) || !is_string($item['id'] ?? null)) {
            throw new RuntimeException('bank_api_response_invalid');
        }
        $status = match ($item['status'] ?? null) {
            'DEVOLVIDO' => PixRefund::REFUNDED,
            'NAO_REALIZADO' => PixRefund::FAILED,
            default => PixRefund::PROCESSING,
        };
        $returnId = is_string($item['rtrId'] ?? null) && preg_match('/^[A-Za-z0-9]{1,40}$/D', $item['rtrId']) ? $item['rtrId'] : null;
        try {
            return new PixRefund($item['id'], Money::centsFromDecimal($item['valor'] ?? null), $status, $returnId);
        } catch (\InvalidArgumentException) {
            throw new RuntimeException('bank_api_response_invalid');
        }
    }

    /** Strict RFC 3339 instant (fraction optional, Z or numeric offset); relative or impossible dates fail. */
    public static function instant(string $value): int {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(?:\.\d{1,9})?(Z|[+-]\d{2}:\d{2})$/D', $value, $m)
            || !checkdate((int)$m[2], (int)$m[3], (int)$m[1]) || (int)$m[4] > 23 || (int)$m[5] > 59 || (int)$m[6] > 59) {
            throw new RuntimeException('bank_api_response_invalid');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', substr($value, 0, 19) . ($m[7] === 'Z' ? '+00:00' : $m[7]));
        if ($date === false) {
            throw new RuntimeException('bank_api_response_invalid');
        }
        return $date->getTimestamp();
    }

    /** A Pix with a due date is a cobv, without one an immediate cob. */
    public static function chargeKind(ChargeRequest $request): string {
        return $request->dueOn !== null ? 'cobv' : 'cob';
    }

    /**
     * cob/cobv body for a core charge request. A cobv needs the debtor's CPF or
     * CNPJ and name; without them it fails with charge_payer_invalid before sending.
     * @return array<string,mixed>
     */
    public static function chargeBody(ChargeRequest $request, string $pixKey): array {
        $debtor = null;
        if ($request->payer->taxId !== null) {
            $debtor = [strlen($request->payer->taxId) === 11 ? 'cpf' : 'cnpj' => $request->payer->taxId,
                'nome' => mb_substr(trim($request->payer->name), 0, 200)];
        }
        $body = $request->dueOn !== null
            ? ['calendario' => ['dataDeVencimento' => $request->dueOn, 'validadeAposVencimento' => self::DAYS_AFTER_DUE]]
            : ['calendario' => ['expiracao' => $request->expiresInSeconds]];
        if ($debtor !== null) {
            $body['devedor'] = $debtor;
        } elseif ($request->dueOn !== null) {
            throw new DomainException('charge_payer_invalid');
        }
        $body['valor'] = ['original' => Money::decimal($request->amountCents)];
        $body['chave'] = $pixKey;
        if (trim($request->description) !== '') {
            $body['solicitacaoPagador'] = trim($request->description);
        }
        return $body;
    }

    /** cob/cobv payload to the core charge object; the txid must be the request's charge id. */
    public static function chargeFrom(mixed $payload, ChargeRequest $request, int $now): ProviderCharge {
        if (!is_array($payload) || ($payload['txid'] ?? null) !== $request->chargeId || !is_string($payload['status'] ?? null)) {
            throw new RuntimeException('bank_api_response_invalid');
        }
        $amount = Money::centsFromDecimal($payload['valor']['original'] ?? null);
        $copy = $payload['pixCopiaECola'] ?? ($payload['brcode'] ?? null);
        $copy = is_string($copy) && strlen($copy) <= 512 && preg_match('/^[\x20-\x7E]+$/D', $copy) ? $copy : null;
        $status = match ($payload['status']) {
            'ATIVA' => ProviderCharge::OPEN,
            'CONCLUIDA' => ProviderCharge::PAID,
            'REMOVIDA_PELO_USUARIO_RECEBEDOR', 'REMOVIDA_PELO_PSP' => ProviderCharge::CANCELLED,
            default => throw new RuntimeException('bank_api_response_invalid'),
        };
        $expiration = $payload['calendario']['expiracao'] ?? null;
        if (is_string($expiration) && preg_match('/^[0-9]{1,9}$/D', $expiration)) {
            // Some PSPs (e.g. PagBank) answer the expiration as a numeric string.
            $expiration = (int)$expiration;
        }
        if ($status === ProviderCharge::OPEN && !isset($payload['calendario']['dataDeVencimento'])
            && is_string($payload['calendario']['criacao'] ?? null) && is_int($expiration)
            && self::instant($payload['calendario']['criacao']) + $expiration <= $now) {
            $status = ProviderCharge::EXPIRED;
        }
        $paid = null;
        $paidAt = null;
        $ref = null;
        if ($status === ProviderCharge::PAID) {
            $received = $payload['pix'] ?? null;
            if (!is_array($received) || !array_is_list($received) || $received === []) {
                throw new RuntimeException('bank_api_response_invalid');
            }
            $paid = 0;
            foreach ($received as $item) {
                $pix = self::receivedFrom($item);
                $paid += $pix->amountCents;
                $paidAt = max($paidAt ?? 0, $pix->receivedAt);
                $ref ??= $pix->endToEndId;
            }
        }
        try {
            return new ProviderCharge($status, $amount, null, $copy, null, null, $paid, $paidAt, $ref);
        } catch (\InvalidArgumentException) {
            throw new RuntimeException('bank_api_response_invalid');
        }
    }
}
