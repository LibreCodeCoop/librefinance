<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Dimensions;

use DomainException;

/**
 * Pure, immutable validation of one dimension definition's value tree.
 *
 * Identity is the stable value ID within a workspace and definition. The stable
 * code is a unique business key; the label is display text only and never takes
 * part in identity, uniqueness or parent resolution. This contract performs no
 * persistence, authorization or allocation; callers must enforce capabilities.
 * Identifiers are opaque strings, so decimal database IDs are accepted. Value
 * IDs and scope are case-sensitive; codes are unique case-insensitively.
 * Archiving never removes a value, so referenced facts stay resolvable.
 */
final readonly class DimensionHierarchy {
    public const STATUS_ACTIVE = 'active';
    public const STATUS_ARCHIVED = 'archived';
    public const MAX_VALUES = 5000;
    public const MAX_DEPTH = 16;
    public const MAX_CODE_LENGTH = 64;
    public const MAX_LABEL_LENGTH = 200;

    /** @param array<string,array{id:string,code:string,label:string,parentId:?string,status:string,revision:int,effectiveFrom:?string,effectiveTo:?string}> $values */
    private function __construct(
        public string $workspaceId,
        public string $definitionId,
        private array $values,
    ) {}

    /**
     * @param list<array<string,mixed>> $values entries with id, code, label, parentId and
     *        optional workspaceId/definitionId, which must match the given scope when present
     */
    public static function fromValues(string $workspaceId, string $definitionId, array $values): self {
        $workspace = self::identifier($workspaceId, 'invalid_workspace');
        $definition = self::identifier($definitionId, 'invalid_definition');
        if (count($values) > self::MAX_VALUES) {
            throw new DomainException('too_many_values');
        }
        $byId = [];
        $codes = [];
        foreach ($values as $value) {
            if (!is_array($value)) {
                throw new DomainException('invalid_value');
            }
            foreach (['workspaceId' => $workspace, 'definitionId' => $definition] as $key => $expected) {
                if (array_key_exists($key, $value)
                    && (!is_string($value[$key]) || $value[$key] !== $expected)) {
                    throw new DomainException('foreign_scope');
                }
            }
            $id = self::identifier($value['id'] ?? null, 'invalid_value_id');
            $code = self::identifier($value['code'] ?? null, 'invalid_code');
            $label = $value['label'] ?? null;
            if (!is_string($label) || trim($label) === '' || mb_strlen(trim($label)) > self::MAX_LABEL_LENGTH) {
                throw new DomainException('invalid_label');
            }
            $parentId = $value['parentId'] ?? null;
            if ($parentId !== null) {
                $parentId = self::identifier($parentId, 'invalid_parent');
            }
            if (isset($byId[$id])) {
                throw new DomainException('duplicate_value_id');
            }
            $codeKey = strtolower($code);
            if (isset($codes[$codeKey])) {
                throw new DomainException('duplicate_code');
            }
            $codes[$codeKey] = true;
            $status = $value['status'] ?? self::STATUS_ACTIVE;
            if (!in_array($status, [self::STATUS_ACTIVE, self::STATUS_ARCHIVED], true)) {
                throw new DomainException('invalid_status');
            }
            $revision = $value['revision'] ?? 1;
            if (!is_int($revision) || $revision < 1) {
                throw new DomainException('invalid_revision');
            }
            $from = self::date($value['effectiveFrom'] ?? null);
            $to = self::date($value['effectiveTo'] ?? null);
            if ($from !== null && $to !== null && $to < $from) {
                throw new DomainException('invalid_effective_range');
            }
            $byId[$id] = [
                'id' => $id, 'code' => $code, 'label' => trim($label), 'parentId' => $parentId,
                'status' => $status, 'revision' => $revision, 'effectiveFrom' => $from, 'effectiveTo' => $to,
            ];
        }
        foreach ($byId as $value) {
            if ($value['parentId'] !== null && !isset($byId[$value['parentId']])) {
                // Absent from this workspace/definition tree, so unknown or foreign.
                throw new DomainException('foreign_parent');
            }
        }
        self::assertAcyclicAndBounded($byId);
        return new self($workspace, $definition, $byId);
    }

    /**
     * Returns a new validated hierarchy including a candidate value.
     *
     * @param array<string,mixed> $value
     */
    public function withValue(array $value): self {
        return self::fromValues($this->workspaceId, $this->definitionId, [...array_values($this->values), $value]);
    }

    /**
     * Returns a new validated hierarchy where one value is reparented and/or relabeled.
     * The stable ID and code are kept, so references and historical meaning are unchanged.
     */
    public function withRevision(string $id, string $label, ?string $parentId, ?int $expectedRevision = null): self {
        return $this->mutate($id, $expectedRevision, static function (array $value) use ($label, $parentId): array {
            $value['label'] = $label;
            $value['parentId'] = $parentId;
            return $value;
        });
    }

    /**
     * Archives or restores a value. The value stays in the tree and remains
     * resolvable by ID, so facts that already reference it stay valid.
     */
    public function withArchived(string $id, bool $archived, ?int $expectedRevision = null): self {
        return $this->mutate($id, $expectedRevision, static function (array $value) use ($archived): array {
            $value['status'] = $archived ? self::STATUS_ARCHIVED : self::STATUS_ACTIVE;
            return $value;
        });
    }

    /** Whether a value may be chosen for new facts: it and all ancestors are active. */
    public function isSelectable(string $id): bool {
        foreach ([$id, ...$this->ancestors($id)] as $candidate) {
            if ($this->values[$candidate]['status'] !== self::STATUS_ARCHIVED) {
                continue;
            }
            return false;
        }
        return true;
    }

    /**
     * @param callable(array<string,mixed>):array<string,mixed> $change
     */
    private function mutate(string $id, ?int $expectedRevision, callable $change): self {
        if (!isset($this->values[$id])) {
            throw new DomainException('unknown_value');
        }
        if ($expectedRevision !== null && $this->values[$id]['revision'] !== $expectedRevision) {
            throw new DomainException('stale_revision');
        }
        $values = array_values($this->values);
        foreach ($values as $index => $value) {
            if ($value['id'] === $id) {
                $value = $change($value);
                $value['revision']++;
                $values[$index] = $value;
            }
        }
        return self::fromValues($this->workspaceId, $this->definitionId, $values);
    }

    private static function date(mixed $value): ?string {
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) !== 1) {
            throw new DomainException('invalid_effective_date');
        }
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($parsed === false || $parsed->format('Y-m-d') !== $value) {
            throw new DomainException('invalid_effective_date');
        }
        return $value;
    }

    public function has(string $id): bool {
        return isset($this->values[$id]);
    }

    /** @return array{id:string,code:string,label:string,parentId:?string,status:string,revision:int,effectiveFrom:?string,effectiveTo:?string} */
    public function get(string $id): array {
        return $this->values[$id] ?? throw new DomainException('unknown_value');
    }

    /** Depth of a value; a root has depth 1. */
    public function depth(string $id): int {
        return count($this->ancestors($id)) + 1;
    }

    /** @return list<string> ancestor IDs from nearest parent to root */
    public function ancestors(string $id): array {
        $current = $this->get($id)['parentId'];
        $path = [];
        while ($current !== null) {
            $path[] = $current;
            $current = $this->values[$current]['parentId'];
        }
        return $path;
    }

    /** @return list<array{id:string,code:string,label:string,parentId:?string,status:string,revision:int,effectiveFrom:?string,effectiveTo:?string}> */
    public function toArray(): array {
        return array_values($this->values);
    }

    /** @param array<string,array{id:string,code:string,label:string,parentId:?string}> $byId */
    private static function assertAcyclicAndBounded(array $byId): void {
        foreach ($byId as $start) {
            $seen = [$start['id'] => true];
            $depth = 1;
            $parentId = $start['parentId'];
            while ($parentId !== null) {
                if (isset($seen[$parentId])) {
                    throw new DomainException('hierarchy_cycle');
                }
                if (++$depth > self::MAX_DEPTH) {
                    throw new DomainException('hierarchy_too_deep');
                }
                $seen[$parentId] = true;
                $parentId = $byId[$parentId]['parentId'];
            }
        }
    }

    private static function identifier(mixed $value, string $error): string {
        if (!is_string($value)
            || strlen($value) > self::MAX_CODE_LENGTH
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/D', $value) !== 1) {
            throw new DomainException($error);
        }
        return $value;
    }
}
