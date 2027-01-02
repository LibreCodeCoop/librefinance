<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Records;

use DomainException;
use OCA\LibreFinance\Service\CustomFieldService;

/**
 * Columns a sheet of contacts or items can have, how a heading is recognized and what a cell becomes.
 * Custom fields are the columns custom_<id>. Pure: labels in the person's language come in as an argument.
 */
final class RecordFields {
    /** field => [type, label, other headings (folded)] */
    private const CONTACTS = [
        'name' => ['text', 'Name', ['nome', 'razao social', 'nome completo', 'cliente', 'fornecedor']],
        'kind' => ['kind', 'Type', ['tipo']],
        'email' => ['text', 'Email', ['e-mail', 'mail']],
        'taxId' => ['text', 'Tax ID', ['cpf', 'cnpj', 'cpf/cnpj', 'cnpj/cpf', 'documento', 'documento fiscal']],
        'contactPerson' => ['text', 'Contact person', ['pessoa de contato', 'contato']],
        'phone' => ['text', 'Phone', ['telefone', 'celular', 'fone']],
        'website' => ['text', 'Website', ['site']],
        'billing.line1' => ['text', 'Address line 1', ['endereco', 'logradouro', 'address']],
        'billing.line2' => ['text', 'Address line 2', ['complemento']],
        'billing.city' => ['text', 'City', ['cidade', 'municipio']],
        'billing.region' => ['text', 'State or region', ['estado', 'uf', 'state', 'region']],
        'billing.postalCode' => ['text', 'Postal code', ['cep', 'zip', 'zip code']],
        'billing.country' => ['country', 'Country', ['pais']],
        'shipping.line1' => ['text', 'Delivery address line 1', ['endereco de entrega']],
        'shipping.line2' => ['text', 'Delivery address line 2', []],
        'shipping.city' => ['text', 'Delivery city', []],
        'shipping.region' => ['text', 'Delivery state or region', []],
        'shipping.postalCode' => ['text', 'Delivery postal code', []],
        'shipping.country' => ['country', 'Delivery country', []],
        'active' => ['boolean', 'Active', ['ativo', 'status', 'situacao']],
    ];
    private const ITEMS = [
        'sku' => ['text', 'Code/SKU', ['sku', 'codigo', 'code', 'referencia']],
        'name' => ['text', 'Name', ['nome', 'produto', 'servico', 'item', 'product', 'service']],
        'kind' => ['kind', 'Type', ['tipo']],
        'description' => ['text', 'Description', ['descricao']],
        'unitCode' => ['text', 'Unit code', ['codigo da unidade']],
        'unitLabel' => ['text', 'Unit', ['unidade', 'un']],
        'unitPrice' => ['money', 'Unit price', ['preco', 'preco unitario', 'valor', 'valor unitario', 'price']],
        'salePrice' => ['money', 'Sale price', ['preco de venda']],
        'purchasePrice' => ['money', 'Purchase price', ['preco de compra', 'custo', 'cost']],
        'active' => ['boolean', 'Active', ['ativo', 'status', 'situacao']],
    ];
    private const KINDS = [
        'contacts' => [
            'customer' => ['Customer', ['cliente']],
            'vendor' => ['Supplier', ['fornecedor', 'vendor']],
            'both' => ['Customer and supplier', ['ambos', 'both', 'cliente e fornecedor', 'cliente/fornecedor']],
            'payee' => ['Payee', ['favorecido']],
        ],
        'items' => [
            'product' => ['Product', ['produto']],
            'service' => ['Service', ['servico']],
        ],
    ];
    /** Custom field types a sheet can carry; the others are left out of the columns. */
    private const CUSTOM = ['text', 'textarea', 'email', 'url', 'integer', 'number', 'date', 'boolean', 'select'];

    /** @var array<string,array{type:string,label:string,aliases:list<string>,options:list<string>}> */
    private array $fields = [];

    /**
     * @param string $kind contacts or items
     * @param list<array<string,mixed>> $custom active custom field definitions
     * @param callable(string):string $translate
     */
    public function __construct(public readonly string $kind, array $custom, callable $translate) {
        $known = match ($kind) {
            'contacts' => self::CONTACTS,
            'items' => self::ITEMS,
            default => throw new DomainException('invalid_record_kind'),
        };
        $taken = [];
        foreach ($known as $field => [$type, $label, $aliases]) {
            $shown = $translate($label);
            $this->fields[$field] = ['type' => $type, 'label' => $shown, 'options' => [],
                'aliases' => [CellReader::fold($field), CellReader::fold($label), CellReader::fold($shown), ...$aliases]];
            array_push($taken, ...$this->fields[$field]['aliases']);
        }
        foreach ($custom as $definition) {
            if (!in_array($definition['type'], self::CUSTOM, true)) {
                continue;
            }
            $label = (string)$definition['label'];
            $long = $label . ' (' . $definition['key'] . ')';
            // Two columns never share a heading: the key tells them apart.
            $unique = !in_array(CellReader::fold($label), $taken, true);
            $taken[] = CellReader::fold($label);
            $field = 'custom_' . $definition['id'];
            $this->fields[$field] = ['type' => (string)$definition['type'], 'label' => $unique ? $label : $long,
                'options' => $definition['options'],
                'aliases' => [$field, CellReader::fold($long), CellReader::fold((string)$definition['key']),
                    ...($unique ? [CellReader::fold($label)] : [])]];
        }
    }

