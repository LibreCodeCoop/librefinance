<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Purchasing;

use DomainException;

/** The decisions of a purchase order that need no database: its lines, who may approve and what goes beyond it. */
final class PurchaseOrderRules {
    public const MAX_LINES = 200;
    public const MAX_MINOR = 9000000000000;
    private const MAX_QUANTITY = 1000000;
    private const RANK = ['operator' => 1, 'manager' => 2, 'owner' => 3];

    /**
     * @return list<array{id:?int,itemId:?int,description:string,quantity:int,unitPriceMinor:int}>
     */
    public static function lines(array $lines): array {
        if (!array_is_list($lines) || $lines === [] || count($lines) > self::MAX_LINES) {
            throw new DomainException('invalid_purchase_lines');
        }
        $out = [];
        $seen = [];
        foreach ($lines as $line) {
            if (!is_array($line)) {
                throw new DomainException('invalid_purchase_lines');
            }
            $description = is_string($line['description'] ?? null) ? trim($line['description']) : '';
            $id = $line['id'] ?? null;
            $itemId = $line['itemId'] ?? null;
            $quantity = $line['quantity'] ?? null;
            $price = $line['unitPriceMinor'] ?? null;
            if ($description === '' || mb_strlen($description) > 255 || !is_int($quantity) || $quantity < 1 || $quantity > self::MAX_QUANTITY
                || !is_int($price) || $price < 0 || $price > intdiv(self::MAX_MINOR, $quantity)
                || ($id !== null && (!is_int($id) || $id < 1 || isset($seen[$id]))) || ($itemId !== null && (!is_int($itemId) || $itemId < 1))) {
                throw new DomainException('invalid_purchase_lines');
            }
            if ($id !== null) {
                $seen[$id] = true;
            }
            $out[] = ['id' => $id, 'itemId' => $itemId, 'description' => $description, 'quantity' => $quantity, 'unitPriceMinor' => $price];
        }
        return $out;
    }

    /** @param list<array{quantity:int,unitPriceMinor:int}> $lines */
    public static function total(array $lines): int {
        $total = 0;
        foreach ($lines as $line) {
            $total += $line['quantity'] * $line['unitPriceMinor'];
            if ($total > self::MAX_MINOR) {
                throw new DomainException('invalid_purchase_lines');
            }
        }
        return $total;
    }

    /**
     * Who may approve: by role and amount and, when the workspace asks for it, never who requested or last changed the
     * order. A limit is the highest total the role may approve; null has no limit. An owner has none.
     *
     * @param list<string> $involved who requested and who last changed the order
     * @return ?string the reason of a refusal
     */
    public static function refusal(string $role, string $uid, array $involved, int $totalMinor, bool $otherApprover, int $operatorLimit, ?int $managerLimit): ?string {
        $allowed = match (self::RANK[$role] ?? 0) {
            3 => true,
            2 => $managerLimit === null || $totalMinor <= $managerLimit,
            1 => $operatorLimit > 0 && $totalMinor <= $operatorLimit,
            default => false,
        };
        if (!$allowed) {
            return 'purchase_approval_limit';
        }
        return $otherApprover && in_array($uid, $involved, true) ? 'purchase_other_approver' : null;
    }

    /**
     * What a receipt or a bill takes from each line of the order.
     *
     * @param array<int,array{quantity:int,unitPriceMinor:int,done:int}> $order by line identifier; done is what earlier ones took
     * @return array{lines:list<array{lineId:int,quantity:int,unitPriceMinor:int}>,excess:bool} excess: more units than ordered, or a higher price
     */
    public static function take(array $order, array $lines): array {
        if (!array_is_list($lines) || $lines === [] || count($lines) > self::MAX_LINES) {
            throw new DomainException('invalid_purchase_lines');
        }
        $out = [];
        $excess = false;
        $seen = [];
        foreach ($lines as $line) {
            $id = is_array($line) ? ($line['lineId'] ?? null) : null;
            $quantity = is_array($line) ? ($line['quantity'] ?? null) : null;
            if (!is_int($id) || !isset($order[$id]) || isset($seen[$id]) || !is_int($quantity) || $quantity < 1 || $quantity > self::MAX_QUANTITY) {
                throw new DomainException('invalid_purchase_lines');
            }
            $seen[$id] = true;
            $price = $line['unitPriceMinor'] ?? $order[$id]['unitPriceMinor'];
            if (!is_int($price) || $price < 0 || $price > intdiv(self::MAX_MINOR, $quantity)) {
                throw new DomainException('invalid_purchase_lines');
            }
            $excess = $excess || $order[$id]['done'] + $quantity > $order[$id]['quantity'] || $price > $order[$id]['unitPriceMinor'];
            $out[] = ['lineId' => $id, 'quantity' => $quantity, 'unitPriceMinor' => $price];
        }
        return ['lines' => $out, 'excess' => $excess];
    }

    /** none, part or all of what was ordered; more than ordered counts as all. @param list<array{quantity:int,done:int}> $lines */
    public static function progress(array $lines): string {
        $started = $missing = false;
        foreach ($lines as $line) {
            $started = $started || $line['done'] > 0;
            $missing = $missing || $line['done'] < $line['quantity'];
        }
        return !$started ? 'none' : ($missing ? 'part' : 'all');
    }
}
