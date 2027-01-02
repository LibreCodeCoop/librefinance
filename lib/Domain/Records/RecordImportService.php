<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Records;

use DomainException;
use OCA\LibreFinance\Domain\Currency\CurrencyMetadata;
use OCA\LibreFinance\Domain\Invoicing\CatalogItemPricing;
use OCA\LibreFinance\Service\AccessService;
use OCA\LibreFinance\Service\CatalogService;
use OCA\LibreFinance\Service\ContactProfile;
use OCA\LibreFinance\Service\CustomFieldService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IL10N;

/**
 * Contacts and catalog items from a CSV sheet and back.
 *
 * The sheet is sent again with every call and read again: nothing is staged on the server and the preview
 * saves nothing. Each row is saved in its own transaction together with a mark of its content, so an
 * interrupted import continues where it stopped and the same sheet never creates a record twice.
 */
final class RecordImportService {
    /** Rows one confirmation saves. The caller sends the rest in further calls. */
    public const BATCH = 100;
    private const ACTIONS = ['create', 'update', 'skip'];
    private const PRICES = ['unitPrice' => 'unit_price_minor', 'salePrice' => 'sale_price_minor',
        'purchasePrice' => 'purchase_price_minor'];
    private const PROFILE = ['contactPerson', 'phone', 'website'];

    public function __construct(private IDBConnection $db, private AccessService $access,
        private CatalogService $catalog, private CustomFieldService $customFields, private IL10N $l10n) {}

    /**
     * @param array<string,mixed> $options mapping, decimal, dates, defaultKind
     * @return array<string,mixed>
     */
    public function preview(int $spaceId, string $kind, string $fileBase64, array $options): array {
        $sheet = $this->read($spaceId, $kind, $fileBase64, $options);
        $rows = $this->analyse($spaceId, $sheet);
        $totals = ['new' => 0, 'duplicate' => 0, 'imported' => 0, 'invalid' => 0];
        $out = [];
        foreach ($rows as $row) {
            $totals[$row['status']]++;
            $out[] = ['row' => $row['row'], 'status' => $row['status'], 'title' => $row['title'],
                'detail' => $row['detail'], 'sameAsRow' => $row['sameAsRow'], 'errors' => $row['errors'],
                'matches' => $row['matches']];
        }
        $labels = $sheet['fields']->labels();
        return ['sha256' => $sheet['sha256'], 'columns' => $sheet['csv']->header, 'mapping' => (object)$sheet['mapping'],
            'fields' => array_map(static fn(string $field): array => ['field' => $field, 'label' => $labels[$field],
                'required' => in_array($field, $sheet['fields']->required(), true)], array_keys($labels)),
            'decimal' => $sheet['decimal'], 'dates' => $sheet['dates'], 'defaultKind' => $sheet['defaultKind'],
            'totals' => $totals, 'rows' => $out];
    }

    /**
     * @param array<string,mixed> $options as in the preview
     * @param array<array-key,mixed> $decisions list of {row, action, id, fingerprint, seen}
     * @return array<string,mixed>
     */
    public function apply(int $spaceId, string $kind, string $fileBase64, string $sha256, array $options, array $decisions): array {
        $sheet = $this->read($spaceId, $kind, $fileBase64, $options);
        if (!hash_equals($sheet['sha256'], $sha256)) {
            throw new DomainException('sheet_changed');
        }
        if ($decisions === [] || count($decisions) > self::BATCH || !array_is_list($decisions)) {
            throw new DomainException('invalid_sheet_decisions');
        }
        $chosen = [];
        foreach ($decisions as $decision) {
            $row = is_array($decision) ? ($decision['row'] ?? null) : null;
            if (!is_int($row) || isset($chosen[$row]) || !isset($sheet['csv']->rows[$row])
                || !in_array($decision['action'] ?? null, self::ACTIONS, true)) {
                throw new DomainException('invalid_sheet_decisions');
            }
            $chosen[$row] = $decision;
        }
        $rows = [];
        foreach ($this->analyse($spaceId, $sheet) as $row) {
            $rows[$row['row']] = $row;
        }
        $own = array_values(array_filter(array_column($rows, 'importedAs')));
        $results = [];
        foreach ($chosen as $number => $decision) {
            $results[] = ['row' => $number, 'title' => $rows[$number]['title'],
                ...$this->save($spaceId, $sheet, $rows[$number], $decision, $own)];
        }
        return ['results' => $results];
    }