    /** @return array<string,string> field => heading in the person's language */
    public function labels(): array {
        return array_map(static fn(array $field): string => $field['label'], $this->fields);
    }

    /** @return list<string> */
    public function required(): array {
        return $this->kind === 'contacts' ? ['name'] : ['sku', 'name', 'unitPrice'];
    }

    /**
     * Fields recognized in the headings. The first column with a heading wins.
     *
     * @param list<string> $header
     * @return array<string,int> field => column
     */
    public function match(array $header): array {
        $header = array_map(CellReader::fold(...), $header);
        $mapping = [];
        foreach ($this->fields as $field => $about) {
            foreach ($about['aliases'] as $alias) {
                $column = array_search($alias, $header, true);
                if ($column !== false && !in_array($column, $mapping, true)) {
                    $mapping[$field] = $column;
                    break;
                }
            }
        }
        return $mapping;
    }

    /**
     * @param array<array-key,mixed> $mapping field => column
     * @return array<string,int> the same, checked
     */
    public function mapping(array $mapping, int $columns): array {
        foreach ($mapping as $field => $column) {
            if (!isset($this->fields[$field]) || !is_int($column) || $column < 0 || $column >= $columns) {
                throw new DomainException('invalid_sheet_mapping');
            }
        }
        if (count(array_unique($mapping)) !== count($mapping)) {
            throw new DomainException('invalid_sheet_mapping');
        }
        return $mapping;
    }

    /**
     * What a cell means. Empty is null: it never erases what a record already has.
     *
     * @return string|int|bool|null
     */
    public function value(string $field, string $cell, CellReader $reader, string $currency, int $precision): string|int|bool|null {
        if ($cell === '') {
            return null;
        }
        $code = 'invalid_' . (str_starts_with($field, 'custom_') ? 'custom_field_value' : self::snake($field));
        // A document or code a spreadsheet already turned into 1,23E+13 has lost its digits.
        if (in_array($field, ['taxId', 'sku'], true) && preg_match('/^\d(?:[.,]\d+)?E\+?\d+$/iD', $cell)) {
            throw new DomainException('number_lost_digits');
        }
        $value = match ($this->fields[$field]['type']) {
            'money' => $reader->money($cell, $currency, $precision, $code),
            'number' => $reader->decimal($cell, $code),
            'date' => $reader->date($cell, $code),
            'boolean' => $reader->boolean($cell, $code),
            'kind' => $this->kindOf($cell),
            'country' => in_array(CellReader::fold($cell), ['brasil', 'brazil'], true) ? 'BR' : strtoupper($cell),
            'select' => $this->option($field, $cell) ?? throw new DomainException($code),
            default => $cell,
        };
        if (str_starts_with($field, 'custom_')
            && !CustomFieldService::acceptsExactly($this->fields[$field]['type'], $this->fields[$field]['options'], $value)) {
            throw new DomainException($code);
        }
        return $value;
    }

    /** The text of a stored value that value() reads back. @param callable(string):string $translate */
    public function text(string $field, string|int|bool|null $value, CellReader $reader, int $precision, callable $translate): string {
        if ($value === null || $value === '') {
            return '';
        }
        return match ($this->fields[$field]['type']) {
            'money' => $reader->amount((int)$value, $precision),
            'number' => $reader->number((string)$value),
            'boolean' => $value ? $translate('Yes') : $translate('No'),
            'kind' => isset(self::KINDS[$this->kind][$value]) ? $translate(self::KINDS[$this->kind][$value][0]) : (string)$value,
            default => (string)$value,
        };
    }

    public static function validKind(string $kind, string $value): bool {
        return isset(self::KINDS[$kind][$value]);
    }

    private function kindOf(string $cell): string {
        $word = CellReader::fold($cell);
        foreach (self::KINDS[$this->kind] as $kind => [$label, $aliases]) {
            if ($word === $kind || $word === CellReader::fold($label) || in_array($word, $aliases, true)) {
                return $kind;
            }
        }
        throw new DomainException($this->kind === 'contacts' ? 'invalid_contact_kind' : 'invalid_item_kind');
    }

    private function option(string $field, string $cell): ?string {
        foreach ($this->fields[$field]['options'] as $option) {
            if (CellReader::fold((string)$option) === CellReader::fold($cell)) {
                return (string)$option;
            }
        }
        return null;
    }

    private static function snake(string $field): string {
        return strtolower((string)preg_replace('/[A-Z]/', '_$0', str_replace('.', '_', $field)));
    }
}
