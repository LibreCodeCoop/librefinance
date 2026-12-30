<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Orders;

use DomainException;
use OCA\LibreFinance\Domain\Invoicing\InvoiceService;
use OCA\LibreFinance\Domain\Quotes\QuoteRules;
use OCA\LibreFinance\Domain\Quotes\QuoteService;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinance\Service\AccessService;
use OCA\LibreFinance\Service\BusinessClock;
use OCA\LibreFinance\Service\WriteService;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Sales orders: what was sold and is still to be delivered or invoiced. An order creates no ledger entry, no receivable and
 * no stock movement; only the invoices made from it do, when a person issues them.
 *
 * Deliveries and invoices are events with quantities by line. What is left is always counted from the events that still
 * stand: an undone delivery and a removed or cancelled invoice give their quantities back.
 */
final class SalesOrderService {
    private const MODULE = 'librefinance_invoicing';
    private const PAGE = 50;
    private const MAX_EVENTS = 500;

    public function __construct(
        private FinanceApi $finance,
        private AccessService $access,
        private InvoiceService $invoices,
        private QuoteService $quotes,
        private IDBConnection $db,
        private WriteService $writer,
        private BusinessClock $clock,
    ) {}

    /** Newest first. $filter: pending (open, with something to deliver or invoice), all, open, closed or cancelled. @return array<string,mixed> */
    public function list(int $spaceId, string $filter = 'pending', int $beforeId = 0): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.read');
        if (!in_array($filter, ['pending', 'all', 'open', 'closed', 'cancelled'], true)) {
            throw new DomainException('invalid_status');
        }
        $status = $filter === 'pending' ? 'open' : $filter;
        $out = [];
        // Complete orders are known only after counting, so pending ones are collected page by page.
        do {
            $q = $this->query('lfi_orders', 'o', $spaceId);
            $q->select('o.*')->selectAlias('c.name', 'contact_name')
                ->leftJoin('o', 'lf_contacts', 'c', $q->expr()->andX($q->expr()->eq('c.id', 'o.contact_id'), $q->expr()->eq('c.space_id', 'o.space_id')))
                ->orderBy('o.id', 'DESC')->setMaxResults(self::PAGE + 1);
            if ($beforeId > 0) {
                $q->andWhere($q->expr()->lt('o.id', $q->createNamedParameter($beforeId, IQueryBuilder::PARAM_INT)));
            }
            if ($status !== 'all') {
                $q->andWhere($q->expr()->eq('o.status', $q->createNamedParameter($status)));
            }
            $rows = $q->executeQuery()->fetchAllAssociative();
            $more = count($rows) > self::PAGE;
            $rows = array_slice($rows, 0, self::PAGE);
            $lines = $this->lines($spaceId, array_map(static fn(array $r): int => (int)$r['id'], $rows));
            foreach ($rows as $row) {
                $beforeId = (int)$row['id'];
                $head = self::head($row, $lines[$beforeId] ?? []);
                if ($filter !== 'pending' || $head['toDeliver'] + $head['toInvoice'] > 0) {
                    $out[] = $head;
                }
                if (count($out) === self::PAGE) {
                    return ['orders' => $out, 'nextBeforeId' => $more || $row !== $rows[array_key_last($rows)] ? $beforeId : null];
                }
            }
        } while ($more);
        return ['orders' => $out, 'nextBeforeId' => null];
    }

    /** @return array<string,mixed> */
    public function show(int $spaceId, int $orderId): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.read');
        $order = $this->order($spaceId, $orderId);
        $lines = $this->lines($spaceId, [$orderId])[$orderId] ?? [];
        $events = [];
        $parts = [];
        $q = $this->query('lfi_order_parts', 'p', $spaceId);
        $q->select('p.event_id', 'p.line_id', 'p.quantity')
            ->innerJoin('p', 'lfi_order_events', 'e', $q->expr()->andX($q->expr()->eq('e.id', 'p.event_id'), $q->expr()->eq('e.space_id', 'p.space_id')))
            ->andWhere($q->expr()->eq('e.order_id', $q->createNamedParameter($orderId, IQueryBuilder::PARAM_INT)))->orderBy('p.id', 'ASC');
        foreach ($q->executeQuery()->fetchAllAssociative() as $part) {
            $parts[(int)$part['event_id']][] = ['lineId' => (int)$part['line_id'], 'quantity' => (int)$part['quantity']];
        }
        $q = $this->query('lfi_order_events', 'e', $spaceId);
        $q->select('e.*', 'i.number', 'i.status')
            ->leftJoin('e', 'lfi_invoices', 'i', $q->expr()->andX($q->expr()->eq('i.id', 'e.invoice_id'), $q->expr()->eq('i.space_id', 'e.space_id')))
            ->andWhere($q->expr()->eq('e.order_id', $q->createNamedParameter($orderId, IQueryBuilder::PARAM_INT)))->orderBy('e.id', 'ASC');
        foreach ($q->executeQuery()->fetchAllAssociative() as $e) {
            $events[] = ['id' => (int)$e['id'], 'kind' => (string)$e['kind'], 'on' => (string)$e['on_date'], 'note' => $e['note'],
                'invoiceId' => $e['invoice_id'] === null ? null : (int)$e['invoice_id'], 'invoiceNumber' => $e['number'], 'invoiceStatus' => $e['status'],
                'counts' => $e['undone_at'] === null && !in_array($e['status'], ['removed', 'cancelled'], true),
                'excessReason' => $e['excess_reason'], 'excessBy' => $e['excess_by'], 'undoneBy' => $e['undone_by'], 'actorUid' => (string)$e['created_by'],
                'createdAt' => (int)$e['created_at'], 'parts' => $parts[(int)$e['id']] ?? []];
        }
        return ['contactName' => $this->contactName($spaceId, (int)$order['contact_id'])] + self::head($order, $lines)
            + ['country' => (string)$order['country'], 'region' => $order['region'], 'lines' => array_values($lines), 'events' => $events];
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public function create(int $spaceId, array $input, string $number = ''): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.manage');
        return $this->insert($spaceId, $this->prepare($spaceId, $input), $number, null);
    }

    /** An order with the content of an accepted quote. Asking again returns the same order. @return array<string,mixed> */
    public function fromQuote(int $spaceId, int $quoteId, string $number = ''): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.manage');
        $quote = $this->quotes->show($spaceId, $quoteId);
        if ($quote['orderId'] !== null) {
            return $this->show($spaceId, $quote['orderId']);
        }
        if ($quote['state'] !== 'accepted' || $quote['invoiceId'] !== null) {
            throw new DomainException('quote_state_conflict');
        }
        // The prices are the ones the customer accepted.
        $values = $this->prepare($spaceId, ['contactId' => $quote['contactId'], 'orderedOn' => $this->clock->today($spaceId), 'country' => $quote['country'],
            'region' => $quote['region'], 'lines' => $quote['lines']]);
        return $this->insert($spaceId, $values, $number, $quote);
    }

    /** Change an order from which nothing was delivered or invoiced yet. @param array<string,mixed> $input @return array<string,mixed> */
    public function update(int $spaceId, int $orderId, int $expectedRevision, array $input): array {
        $this->begin($spaceId, $orderId);
        $values = $this->prepare($spaceId, $input);
        $this->write(function () use ($spaceId, $orderId, $expectedRevision, $values): void {
            $this->move($spaceId, $orderId, $expectedRevision, $values['head']);
            if ($this->eventCount($spaceId, $orderId) > 0) {
                throw new DomainException('order_has_events');
            }
            $q = $this->db->getQueryBuilder();
            $q->delete('lfi_order_lines')->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('order_id', $q->createNamedParameter($orderId, IQueryBuilder::PARAM_INT)))->executeStatement();
            $this->insertLines($spaceId, $orderId, $values['lines']);
            $this->audit($spaceId, 'order.updated', $orderId);
        });
        return $this->show($spaceId, $orderId);
    }

    /** Record what was delivered. It never moves stock; a service is delivered when it was done. @param array<mixed> $parts @return array<string,mixed> */
    public function deliver(int $spaceId, int $orderId, int $expectedRevision, string $requestKey, string $on, array $parts, ?string $note): array {
        $this->begin($spaceId, $orderId);
        $on = QuoteRules::date($on);
        $note = QuoteRules::text($note, 500);
        $hash = self::hash(['delivery', $on, $parts, $note]);
        $this->write(function () use ($spaceId, $orderId, $expectedRevision, $requestKey, $on, $parts, $note, $hash): void {
            if ($this->replay($spaceId, $orderId, $requestKey, $hash) !== null) {
                return;
            }
            $this->move($spaceId, $orderId, $expectedRevision, []);
            $left = array_map(static fn(array $l): int => $l['quantity'] - $l['delivered'], $this->lines($spaceId, [$orderId])[$orderId]);
            $checked = OrderQuantities::parts($parts, $left);
            if ($checked['exceeds']) {
                throw new DomainException('order_quantity_exceeded');
            }
            $this->event($spaceId, $orderId, ['kind' => 'delivery', 'request_key' => $requestKey, 'request_hash' => $hash, 'on_date' => $on, 'note' => $note],
                $checked['parts'], []);
            $this->audit($spaceId, 'order.delivered', $orderId);
        });
        return $this->show($spaceId, $orderId);
    }

    /** Undo a delivery recorded by mistake; the record stays. @return array<string,mixed> */
    public function undoDelivery(int $spaceId, int $orderId, int $expectedRevision, int $eventId): array {
        $this->begin($spaceId, $orderId);
        $this->write(function () use ($spaceId, $orderId, $expectedRevision, $eventId): void {
            $this->move($spaceId, $orderId, $expectedRevision, []);
            $q = $this->db->getQueryBuilder();
            $q->update('lfi_order_events')->set('undone_at', $q->createNamedParameter($this->clock->timestamp(), IQueryBuilder::PARAM_INT))
                ->set('undone_by', $q->createNamedParameter($this->access->uid()))
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('order_id', $q->createNamedParameter($orderId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('id', $q->createNamedParameter($eventId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('kind', $q->createNamedParameter('delivery')))->andWhere($q->expr()->isNull('undone_at'));
            if ($q->executeStatement() !== 1) {
                throw new DomainException('order_event_not_found');
            }
            $this->audit($spaceId, 'order.delivery_undone', $orderId);
        });
        return $this->show($spaceId, $orderId);
    }

    /**
     * One draft invoice with a part of the order. The same request key always returns the same invoice. More than what is left
     * needs a reason, from a person who may issue invoices.
     *
     * @param array<mixed> $parts
     * @return array{invoiceId:int,created:bool,order:array<string,mixed>}
     */
    public function invoice(int $spaceId, int $orderId, int $expectedRevision, string $requestKey, string $number, string $issueOn, string $dueOn,
        array $parts, ?string $excessReason): array {
        $this->begin($spaceId, $orderId);
        $excessReason = QuoteRules::text($excessReason, 500);
        if ($excessReason !== null) {
            $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.issue');
        }
        $hash = self::hash(['invoice', $number, $issueOn, $dueOn, $parts, $excessReason]);
        $result = $this->write(function () use ($spaceId, $orderId, $expectedRevision, $requestKey, $number, $issueOn, $dueOn, $parts, $excessReason, $hash): array {
            $prior = $this->replay($spaceId, $orderId, $requestKey, $hash);
            if ($prior !== null) {
                return ['invoiceId' => (int)$prior['invoice_id'], 'created' => false];
            }
            // The swap comes first: a second person waits here and then sees another revision.
            $this->move($spaceId, $orderId, $expectedRevision, []);
            $order = $this->order($spaceId, $orderId);
            $lines = $this->lines($spaceId, [$orderId])[$orderId];
            $checked = OrderQuantities::parts($parts, array_map(static fn(array $l): int => $l['quantity'] - $l['invoiced'], $lines));
            if ($checked['exceeds'] && $excessReason === null) {
                throw new DomainException('order_quantity_exceeded');
            }
            $discounts = [];
            $rows = [];
            foreach ($checked['parts'] as $id => $quantity) {
                $line = $lines[$id];
                $row = ['quantity' => $quantity] + $line['content'];
                if (is_int($row['discountMinor'] ?? null)) {
                    $discounts[$id] = $row['discountMinor'] = OrderQuantities::discount($row['discountMinor'], $line['quantity'], $line['invoiced'],
                        $line['discountUsed'], $quantity);
                }
                $rows[] = $row;
            }
            $made = $this->invoices->create($spaceId, $number, 'invoice', (int)$order['contact_id'], $issueOn, $dueOn, $rows, (string)$order['country'], $order['region']);
            $this->event($spaceId, $orderId, ['kind' => 'invoice', 'request_key' => $requestKey, 'request_hash' => $hash, 'on_date' => $issueOn,
                'invoice_id' => (int)$made['id'], 'excess_reason' => $checked['exceeds'] ? $excessReason : null,
                'excess_by' => $checked['exceeds'] ? $this->access->uid() : null], $checked['parts'], $discounts);
            $this->audit($spaceId, 'order.invoiced', $orderId);
            return ['invoiceId' => (int)$made['id'], 'created' => true];
        });
        return $result + ['order' => $this->show($spaceId, $orderId)];
    }

    /** Accept that an edited draft invoice has more than what was taken from the order. @return array<string,mixed> */
    public function acceptExcess(int $spaceId, int $orderId, int $invoiceId, string $reason): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.issue');
        $reason = QuoteRules::text($reason, 500) ?? throw new DomainException('reason_required');
        $this->order($spaceId, $orderId);
        $this->write(function () use ($spaceId, $orderId, $invoiceId, $reason): void {
            $q = $this->db->getQueryBuilder();
            $q->update('lfi_order_events')->set('excess_reason', $q->createNamedParameter($reason))->set('excess_by', $q->createNamedParameter($this->access->uid()))
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('order_id', $q->createNamedParameter($orderId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('invoice_id', $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->isNull('excess_reason'));
            if ($q->executeStatement() !== 1) {
                throw new DomainException('order_event_not_found');
            }
            $this->audit($spaceId, 'order.excess_accepted', $orderId);
        });
        return $this->show($spaceId, $orderId);
    }

    /** Close an order that will not be completed, or cancel one that never moved. @return array<string,mixed> */
    public function finish(int $spaceId, int $orderId, int $expectedRevision, string $status, string $reason): array {
        $this->begin($spaceId, $orderId);
        if (!in_array($status, ['closed', 'cancelled'], true)) {
            throw new DomainException('invalid_status');
        }
        $reason = QuoteRules::text($reason, 500) ?? throw new DomainException('reason_required');
        $this->write(function () use ($spaceId, $orderId, $expectedRevision, $status, $reason): void {
            $this->move($spaceId, $orderId, $expectedRevision, ['status' => $status, 'close_reason' => $reason]);
            $lines = $this->lines($spaceId, [$orderId])[$orderId];
            if ($status === 'cancelled' && array_sum(array_column($lines, 'delivered')) + array_sum(array_column($lines, 'invoiced')) > 0) {
                throw new DomainException('order_has_events');
            }
            $this->audit($spaceId, 'order.' . $status, $orderId);
        });
        return $this->show($spaceId, $orderId);
    }

    /** @param array{head:array<string,mixed>,lines:list<array<string,mixed>>} $values @param ?array<string,mixed> $quote @return array<string,mixed> */
    private function insert(int $spaceId, array $values, string $number, ?array $quote): array {
        $number = strtoupper(trim($number));
        $chosen = $number !== '';
        if ($chosen && preg_match('~^[A-Z0-9_./: -]{2,80}$~D', $number) !== 1) {
            throw new DomainException('invalid_order_number');
        }
        for ($attempt = 0; $attempt < 20; $attempt++) {
            try {
                $id = $this->write(function () use ($spaceId, $values, $number, $chosen, $quote, $attempt): int {
                    $this->writer->insert('lfi_orders', ['space_id' => $spaceId, 'number' => $chosen ? $number : $this->nextNumber($spaceId, $attempt),
                        'quote_id' => $quote['id'] ?? null, 'status' => 'open', 'revision' => 1, 'created_by' => $this->access->uid(),
                        'created_at' => $this->clock->timestamp()] + $values['head']);
                    $id = (int)$this->db->lastInsertId('*PREFIX*lfi_orders');
                    $this->insertLines($spaceId, $id, $values['lines']);
                    if ($quote !== null) {
                        $this->quotes->claimForOrder($spaceId, $quote['id'], $quote['revision'], $id);
                    }
                    $this->audit($spaceId, 'order.created', $id);
                    return $id;
                }, 'order_number_conflict');
                return $this->show($spaceId, $id);
            } catch (DomainException $e) {
                // Two people ordered the same quote at once: both get the one order.
                $order = $quote === null ? null : $this->quotes->show($spaceId, $quote['id'])['orderId'];
                if ($order !== null) {
                    return $this->show($spaceId, $order);
                }
                if ($chosen || $e->getMessage() !== 'order_number_conflict') {
                    throw $e;
                }
            }
        }
        throw new DomainException('order_number_conflict');
    }

    /** @param array<string,mixed> $input @return array{head:array<string,mixed>,lines:list<array<string,mixed>>} */
    private function prepare(int $spaceId, array $input): array {
        $region = $input['region'] ?? null;
        $note = $input['note'] ?? null;
        $deliverBy = $input['deliverBy'] ?? null;
        if (!is_int($input['contactId'] ?? null) || !is_string($input['orderedOn'] ?? null) || !is_string($input['country'] ?? null) || !is_array($input['lines'] ?? null)
            || ($region !== null && !is_string($region)) || ($note !== null && !is_string($note)) || ($deliverBy !== null && !is_string($deliverBy))) {
            throw new DomainException('invalid_order');
        }
        $on = QuoteRules::date($input['orderedOn']);
        if ($deliverBy !== null && QuoteRules::date($deliverBy) < $on) {
            throw new DomainException('invalid_order_date');
        }
        $this->finance->requireActiveContact($spaceId, self::MODULE, $input['contactId'], 'invoice');
        $lines = QuoteRules::lines(array_values($input['lines']));
        $country = strtoupper(trim($input['country']));
        $region = $region === null || trim($region) === '' ? null : strtoupper(trim($region));
        $result = $this->invoices->previewDocument($spaceId, $on, $lines, $country, $region);
        return ['head' => ['contact_id' => $input['contactId'], 'ordered_on' => $on, 'deliver_by' => $deliverBy, 'country' => $country, 'region' => $region,
            'currency' => $this->finance->currency($spaceId, self::MODULE), 'total_minor' => $result['totals']['totalMinor'], 'note' => QuoteRules::text($note, 500)],
            'lines' => array_map(static fn(array $d, array $line): array => ['description' => $d['description'],
                'quantity' => $d['quantity'], 'total_minor' => $d['total_minor'],
                'content' => json_encode(array_diff_key($line, ['quantity' => true]), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)], $result['details'], $lines)];
    }

    /** @param list<array<string,mixed>> $lines */
    private function insertLines(int $spaceId, int $orderId, array $lines): void {
        foreach ($lines as $index => $line) {
            $this->writer->insert('lfi_order_lines', ['space_id' => $spaceId, 'order_id' => $orderId, 'position' => $index + 1] + $line);
        }
    }

    /** @param array<string,scalar|null> $values @param array<int,int> $parts @param array<int,int> $discounts */
    private function event(int $spaceId, int $orderId, array $values, array $parts, array $discounts): void {
        if ($this->eventCount($spaceId, $orderId) >= self::MAX_EVENTS) {
            throw new DomainException('order_event_limit');
        }
        $this->writer->insert('lfi_order_events', ['space_id' => $spaceId, 'order_id' => $orderId, 'created_by' => $this->access->uid(),
            'created_at' => $this->clock->timestamp()] + $values);
        $event = (int)$this->db->lastInsertId('*PREFIX*lfi_order_events');
        foreach ($parts as $line => $quantity) {
            $this->writer->insert('lfi_order_parts', ['space_id' => $spaceId, 'event_id' => $event, 'line_id' => $line, 'quantity' => $quantity,
                'discount_minor' => $discounts[$line] ?? 0]);
        }
    }

    /** An event already recorded under this key, or null. @return ?array<string,mixed> */
    private function replay(int $spaceId, int $orderId, string $key, string $hash): ?array {
        if (preg_match('/^[A-Za-z0-9_.:-]{12,64}$/D', $key) !== 1) {
            throw new DomainException('invalid_idempotency_key');
        }
        $q = $this->query('lfi_order_events', 'e', $spaceId);
        $q->select('e.*')->andWhere($q->expr()->eq('e.order_id', $q->createNamedParameter($orderId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('e.request_key', $q->createNamedParameter($key)));
        $row = $q->executeQuery()->fetchAssociative();
        if ($row !== false && $row['request_hash'] !== $hash) {
            throw new DomainException('idempotency_conflict');
        }
        return $row === false ? null : $row;
    }

    private function eventCount(int $spaceId, int $orderId): int {
        $q = $this->query('lfi_order_events', 'e', $spaceId);
        $q->select($q->func()->count('*'))->andWhere($q->expr()->eq('e.order_id', $q->createNamedParameter($orderId, IQueryBuilder::PARAM_INT)));
        return (int)$q->executeQuery()->fetchOne();
    }

    /**
     * Lines of some orders with what still stands of their deliveries and invoices.
     *
     * @param list<int> $orderIds
     * @return array<int,array<int,array<string,mixed>>> by order and line id
     */
    private function lines(int $spaceId, array $orderIds): array {
        if ($orderIds === []) {
            return [];
        }
        $q = $this->query('lfi_order_lines', 'l', $spaceId);
        $q->select('l.*')->andWhere($q->expr()->in('l.order_id', $q->createNamedParameter($orderIds, IQueryBuilder::PARAM_INT_ARRAY)))->orderBy('l.position', 'ASC');
        $out = [];
        $owner = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $r) {
            $id = (int)$r['id'];
            $owner[$id] = (int)$r['order_id'];
            $out[$owner[$id]][$id] = ['id' => $id, 'description' => (string)$r['description'], 'quantity' => (int)$r['quantity'],
                'totalMinor' => (int)$r['total_minor'], 'delivered' => 0, 'invoiced' => 0, 'discountUsed' => 0,
                'content' => json_decode((string)$r['content'], true, 16, JSON_THROW_ON_ERROR)];
        }
        $q = $this->query('lfi_order_parts', 'p', $spaceId);
        $q->select('p.line_id', 'e.kind')->selectAlias($q->func()->sum('p.quantity'), 'quantity')->selectAlias($q->func()->sum('p.discount_minor'), 'discount')
            ->innerJoin('p', 'lfi_order_events', 'e', $q->expr()->andX($q->expr()->eq('e.id', 'p.event_id'), $q->expr()->eq('e.space_id', 'p.space_id')))
            ->leftJoin('e', 'lfi_invoices', 'i', $q->expr()->andX($q->expr()->eq('i.id', 'e.invoice_id'), $q->expr()->eq('i.space_id', 'e.space_id')))
            ->andWhere($q->expr()->in('e.order_id', $q->createNamedParameter($orderIds, IQueryBuilder::PARAM_INT_ARRAY)))
            ->andWhere($q->expr()->isNull('e.undone_at'))
            ->andWhere($q->expr()->orX($q->expr()->isNull('i.status'), $q->expr()->notIn('i.status', $q->createNamedParameter(['removed', 'cancelled'], IQueryBuilder::PARAM_STR_ARRAY))))
            ->groupBy('p.line_id', 'e.kind');
        foreach ($q->executeQuery()->fetchAllAssociative() as $r) {
            $line = &$out[$owner[(int)$r['line_id']]][(int)$r['line_id']];
            $line[$r['kind'] === 'delivery' ? 'delivered' : 'invoiced'] = (int)$r['quantity'];
            if ($r['kind'] === 'invoice') {
                $line['discountUsed'] = (int)$r['discount'];
            }
            unset($line);
        }
        return $out;
    }

    /** Access first, then the state. @return array<string,mixed> */
    private function begin(int $spaceId, int $orderId): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.manage');
        $order = $this->order($spaceId, $orderId);
        if ($order['status'] !== 'open') {
            throw new DomainException('order_not_open');
        }
        return $order;
    }

    /** @param array<string,scalar|null> $values */
    private function move(int $spaceId, int $orderId, int $revision, array $values): void {
        $q = $this->db->getQueryBuilder();
        $q->update('lfi_orders')->set('revision', $q->createNamedParameter($revision + 1, IQueryBuilder::PARAM_INT));
        foreach ($values as $name => $value) {
            $q->set($name, $q->createNamedParameter($value, $value === null ? IQueryBuilder::PARAM_NULL
                : (is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR)));
        }
        $q->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($orderId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('status', $q->createNamedParameter('open')))
            ->andWhere($q->expr()->eq('revision', $q->createNamedParameter($revision, IQueryBuilder::PARAM_INT)));
        if ($q->executeStatement() !== 1) {
            throw new DomainException('order_concurrent_change');
        }
    }

    private function nextNumber(int $spaceId, int $attempt): string {
        $q = $this->query('lfi_orders', 'o', $spaceId);
        $q->select($q->func()->count('*'));
        return 'PED-' . str_pad((string)((int)$q->executeQuery()->fetchOne() + 1 + $attempt), 4, '0', STR_PAD_LEFT);
    }

    private function contactName(int $spaceId, int $contactId): string {
        $q = $this->query('lf_contacts', 'c', $spaceId);
        $q->select('c.name')->andWhere($q->expr()->eq('c.id', $q->createNamedParameter($contactId, IQueryBuilder::PARAM_INT)));
        return (string)$q->executeQuery()->fetchOne();
    }

    /** @return array<string,mixed> */
    private function order(int $spaceId, int $orderId): array {
        $q = $this->query('lfi_orders', 'o', $spaceId);
        $q->select('o.*')->andWhere($q->expr()->eq('o.id', $q->createNamedParameter($orderId, IQueryBuilder::PARAM_INT)));
        return $q->executeQuery()->fetchAssociative() ?: throw new DomainException('order_not_found');
    }

    private function query(string $table, string $alias, int $spaceId): IQueryBuilder {
        $q = $this->db->getQueryBuilder();
        $q->from($table, $alias)->where($q->expr()->eq($alias . '.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        return $q;
    }

    /** @param array<string,mixed> $r @param array<int,array<string,mixed>> $lines @return array<string,mixed> */
    private static function head(array $r, array $lines): array {
        $open = $r['status'] === 'open';
        $left = static fn(string $done): int => $open ? array_sum(array_map(static fn(array $l): int => max(0, $l['quantity'] - $l[$done]), $lines)) : 0;
        return ['id' => (int)$r['id'], 'number' => (string)$r['number'], 'contactId' => (int)$r['contact_id'], 'contactName' => (string)($r['contact_name'] ?? ''),
            'quoteId' => $r['quote_id'] === null ? null : (int)$r['quote_id'], 'status' => (string)$r['status'], 'revision' => (int)$r['revision'],
            'orderedOn' => (string)$r['ordered_on'], 'deliverBy' => $r['deliver_by'], 'currency' => (string)$r['currency'], 'totalMinor' => (int)$r['total_minor'],
            'note' => $r['note'], 'closeReason' => $r['close_reason'], 'toDeliver' => $left('delivered'), 'toInvoice' => $left('invoiced'),
            'createdBy' => (string)$r['created_by'], 'createdAt' => (int)$r['created_at']];
    }

    private static function hash(array $data): string {
        return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    private function audit(int $spaceId, string $action, int $orderId): void {
        $this->writer->insert('lf_audit', ['space_id' => $spaceId, 'actor_uid' => $this->access->uid(), 'action' => $action,
            'entity' => 'sales_order', 'entity_id' => $orderId, 'occurred_at' => $this->clock->timestamp()]);
    }

    private function write(callable $work, string $conflict = 'order_concurrent_change'): mixed {
        $this->db->beginTransaction();
        try {
            $result = $work();
            $this->db->commit();
            return $result;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            if ($e instanceof DbException && $e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw new DomainException($conflict, previous: $e);
            }
            throw $e;
        }
    }
}