    /** @return array{name:string,content:string} */
    public function export(int $spaceId, string $kind, bool $template): array {
        $this->access->requireFinancialCapability($spaceId, $kind === 'contacts' ? 'contacts.read' : 'items.read');
        $fields = $this->fields($spaceId, $kind);
        [, $precision] = $this->currency($spaceId);
        $decimal = $this->localDecimal();
        $reader = new CellReader($decimal, 'dmy');
        $labels = $fields->labels();
        $rows = (function () use ($spaceId, $kind, $template, $fields, $labels, $reader, $precision): \Generator {
            yield array_values($labels);
            for ($after = 0; !$template;) {
                $records = $this->records($spaceId, $kind, $after);
                if ($records === []) {
                    return;
                }
                foreach ($records as $id => $record) {
                    $after = $id;
                    yield array_map(fn(string $field): string => $fields->text($field, $record[$field] ?? null,
                        $reader, $precision, $this->translate(...)), array_keys($labels));
                }
            }
        })();
        return ['name' => ($template ? $kind . '-template' : $kind) . '.csv',
            'content' => CsvSheet::write($rows, $decimal === ',' ? ';' : ',')];
    }

    /** @return array<string,mixed> */
    private function read(int $spaceId, string $kind, string $fileBase64, array $options): array {
        if (!in_array($kind, ['contacts', 'items'], true)) {
            $this->access->requireRole($spaceId);
            throw new DomainException('invalid_record_kind');
        }
        $this->access->requireFinancialCapability($spaceId, $kind === 'contacts' ? 'contacts.manage' : 'items.manage');
        if (strlen($fileBase64) > CsvSheet::MAX_BYTES * 4 / 3 + 8) {
            throw new DomainException('sheet_too_large');
        }
        $bytes = base64_decode($fileBase64, true);
        if ($bytes === false) {
            throw new DomainException('sheet_not_csv');
        }
        $csv = CsvSheet::parse($bytes);
        $fields = $this->fields($spaceId, $kind);
        $mapping = $options['mapping'] === null ? $fields->match($csv->header)
            : $fields->mapping($options['mapping'], count($csv->header));
        // A sheet separated by semicolons comes from a place that writes decimals with a comma.
        $decimal = $options['decimal'] !== '' ? $options['decimal']
            : match ($csv->delimiter) { ';' => ',', ',' => '.', default => $this->localDecimal() };
        $dates = $options['dates'] !== '' ? $options['dates'] : 'dmy';
        $defaultKind = $options['defaultKind'] !== '' ? $options['defaultKind'] : ($kind === 'contacts' ? 'customer' : 'product');
        if (!RecordFields::validKind($kind, $defaultKind)) {
            throw new DomainException('invalid_sheet_options');
        }
        return ['kind' => $kind, 'csv' => $csv, 'fields' => $fields, 'mapping' => $mapping, 'decimal' => $decimal,
            'dates' => $dates, 'defaultKind' => $defaultKind, 'sha256' => hash('sha256', $bytes)];
    }

