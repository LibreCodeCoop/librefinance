<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Records;

/**
 * The address of one record: a workspace and a record such as "invoice-12". It has only
 * numbers, so it can be shared: names and amounts are read by whoever opens it, with their access.
 */
final class RecordLink {
    private function __construct(public readonly int $spaceId, public readonly string $type, public readonly int $id) {}

    /** @return ?self Null when the text is not a record */
    public static function of(int $spaceId, string $record): ?self {
        if ($spaceId < 1 || preg_match('/^(invoice|obligation)-([1-9][0-9]{0,9})$/D', $record, $m) !== 1) {
            return null;
        }
        return new self($spaceId, $m[1], (int)$m[2]);
    }

    /**
     * @param string $url A complete address, as it is in a message
     * @param list<string> $pages Addresses of LibreFinance in this instance
     */
    public static function fromUrl(string $url, array $pages): ?self {
        [$page, $query] = explode('?', explode('#', $url)[0], 2) + [1 => ''];
        if (!in_array(rtrim($page, '/'), array_map(static fn(string $p): string => rtrim($p, '/'), $pages), true)) {
            return null;
        }
        parse_str($query, $values);
        $space = $values['spaceId'] ?? '';
        $record = $values['record'] ?? '';
        return is_string($space) && is_string($record) && preg_match('/^[1-9][0-9]{0,9}$/D', $space) === 1
            ? self::of((int)$space, $record) : null;
    }

    public function record(): string {
        return $this->type . '-' . $this->id;
    }

    /** @return array{view:string,spaceId:int,record:string} */
    public function query(): array {
        return ['view' => $this->type === 'invoice' ? 'documents' : 'finance', 'spaceId' => $this->spaceId, 'record' => $this->record()];
    }
}