    /**
     * Every row with what it means and what it looks like among the stored records and the rows above it.
     *
     * @param array<string,mixed> $sheet
     * @return list<array<string,mixed>>
     */
    private function analyse(int $spaceId, array $sheet): array {
        [$currency, $precision] = $this->currency($spaceId);
        $reader = new CellReader($sheet['decimal'], $sheet['dates']);
        $rows = [];
        $repeated = [];
        foreach ($sheet['csv']->rows as $number => $cells) {
            $values = $errors = [];
            foreach ($sheet['mapping'] as $field => $column) {
                try {
                    $value = $sheet['fields']->value($field, $cells[$column] ?? '', $reader, $currency, $precision);
                    if ($value !== null) {
                        $this->check($field, $value);
                        $values[$field] = $field === 'sku' ? strtoupper((string)$value) : $value;
                    }
                } catch (DomainException $e) {
                    $errors[] = ['field' => $field, 'code' => $e->getMessage()];
                }
            }
            foreach (['name', ...($sheet['kind'] === 'items' ? ['sku'] : [])] as $field) {
                if (!isset($values[$field]) && !in_array($field, array_column($errors, 'field'), true)) {
                    $errors[] = ['field' => $field, 'code' => 'required'];
                }
            }
            // The mark of a row: its content and how many equal rows came before, not its line or file.
            $content = json_encode([$sheet['kind'], $values], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $repeated[$content] = ($repeated[$content] ?? 0) + 1;
            $rows[] = ['row' => $number, 'values' => $values, 'errors' => $errors,
                'key' => hash('sha256', $content . '#' . $repeated[$content])];
        }
        $done = $this->imported($spaceId, array_column($rows, 'key'));
        $stored = $this->index($spaceId, $sheet['kind']);
        $seen = ['taxId' => [], 'email' => [], 'name' => [], 'sku' => []];
        foreach ($rows as &$row) {
            $values = $row['values'];
            $row['title'] = (string)($values['name'] ?? '');
            $row['detail'] = (string)($sheet['kind'] === 'items' ? ($values['sku'] ?? '')
                : ($values['taxId'] ?? $values['email'] ?? ''));
            $row['sameAsRow'] = null;
            $row['matches'] = [];
            $ids = [];
            foreach (self::identities($sheet['kind'], $values) as $by => $identity) {
                foreach ($stored[$by][$identity] ?? [] as $id) {
                    if (!isset($ids[$id]) && !($by !== 'taxId' && self::otherTaxId($values, $stored['tax'][$id] ?? null))) {
                        $ids[$id] = $by;
                    }
                }
                foreach ($seen[$by][$identity] ?? [] as [$number, $tax]) {
                    if ($by === 'taxId' || !self::otherTaxId($values, $tax)) {
                        $row['sameAsRow'] ??= $number;
                    }
                }
                $seen[$by][$identity][] = [$row['row'], $values['taxId'] ?? null];
            }
            $row['ids'] = array_slice($ids, 0, 3, true);
            $row['importedAs'] = $done[$row['key']] ?? null;
        }
        unset($row);
        // Only the records some row matches are read in full.
        $records = [];
        foreach (array_chunk(array_values(array_unique(array_merge([], ...array_map(
            static fn(array $row): array => array_keys($row['ids']), $rows)))), 500) as $chunk) {
            $records += $this->records($spaceId, $sheet['kind'], 0, $chunk);
        }
        $translate = $this->translate(...);
        foreach ($rows as &$row) {
            foreach ($row['ids'] as $id => $by) {
                $record = $records[$id] ?? null;
                if ($record === null) {
                    continue;
                }
                $changes = [];
                foreach ($row['values'] as $field => $value) {
                    if (($record[$field] ?? null) !== $value) {
                        $changes[] = ['field' => $field,
                            'from' => $sheet['fields']->text($field, $record[$field] ?? null, $reader, $precision, $translate),
                            'to' => $sheet['fields']->text($field, $value, $reader, $precision, $translate)];
                    }
                }
                $row['matches'][] = ['id' => $id, 'name' => (string)$record['name'], 'by' => $by,
                    'fingerprint' => self::fingerprint($record), 'changes' => $changes];
            }
            $row['status'] = match (true) {
                $row['errors'] !== [] => 'invalid',
                $row['importedAs'] !== null => 'imported',
                $row['matches'] !== [] || $row['sameAsRow'] !== null => 'duplicate',
                default => 'new',
            };
            // An item cannot be created without its price, but an update may leave the price as it is.
            if ($row['status'] === 'new' && $sheet['kind'] === 'items' && !isset($row['values']['unitPrice'])) {
                $row['status'] = 'invalid';
                $row['errors'][] = ['field' => 'unitPrice', 'code' => 'required'];
            }
        }
        unset($row);
        return $rows;
    }

    /**
     * @param array<string,mixed> $sheet
     * @param array<string,mixed> $row
     * @param array<string,mixed> $decision
     * @param list<int> $own records created from this sheet
     * @return array{result:string,id:?int,error:?string}
     */
    private function save(int $spaceId, array $sheet, array $row, array $decision, array $own): array {
        $result = static fn(string $result, ?int $id = null, ?string $error = null): array =>
            ['result' => $result, 'id' => $id, 'error' => $error];
        if ($decision['action'] === 'skip') {
            return $result('skipped');
        }
        if ($row['status'] === 'invalid') {
            return $result('rejected', null, $row['errors'][0]['code']);
        }
        try {
            if ($decision['action'] === 'update') {
                $match = array_values(array_filter($row['matches'],
                    static fn(array $match): bool => $match['id'] === ($decision['id'] ?? null)))[0] ?? null;
                if ($match === null || !is_string($decision['fingerprint'] ?? null)) {
                    return $result('rejected', null, 'record_not_matched');
                }
                if ($match['changes'] === []) {
                    return $result('skipped', $match['id']);
                }
                $this->update($spaceId, $sheet['kind'], $match['id'], $decision['fingerprint'], $row['values']);
                return $result('updated', $match['id']);
            }
            // The same row of an interrupted or repeated import: the record is already there.
            if ($row['importedAs'] !== null) {
                return $result('skipped', $row['importedAs']);
            }
            // A look-alike the person did not see in the preview stops the creation. Records that came from
            // other rows of this sheet were seen there, as rows.
            $known = [...(is_array($decision['seen'] ?? null) ? $decision['seen'] : []), ...$own];
            if (array_diff(array_column($row['matches'], 'id'), $known) !== []) {
                return $result('rejected', null, 'record_appeared');
            }
            $id = $this->create($spaceId, $sheet, $row);
            return $id === null ? $result('skipped') : $result('created', $id);
        } catch (DomainException $e) {
            // Access problems end the whole request; a problem of one row does not stop the others.
            if (in_array($e->getMessage(), ['authentication_required', 'permission_denied', 'space_not_found', 'space_archived'], true)) {
                throw $e;
            }
            return $result('rejected', null, $e->getMessage());
        }
    }

    /** @return ?int the new record, or null when the same row was saved meanwhile */
    private function create(int $spaceId, array $sheet, array $row): ?int {
        $values = $row['values'];
        $this->db->beginTransaction();
        try {
            // The unique mark comes first: of two equal requests, one creates and the other stops here.
            if ($this->db->insertIgnoreConflict('lf_import_rows', ['space_id' => $spaceId, 'kind' => $sheet['kind'],
                'row_key' => $row['key'], 'entity_id' => 0, 'created_at' => time()]) === 0) {
                $this->db->rollBack();
                return null;
            }
            $kind = (string)($values['kind'] ?? $sheet['defaultKind']);
            $custom = self::custom($values);
            if ($sheet['kind'] === 'contacts') {
                $id = (int)$this->catalog->createContact($spaceId, (string)$values['name'], $kind, $values['email'] ?? null,
                    $values['taxId'] ?? null, $custom, self::profile($values), $values['active'] ?? true)['id'];
            } else {
                if (!isset($values['unitPrice'])) {
                    throw new DomainException('invalid_unit_price');
                }
                $item = $this->catalog->createItem($spaceId, (string)$values['sku'], (string)$values['name'], $kind,
                    $values['unitPrice'], $values['description'] ?? null, $custom, self::pricing($values));
                $id = (int)$item['id'];
                if (($values['active'] ?? true) === false) {
                    $this->catalog->updateItem($spaceId, $id, (string)$item['sku'], (string)$item['name'], $kind,
                        $values['unitPrice'], $item['description'], false);
                }
            }
            $qb = $this->db->getQueryBuilder();
            $qb->update('lf_import_rows')->set('entity_id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT))
                ->where($qb->expr()->eq('space_id', $qb->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($qb->expr()->eq('kind', $qb->createNamedParameter($sheet['kind'])))
                ->andWhere($qb->expr()->eq('row_key', $qb->createNamedParameter($row['key'])));
            $qb->executeStatement();
            $this->db->commit();
            return $id;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** Only the columns of the sheet with a value replace something, and only if the record is as the preview showed it. */
    private function update(int $spaceId, string $kind, int $id, string $fingerprint, array $values): void {
        $this->db->beginTransaction();
        try {
            // Writing first takes the row lock on every database before the values are compared.
            $qb = $this->db->getQueryBuilder();
            $qb->update($kind === 'contacts' ? 'lf_contacts' : 'lf_items')->set('space_id', 'space_id')
                ->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
                ->andWhere($qb->expr()->eq('space_id', $qb->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
            $qb->executeStatement();
            $record = $this->records($spaceId, $kind, 0, [$id])[$id] ?? null;
            if ($record === null || !hash_equals(self::fingerprint($record), $fingerprint)) {
                throw new DomainException('record_changed');
            }
            $new = [...$record, ...$values];
            if ($kind === 'contacts') {
                $this->catalog->updateContact($spaceId, $id, (string)$new['name'], (string)$new['kind'], $new['email'],
                    $new['taxId'], $values['active'] ?? null, self::custom($values), self::profile($values));
            } else {
                if ($record['currency'] !== $this->currency($spaceId)[0] && array_intersect_key($values, self::PRICES) !== []) {
                    throw new DomainException('currency_mismatch');
                }
                $this->catalog->updateItem($spaceId, $id, (string)$new['sku'], (string)$new['name'], (string)$new['kind'],
                    (int)$new['unitPrice'], $new['description'], (bool)$new['active'], self::custom($values), self::pricing($values));
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** The rules of a save, so the preview already names the problem and its column. */
    private function check(string $field, mixed $value): void {
        if (in_array($field, ['name', 'email', 'taxId', 'sku', 'description'], true)) {
            $this->catalog->checkField($field, (string)$value);
        } elseif (in_array($field, self::PROFILE, true) || str_contains($field, '.')) {
            ContactProfile::patch(self::profile([$field => $value]));
        } elseif (in_array($field, ['unitCode', 'unitLabel'], true)) {
            CatalogItemPricing::normalize(['kind' => 'product', 'unit_price_minor' => 0, ...self::pricing([$field => $value])]);
        }
    }

    /** @return array<string,mixed> nested profile input of the contact service */
    private static function profile(array $values): array {
        $profile = array_intersect_key($values, array_flip(self::PROFILE));
        foreach ($values as $field => $value) {
            if (str_contains($field, '.')) {
                [$address, $part] = explode('.', $field, 2);
                $profile[$address . 'Address'][$part] = $value;
            }
        }
        return $profile;
    }

    /** @return array<string,mixed> */
    private static function pricing(array $values): array {
        $out = [];
        foreach (['unitCode' => 'unit_code', 'unitLabel' => 'unit_label', 'salePrice' => 'sale_price_minor',
            'purchasePrice' => 'purchase_price_minor'] as $field => $column) {
            if (isset($values[$field])) {
                $out[$column] = $values[$field];
            }
        }
        return $out;
    }

    /** @return array<string,mixed> custom field id => value */
    private static function custom(array $values): array {
        $out = [];
        foreach ($values as $field => $value) {
            if (str_starts_with($field, 'custom_')) {
                $out[substr($field, 7)] = $value;
            }
        }
        return $out;
    }

    /** What two records of the same person or product share. Compared one by one, from the strongest. */
    private static function identities(string $kind, array $values): array {
        if ($kind === 'items') {
            return array_filter(['sku' => (string)($values['sku'] ?? ''), 'name' => CellReader::fold((string)($values['name'] ?? ''))],
                static fn(string $value): bool => $value !== '');
        }
        return array_filter(['taxId' => self::taxId($values['taxId'] ?? null),
            'email' => mb_strtolower((string)($values['email'] ?? '')),
            'name' => CellReader::fold((string)($values['name'] ?? ''))], static fn(string $value): bool => $value !== '');
    }

    private static function taxId(mixed $value): string {
        return strtoupper((string)preg_replace('/[^A-Za-z0-9]/', '', (string)$value));
    }

    /** Two different documents are two different people, even with the same name or e-mail. */
    private static function otherTaxId(array $values, mixed $stored): bool {
        $one = self::taxId($values['taxId'] ?? null);
        $two = self::taxId($stored);
        return $one !== '' && $two !== '' && $one !== $two;
    }

    private static function fingerprint(array $record): string {
        ksort($record);
        return hash('sha256', json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /**
     * Identity => record ids of the whole workspace; only the few columns needed.
     *
     * @return array<string,array<array-key,mixed>>
     */
    private function index(int $spaceId, string $kind): array {
        $contacts = $kind === 'contacts';
        $qb = $this->db->getQueryBuilder();
        $qb->select('id', 'name', ...($contacts ? ['email', 'tax_id'] : ['sku']))
            ->from($contacts ? 'lf_contacts' : 'lf_items')
            ->where($qb->expr()->eq('space_id', $qb->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'ASC');
        $index = ['taxId' => [], 'email' => [], 'name' => [], 'sku' => [], 'tax' => []];
        $result = $qb->executeQuery();
        while (($row = $result->fetchAssociative()) !== false) {
            $id = (int)$row['id'];
            $index['tax'][$id] = $row['tax_id'] ?? null;
            foreach (self::identities($kind, ['name' => $row['name'], 'email' => $row['email'] ?? null,
                'taxId' => $row['tax_id'] ?? null, 'sku' => $row['sku'] ?? null]) as $by => $identity) {
                $index[$by][$identity][] = $id;
            }
        }
        $result->closeCursor();
        return $index;
    }

    /**
     * Records in the shape of the sheet, by id.
     *
     * @param ?list<int> $ids
     * @return array<int,array<string,mixed>>
     */
    private function records(int $spaceId, string $kind, int $after, ?array $ids = null): array {
        if ($ids === []) {
            return [];
        }
        $contacts = $kind === 'contacts';
        $qb = $this->db->getQueryBuilder();
        $qb->select('id', 'name', 'kind', 'active', ...($contacts ? ['email', 'tax_id', ...ContactProfile::columns()]
            : ['sku', 'description', 'currency', 'unit_code', 'unit_label', ...array_values(self::PRICES)]))
            ->from($contacts ? 'lf_contacts' : 'lf_items')
            ->where($qb->expr()->eq('space_id', $qb->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($ids === null ? $qb->expr()->gt('id', $qb->createNamedParameter($after, IQueryBuilder::PARAM_INT))
                : $qb->expr()->in('id', $qb->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))
            ->orderBy('id', 'ASC')->setMaxResults(500);
        $records = [];
        foreach ($qb->executeQuery()->fetchAllAssociative() as $row) {
            $record = ['name' => (string)$row['name'], 'kind' => (string)$row['kind'], 'active' => (bool)$row['active']];
            if ($contacts) {
                $profile = ContactProfile::fromRow($row);
                $record += ['email' => $row['email'], 'taxId' => $row['tax_id'],
                    ...array_intersect_key($profile, array_flip(self::PROFILE))];
                foreach (['billing', 'shipping'] as $address) {
                    foreach ($profile[$address . 'Address'] as $part => $value) {
                        $record[$address . '.' . $part] = $value;
                    }
                }
            } else {
                $record += ['sku' => (string)$row['sku'], 'description' => $row['description'], 'currency' => (string)$row['currency'],
                    'unitCode' => $row['unit_code'], 'unitLabel' => $row['unit_label']];
                foreach (self::PRICES as $field => $column) {
                    $record[$field] = $row[$column] === null ? null : (int)$row[$column];
                }
            }
            $records[(int)$row['id']] = $record;
        }
        foreach ($this->customFields->valuesForEntities($spaceId, $contacts ? 'contact' : 'item', array_keys($records)) as $id => $values) {
            foreach ($values as $field => $value) {
                $records[(int)$id]['custom_' . $field] = $value;
            }
        }
        return $records;
    }

    /**
     * @param list<string> $keys
     * @return array<string,int> row key => record created from it
     */
    private function imported(int $spaceId, array $keys): array {
        $found = [];
        foreach (array_chunk($keys, 500) as $chunk) {
            $qb = $this->db->getQueryBuilder();
            $qb->select('row_key', 'entity_id')->from('lf_import_rows')
                ->where($qb->expr()->eq('space_id', $qb->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($qb->expr()->in('row_key', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)));
            foreach ($qb->executeQuery()->fetchAllAssociative() as $row) {
                $found[(string)$row['row_key']] = (int)$row['entity_id'];
            }
        }
        return $found;
    }

    private function fields(int $spaceId, string $kind): RecordFields {
        if (!in_array($kind, ['contacts', 'items'], true)) {
            throw new DomainException('invalid_record_kind');
        }
        $custom = array_values(array_filter($this->customFields->list($spaceId, $kind === 'contacts' ? 'contact' : 'item')['fields'],
            static fn(array $field): bool => $field['active']));
        return new RecordFields($kind, $custom, $this->translate(...));
    }

    /** @return array{string,int} */
    private function currency(int $spaceId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('currency')->from('lf_spaces')
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $currency = (string)$qb->executeQuery()->fetchOne();
        return [$currency, CurrencyMetadata::supported()[$currency] ?? throw new DomainException('unsupported_currency')];
    }

    private function localDecimal(): string {
        $symbol = (new \NumberFormatter($this->l10n->getLocaleCode(), \NumberFormatter::DECIMAL))
            ->getSymbol(\NumberFormatter::DECIMAL_SEPARATOR_SYMBOL);
        return $symbol === ',' ? ',' : '.';
    }

    private function translate(string $text): string {
        return $this->l10n->t($text);
    }
}
