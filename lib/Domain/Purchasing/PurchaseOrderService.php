<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Purchasing;

use DomainException;
use OCA\LibreFinance\Domain\Invoicing\InvoiceService;
use OCA\LibreFinance\Service\AccessService;
use OCA\LibreFinance\Service\BusinessClock;
use OCA\LibreFinance\Service\ModuleService;
use OCA\LibreFinance\Service\WriteService;
use OCP\DB\QueryBuilder\ICompositeExpression;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * What a team decided to buy, what arrived and what was billed. An order and its receipts are not accounting: only the
 * draft bill made from an order can become a payable, when a person issues it. Rules and decisions: docs/PURCHASE-ORDERS.md.
 */
final class PurchaseOrderService {
    private const MODULE = 'librefinance_invoicing';
    private const PAGE = 50;
    private const STATUSES = ['draft', 'pending', 'approved', 'closed', 'cancelled'];

    public function __construct(private IDBConnection $db, private ModuleService $modules, private AccessService $access,
        private InvoiceService $invoices, private WriteService $write, private BusinessClock $clock) {}

    /** @return array{otherApprover:bool,operatorLimitMinor:int,managerLimitMinor:?int} */
    public function settings(int $spaceId): array {
        $this->require($spaceId, 'invoice.read');
        return $this->settingsOf($spaceId);
    }

    /** @return array{otherApprover:bool,operatorLimitMinor:int,managerLimitMinor:?int} */
    public function saveSettings(int $spaceId, bool $otherApprover, int $operatorLimitMinor, ?int $managerLimitMinor): array {
        $this->require($spaceId, 'invoice.read');
        // Only an owner: a manager would otherwise raise their own limit.
        $this->access->requireRole($spaceId, 'owner');
        foreach ([$operatorLimitMinor, $managerLimitMinor] as $limit) {
            if ($limit !== null && ($limit < 0 || $limit > PurchaseOrderRules::MAX_MINOR)) {
                throw new DomainException('invalid_amount');
            }
        }
        if ($managerLimitMinor !== null && $operatorLimitMinor > $managerLimitMinor) {
            throw new DomainException('invalid_amount');
        }
        $values = ['other_approver' => $otherApprover, 'operator_limit' => $operatorLimitMinor, 'manager_limit' => $managerLimitMinor,
            'updated_by' => $this->access->uid(), 'updated_at' => $this->clock->timestamp()];
        if ($this->db->insertIgnoreConflict('lfp_settings', ['space_id' => $spaceId, ...$values, 'other_approver' => (int)$otherApprover]) === 0) {
            $this->write->update('lfp_settings', $values, ['space_id' => $spaceId]);
        }
        $this->audit($spaceId, 'purchase.settings', 'space', $spaceId);
        return $this->settingsOf($spaceId);
    }

    /** @return array<string,mixed> newest first */
    public function list(int $spaceId, int $beforeId = 0, string $status = ''): array {
        $this->require($spaceId, 'invoice.read');
        if ($status !== '' && !in_array($status, self::STATUSES, true)) {
            throw new DomainException('invalid_status');
        }
        $q = $this->orders($spaceId);
        $q->orderBy('o.id', 'DESC')->setMaxResults(self::PAGE + 1);
        if ($beforeId > 0) {
            $q->andWhere($q->expr()->lt('o.id', $q->createNamedParameter($beforeId, IQueryBuilder::PARAM_INT)));
        }
        if ($status !== '') {
            $q->andWhere($q->expr()->eq('o.status', $q->createNamedParameter($status)));
        }
        $rows = $q->executeQuery()->fetchAllAssociative();
        $more = count($rows) > self::PAGE;
        $rows = array_slice($rows, 0, self::PAGE);
        $lines = $this->linesOf($spaceId, array_map(static fn(array $row): int => (int)$row['id'], $rows));
        return ['orders' => array_map(static fn(array $row): array => self::order($row, $lines[(int)$row['id']] ?? []), $rows),
            'nextBeforeId' => $more ? (int)$rows[self::PAGE - 1]['id'] : null];
    }

    /** @return array<string,mixed> */
    public function show(int $spaceId, int $orderId): array {
        $this->require($spaceId, 'invoice.read');
        return $this->detail($spaceId, $orderId);
    }

    /** @return array<string,mixed> */
    public function create(int $spaceId, int $contactId, ?string $expectedOn, ?string $note, array $lines): array {
        $this->require($spaceId, 'invoice.manage');
        $lines = PurchaseOrderRules::lines($lines);
        $values = $this->head($spaceId, $contactId, $expectedOn, $note, $lines);
        $uid = $this->access->uid();
        $this->db->beginTransaction();
        try {
            // The settings row queues the orders created at the same time, so each takes its own number.
            $this->db->insertIgnoreConflict('lfp_settings', ['space_id' => $spaceId, 'other_approver' => 0, 'operator_limit' => 0,
                'manager_limit' => null, 'updated_by' => $uid, 'updated_at' => $this->clock->timestamp()]);
            $this->lock('lfp_settings', $spaceId, $spaceId, 'space_id');
            $q = $this->db->getQueryBuilder();
            $q->select($q->createFunction('MAX(number)'))->from('lfp_orders')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
            $this->write->insert('lfp_orders', ['space_id' => $spaceId, 'number' => (int)$q->executeQuery()->fetchOne() + 1, 'status' => 'draft',
                ...$values, 'version' => 1, 'changed_by' => $uid, 'created_by' => $uid, 'created_at' => $this->clock->timestamp()]);
            $id = (int)$this->db->lastInsertId('*PREFIX*lfp_orders');
            $this->saveLines($spaceId, $id, $lines, []);
            $this->event($spaceId, $id, 'created', null, true);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->detail($spaceId, $id);
    }

    /**
     * Change an order. One that was approved, or waits for it, goes back to draft and needs a new approval.
     *
     * @return array<string,mixed>
     */
    public function update(int $spaceId, int $orderId, int $expectedVersion, int $contactId, ?string $expectedOn, ?string $note, array $lines): array {
        $this->require($spaceId, 'invoice.manage');
        $lines = PurchaseOrderRules::lines($lines);
        $values = $this->head($spaceId, $contactId, $expectedOn, $note, $lines);
        return $this->change($spaceId, $orderId, $expectedVersion, function (array $order) use ($spaceId, $orderId, $values, $lines): array {
            $this->requireStatus($order, 'draft', 'pending', 'approved');
            $before = $this->linesOf($spaceId, [$orderId])[$orderId] ?? [];
            $this->saveLines($spaceId, $orderId, $lines, $before);
            if ((int)$order['contact_id'] !== $values['contact_id'] && $this->hasTakes($spaceId, $orderId)) {
                throw new DomainException('purchase_line_in_use'); // what arrived or was billed came from this supplier
            }
            return ['changed', null, ['status' => 'draft', 'requested_by' => null, 'approved_by' => null, 'changed_by' => $this->access->uid(), ...$values]];
        });
    }

    /**
     * request, approve, reject, close, reopen or cancel.
     *
     * @return array<string,mixed>
     */
    public function decide(int $spaceId, int $orderId, int $expectedVersion, string $action, ?string $note): array {
        $role = $this->require($spaceId, 'invoice.manage');
        $note = $this->note($note);
        return $this->change($spaceId, $orderId, $expectedVersion, function (array $order) use ($spaceId, $orderId, $action, $note, $role): array {
            $uid = $this->access->uid();
            $settings = $this->settingsOf($spaceId);
            $mayApprove = function () use ($role, $uid, $order, $settings): void {
                $refusal = PurchaseOrderRules::refusal($role, $uid, array_filter([$order['requested_by'], $order['changed_by']]), (int)$order['total_minor'],
                    $settings['otherApprover'], $settings['operatorLimitMinor'], $settings['managerLimitMinor']);
                if ($refusal !== null) {
                    throw new DomainException($refusal);
                }
            };
            switch ($action) {
                case 'request':
                    $this->requireStatus($order, 'draft');
                    return ['requested', $note, ['status' => 'pending', 'requested_by' => $uid]];
                case 'approve':
                    $this->requireStatus($order, 'pending');
                    $mayApprove();
                    return ['approved', $note, ['status' => 'approved', 'approved_by' => $uid]];
                case 'reject':
                    $this->requireStatus($order, 'pending');
                    // Whoever asked can also withdraw the request.
                    if ($order['requested_by'] !== $uid) {
                        $mayApprove();
                    }
                    if ($note === null) {
                        throw new DomainException('purchase_note_required');
                    }
                    return ['rejected', $note, ['status' => 'draft', 'requested_by' => null]];
                case 'close':
                    $this->requireStatus($order, 'approved');
                    return ['closed', $note, ['status' => 'closed']];
                case 'reopen':
                    $this->requireStatus($order, 'closed');
                    return ['reopened', $note, ['status' => 'approved']];
                case 'cancel':
                    $this->requireStatus($order, 'draft', 'pending', 'approved');
                    if ($this->hasTakes($spaceId, $orderId)) {
                        throw new DomainException('purchase_order_in_use');
                    }
                    if ($note === null) {
                        throw new DomainException('purchase_note_required');
                    }
                    return ['cancelled', $note, ['status' => 'cancelled']];
                default:
                    throw new DomainException('invalid_purchase_action');
            }
        });
    }

    /**
     * Record what arrived. More than was ordered needs a manager and a note.
     *
     * @return array<string,mixed>
     */
    public function receive(int $spaceId, int $orderId, string $receivedOn, array $lines, ?string $note, bool $allowExcess, string $requestKey): array {
        $role = $this->require($spaceId, 'invoice.manage');
        $this->date($receivedOn);
        if ($receivedOn > $this->clock->today($spaceId)) {
            throw new DomainException('invalid_date');
        }
        foreach ($lines as $line) {
            if (is_array($line) && array_key_exists('unitPriceMinor', $line)) {
                throw new DomainException('invalid_purchase_lines'); // a receipt has no price
            }
        }
        return $this->take($spaceId, $orderId, 'receipt', $receivedOn, $lines, $note, $allowExcess, $role, $requestKey, []);
    }

    /**
     * Undo a receipt recorded by mistake with an opposite one. Both stay in the order.
     *
     * @return array<string,mixed>
     */
    public function undoReceipt(int $spaceId, int $orderId, int $receiptId, string $note): array {
        $this->require($spaceId, 'invoice.manage');
        $note = $this->note($note) ?? throw new DomainException('purchase_note_required');
        $this->db->beginTransaction();
        try {
            $this->lock('lfp_orders', $spaceId, $orderId);
            $this->requireStatus($this->row($spaceId, $orderId), 'approved');
            $q = $this->takes($spaceId, $orderId);
            $q->andWhere($q->expr()->eq('t.id', $q->createNamedParameter($receiptId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('t.kind', $q->createNamedParameter('receipt')));
            $receipt = $q->executeQuery()->fetchAssociative() ?: throw new DomainException('purchase_receipt_not_found');
            if ($receipt['undoes_id'] !== null) {
                throw new DomainException('purchase_receipt_undone');
            }
            $q = $this->takes($spaceId, $orderId);
            $q->andWhere($q->expr()->eq('t.undoes_id', $q->createNamedParameter($receiptId, IQueryBuilder::PARAM_INT)));
            if ($q->executeQuery()->fetchAssociative() !== false) {
                throw new DomainException('purchase_receipt_undone');
            }
            $id = $this->insertTake($spaceId, $orderId, 'receipt', $this->clock->today($spaceId), $note, false, 'undo:' . $receiptId, hash('sha256', 'undo:' . $receiptId), null, $receiptId);
            foreach ($this->takeLines($spaceId, [$receiptId])[$receiptId] ?? [] as $line) {
                $this->write->insert('lfp_take_lines', ['space_id' => $spaceId, 'take_id' => $id, 'line_id' => $line['lineId'],
                    'quantity' => -$line['quantity'], 'unit_price_minor' => $line['unitPriceMinor']]);
            }
            $this->event($spaceId, $orderId, 'receipt_undone', $note);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->detail($spaceId, $orderId);
    }

    /**
     * Make a draft bill of the supplier from the order. More units than ordered, or a higher price, need a manager and
     * a note. The same request key never makes a second bill.
     *
     * @return array<string,mixed>
     */
    public function bill(int $spaceId, int $orderId, string $number, string $issueOn, string $dueOn, string $country, array $lines, ?string $note,
        bool $allowExcess, string $requestKey): array {
        $role = $this->require($spaceId, 'invoice.manage');
        $this->date($issueOn);
        $this->date($dueOn);
        return $this->take($spaceId, $orderId, 'bill', $issueOn, $lines, $note, $allowExcess, $role, $requestKey,
            ['number' => $number, 'dueOn' => $dueOn, 'country' => $country]);
    }

    /** @param array<string,string> $bill */
    private function take(int $spaceId, int $orderId, string $kind, string $date, array $lines, ?string $note, bool $allowExcess, string $role,
        string $requestKey, array $bill): array {
        $note = $this->note($note);
        if (preg_match('/^[A-Za-z0-9:_-]{8,80}$/D', $requestKey) !== 1 || str_starts_with($requestKey, 'undo:')) {
            throw new DomainException('invalid_idempotency_key');
        }
        $hash = hash('sha256', json_encode([$orderId, $kind, $date, $lines, $note, $allowExcess, $bill], JSON_THROW_ON_ERROR));
        $this->db->beginTransaction();
        try {
            // Everything taken from one order waits in line here, so two requests never see the same units left.
            $this->lock('lfp_orders', $spaceId, $orderId);
            $order = $this->row($spaceId, $orderId);
            $q = $this->db->getQueryBuilder();
            $q->select('payload_hash')->from('lfp_takes')->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('request_key', $q->createNamedParameter($requestKey)));
            $done = $q->executeQuery()->fetchOne();
            if ($done !== false) {
                if (!hash_equals((string)$done, $hash)) {
                    throw new DomainException('idempotency_conflict');
                }
                $this->db->rollBack();
                return $this->detail($spaceId, $orderId);
            }
            $this->requireStatus($order, 'approved');
            $ordered = [];
            foreach ($this->linesOf($spaceId, [$orderId])[$orderId] as $line) {
                $ordered[$line['id']] = ['quantity' => $line['quantity'], 'unitPriceMinor' => $line['unitPriceMinor'],
                    'done' => $kind === 'bill' ? $line['billed'] : $line['received'], 'description' => $line['description']];
            }
            ['lines' => $taken, 'excess' => $excess] = PurchaseOrderRules::take($ordered, $lines);
            if ($excess) {
                if (!$allowExcess) {
                    throw new DomainException('purchase_exceeds_order');
                }
                if (AccessService::rank($role) < AccessService::rank('manager')) {
                    throw new DomainException('permission_denied');
                }
                if ($note === null) {
                    throw new DomainException('purchase_note_required');
                }
            }
            $invoiceId = null;
            if ($kind === 'bill') {
                $invoiceId = (int)$this->invoices->create($spaceId, $bill['number'], 'bill', (int)$order['contact_id'], $date, $bill['dueOn'],
                    array_map(static fn(array $line): array => ['description' => $ordered[$line['lineId']]['description'], 'quantity' => $line['quantity'],
                        'unitPriceMinor' => $line['unitPriceMinor'], 'taxRuleId' => null], $taken), $bill['country'])['id'];
            }
            $id = $this->insertTake($spaceId, $orderId, $kind, $date, $note, $excess, $requestKey, $hash, $invoiceId, null);
            foreach ($taken as $line) {
                $this->write->insert('lfp_take_lines', ['space_id' => $spaceId, 'take_id' => $id, 'line_id' => $line['lineId'],
                    'quantity' => $line['quantity'], 'unit_price_minor' => $line['unitPriceMinor']]);
            }
            $this->event($spaceId, $orderId, $kind === 'bill' ? 'billed' : 'received', $note);
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
        return $this->detail($spaceId, $orderId);
    }

    /**
     * @param callable(array<string,mixed>):array{0:string,1:?string,2:array<string,mixed>} $decide action, note and new values, under the lock of the order
     * @return array<string,mixed>
     */
    private function change(int $spaceId, int $orderId, int $expectedVersion, callable $decide): array {
        $this->db->beginTransaction();
        try {
            $this->lock('lfp_orders', $spaceId, $orderId);
            $order = $this->row($spaceId, $orderId);
            // A decision is about the order the person saw.
            if ((int)$order['version'] !== $expectedVersion) {
                throw new DomainException('concurrent_change');
            }
            [$action, $note, $values] = $decide($order);
            $this->write->update('lfp_orders', $values + ['version' => $expectedVersion + 1], ['id' => $orderId, 'space_id' => $spaceId]);
            $this->event($spaceId, $orderId, $action, $note, in_array($action, ['changed', 'approved'], true));
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->detail($spaceId, $orderId);
    }

    /** @param list<array<string,mixed>> $lines */
    private function head(int $spaceId, int $contactId, ?string $expectedOn, ?string $note, array $lines): array {
        $expectedOn = $expectedOn === null || $expectedOn === '' ? null : $expectedOn;
        if ($expectedOn !== null) {
            $this->date($expectedOn);
        }
        $note = trim($note ?? '');
        if (mb_strlen($note) > 1000) {
            throw new DomainException('invalid_note');
        }
        if (!$this->belongs('lf_contacts', $spaceId, [$contactId])) {
            throw new DomainException('contact_not_found');
        }
        $items = array_values(array_unique(array_filter(array_column($lines, 'itemId'))));
        if ($items !== [] && !$this->belongs('lf_items', $spaceId, $items)) {
            throw new DomainException('item_not_found');
        }
        $q = $this->db->getQueryBuilder();
        $q->select('currency')->from('lf_spaces')->where($q->expr()->eq('id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        return ['contact_id' => $contactId, 'expected_on' => $expectedOn, 'note' => $note === '' ? null : $note,
            'total_minor' => PurchaseOrderRules::total($lines), 'currency' => (string)$q->executeQuery()->fetchOne()];
    }

    /**
     * Keep the identity of the lines that stay. One that already arrived or was billed is not removed, reduced below
     * that, or turned into another product.
     *
     * @param list<array<string,mixed>> $lines
     * @param list<array<string,mixed>> $before
     */
    private function saveLines(int $spaceId, int $orderId, array $lines, array $before): void {
        $old = array_column($before, null, 'id');
        foreach ($lines as $index => $line) {
            $values = ['line_no' => $index + 1, 'item_id' => $line['itemId'], 'description' => $line['description'],
                'quantity' => $line['quantity'], 'unit_price_minor' => $line['unitPriceMinor']];
            if ($line['id'] === null) {
                $this->write->insert('lfp_lines', ['space_id' => $spaceId, 'order_id' => $orderId, ...$values]);
                continue;
            }
            $was = $old[$line['id']] ?? throw new DomainException('invalid_purchase_lines');
            $used = max($was['received'], $was['billed']);
            if ($used > 0 && ($line['quantity'] < min($used, $was['quantity']) || $line['itemId'] !== $was['itemId'])) {
                throw new DomainException('purchase_line_in_use');
            }
            $this->write->update('lfp_lines', $values, ['id' => $line['id'], 'space_id' => $spaceId, 'order_id' => $orderId]);
            unset($old[$line['id']]);
        }
        foreach ($old as $id => $was) {
            $q = $this->db->getQueryBuilder();
            $q->select('id')->from('lfp_take_lines')->where($q->expr()->eq('line_id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->setMaxResults(1);
            if ($q->executeQuery()->fetchOne() !== false) {
                throw new DomainException('purchase_line_in_use');
            }
            $q = $this->db->getQueryBuilder();
            $q->delete('lfp_lines')->where($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('order_id', $q->createNamedParameter($orderId, IQueryBuilder::PARAM_INT)))->executeStatement();
        }
    }

    private function insertTake(int $spaceId, int $orderId, string $kind, string $date, ?string $note, bool $excess, string $requestKey, string $hash,
        ?int $invoiceId, ?int $undoesId): int {
        $this->write->insert('lfp_takes', ['space_id' => $spaceId, 'order_id' => $orderId, 'kind' => $kind, 'taken_on' => $date, 'invoice_id' => $invoiceId,
            'undoes_id' => $undoesId, 'note' => $note, 'excess' => $excess, 'request_key' => $requestKey, 'payload_hash' => $hash,
            'created_by' => $this->access->uid(), 'created_at' => $this->clock->timestamp()]);
        return (int)$this->db->lastInsertId('*PREFIX*lfp_takes');
    }

    /** History of the order, and the audit of the workspace. $content keeps the order as this action left it. */
    private function event(int $spaceId, int $orderId, string $action, ?string $note, bool $content = false): void {
        $order = $this->row($spaceId, $orderId);
        $lines = array_map(static fn(array $line): array => array_intersect_key($line, array_flip(['itemId', 'description', 'quantity', 'unitPriceMinor'])),
            $content ? $this->linesOf($spaceId, [$orderId])[$orderId] : []);
        $this->write->insert('lfp_events', ['space_id' => $spaceId, 'order_id' => $orderId, 'action' => $action, 'note' => $note,
            'content' => $content ? json_encode(['contactName' => (string)$order['contact_name'], 'expectedOn' => $order['expected_on'], 'note' => $order['note'],
                'totalMinor' => (int)$order['total_minor'], 'lines' => $lines], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) : null,
            'version' => (int)$order['version'], 'actor_uid' => $this->access->uid(), 'occurred_at' => $this->clock->timestamp()]);
        $this->audit($spaceId, 'purchase.' . $action, 'purchase_order', $orderId);
    }

    /** @return array<string,mixed> */
    private function detail(int $spaceId, int $orderId): array {
        $row = $this->row($spaceId, $orderId);
        $lines = $this->linesOf($spaceId, [$orderId])[$orderId] ?? [];
        $q = $this->takes($spaceId, $orderId);
        $q->selectAlias('i.number', 'invoice_number')->selectAlias('i.status', 'invoice_status')->addSelect('i.subtotal_minor')
            ->leftJoin('t', 'lfi_invoices', 'i', $this->liveBill($q))
            ->orderBy('t.id', 'ASC');
        $takes = $q->executeQuery()->fetchAllAssociative();
        $takeLines = $this->takeLines($spaceId, array_map(static fn(array $take): int => (int)$take['id'], $takes));
        $undone = array_flip(array_filter(array_column($takes, 'undoes_id')));
        $receipts = $bills = [];
        foreach ($takes as $take) {
            $id = (int)$take['id'];
            $common = ['id' => $id, 'date' => (string)$take['taken_on'], 'note' => $take['note'] === null ? null : (string)$take['note'],
                'excess' => (bool)$take['excess'], 'createdBy' => (string)$take['created_by'], 'createdAt' => (int)$take['created_at']];
            if ($take['kind'] === 'receipt') {
                $receipts[] = $common + ['undoesId' => $take['undoes_id'] === null ? null : (int)$take['undoes_id'], 'undone' => isset($undone[$id]),
                    'lines' => array_map(static fn(array $line): array => ['lineId' => $line['lineId'], 'quantity' => $line['quantity']], $takeLines[$id] ?? [])];
                continue;
            }
            $amount = 0;
            foreach ($takeLines[$id] ?? [] as $line) {
                $amount += $line['quantity'] * $line['unitPriceMinor'];
            }
            // The draft can be edited after it was made: the difference tells how far the bill is from the order now.
            $exists = $take['invoice_status'] !== null;
            $bills[] = $common + ['invoiceId' => $exists ? (int)$take['invoice_id'] : null, 'number' => $exists ? (string)$take['invoice_number'] : null,
                'status' => $exists ? (string)$take['invoice_status'] : 'removed', 'orderedMinor' => $amount,
                'billedMinor' => $exists ? (int)$take['subtotal_minor'] : 0, 'lines' => $takeLines[$id] ?? []];
        }
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfp_events')->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('order_id', $q->createNamedParameter($orderId, IQueryBuilder::PARAM_INT)))->orderBy('id', 'ASC');
        $history = array_map(static fn(array $event): array => ['id' => (int)$event['id'], 'action' => (string)$event['action'],
            'note' => $event['note'] === null ? null : (string)$event['note'], 'version' => (int)$event['version'], 'by' => (string)$event['actor_uid'],
            'at' => (int)$event['occurred_at'], 'content' => $event['content'] === null ? null : json_decode((string)$event['content'], true, 16, JSON_THROW_ON_ERROR)],
            $q->executeQuery()->fetchAllAssociative());
        return ['order' => self::order($row, $lines), 'lines' => $lines, 'receipts' => $receipts, 'bills' => $bills, 'history' => $history];
    }

    /** @param list<array<string,mixed>> $lines */
    private static function order(array $row, array $lines): array {
        $progress = static fn(string $key): string => PurchaseOrderRules::progress(array_map(
            static fn(array $line): array => ['quantity' => $line['quantity'], 'done' => $line[$key]], $lines));
        return ['id' => (int)$row['id'], 'number' => (int)$row['number'], 'contactId' => (int)$row['contact_id'], 'contactName' => (string)$row['contact_name'],
            'status' => (string)$row['status'], 'expectedOn' => $row['expected_on'] === null ? null : (string)$row['expected_on'],
            'note' => $row['note'] === null ? null : (string)$row['note'], 'totalMinor' => (int)$row['total_minor'], 'currency' => (string)$row['currency'],
            'version' => (int)$row['version'], 'received' => $progress('received'), 'billed' => $progress('billed'),
            'requestedBy' => $row['requested_by'] === null ? null : (string)$row['requested_by'],
            'approvedBy' => $row['approved_by'] === null ? null : (string)$row['approved_by'], 'createdBy' => (string)$row['created_by'],
            'createdAt' => (int)$row['created_at']];
    }

    private function orders(int $spaceId): IQueryBuilder {
        $q = $this->db->getQueryBuilder();
        $q->select('o.*')->selectAlias('c.name', 'contact_name')->from('lfp_orders', 'o')
            ->innerJoin('o', 'lf_contacts', 'c', $q->expr()->andX($q->expr()->eq('c.id', 'o.contact_id'), $q->expr()->eq('c.space_id', 'o.space_id')))
            ->where($q->expr()->eq('o.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        return $q;
    }

    /** @return array<string,mixed> */
    private function row(int $spaceId, int $orderId): array {
        $q = $this->orders($spaceId);
        $q->andWhere($q->expr()->eq('o.id', $q->createNamedParameter($orderId, IQueryBuilder::PARAM_INT)));
        return $q->executeQuery()->fetchAssociative() ?: throw new DomainException('purchase_order_not_found');
    }

    private function takes(int $spaceId, int $orderId): IQueryBuilder {
        $q = $this->db->getQueryBuilder();
        $q->select('t.*')->from('lfp_takes', 't')->where($q->expr()->eq('t.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('t.order_id', $q->createNamedParameter($orderId, IQueryBuilder::PARAM_INT)));
        return $q;
    }

    /** A removed draft stays in the table as an audited mark: for the order it no longer exists. */
    private function liveBill(IQueryBuilder $q): ICompositeExpression {
        return $q->expr()->andX($q->expr()->eq('i.id', 't.invoice_id'), $q->expr()->eq('i.space_id', 't.space_id'),
            $q->expr()->neq('i.status', $q->createNamedParameter('removed')));
    }

    private function hasTakes(int $spaceId, int $orderId): bool {
        foreach ($this->linesOf($spaceId, [$orderId])[$orderId] ?? [] as $line) {
            if ($line['received'] !== 0 || $line['billed'] !== 0) {
                return true;
            }
        }
        return false;
    }

    /** @return array<int,list<array{lineId:int,quantity:int,unitPriceMinor:int}>> by take */
    private function takeLines(int $spaceId, array $takeIds): array {
        $out = [];
        foreach (array_chunk($takeIds, 500) as $chunk) {
            $q = $this->db->getQueryBuilder();
            $q->select('*')->from('lfp_take_lines')->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->in('take_id', $q->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))->orderBy('id', 'ASC');
            foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
                $out[(int)$row['take_id']][] = ['lineId' => (int)$row['line_id'], 'quantity' => (int)$row['quantity'], 'unitPriceMinor' => (int)$row['unit_price_minor']];
            }
        }
        return $out;
    }

    /**
     * The lines of each order with what arrived and what was billed. A bill that was cancelled, or a draft that was
     * removed, gives its units back to the order.
     *
     * @param list<int> $orderIds
     * @return array<int,list<array<string,mixed>>>
     */
    private function linesOf(int $spaceId, array $orderIds): array {
        if ($orderIds === []) {
            return [];
        }
        $done = [];
        $q = $this->db->getQueryBuilder();
        $q->select('l.line_id', 't.kind')->selectAlias($q->createFunction('SUM(l.quantity)'), 'total')->from('lfp_takes', 't')
            ->innerJoin('t', 'lfp_take_lines', 'l', $q->expr()->eq('l.take_id', 't.id'))
            ->leftJoin('t', 'lfi_invoices', 'i', $this->liveBill($q))
            ->where($q->expr()->eq('t.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('t.order_id', $q->createNamedParameter($orderIds, IQueryBuilder::PARAM_INT_ARRAY)))
            ->andWhere($q->expr()->orX($q->expr()->eq('t.kind', $q->createNamedParameter('receipt')), $q->expr()->neq('i.status', $q->createNamedParameter('cancelled'))))
            ->groupBy('l.line_id', 't.kind');
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $done[(int)$row['line_id']][(string)$row['kind']] = (int)$row['total'];
        }
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfp_lines')->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('order_id', $q->createNamedParameter($orderIds, IQueryBuilder::PARAM_INT_ARRAY)))
            ->orderBy('order_id', 'ASC')->addOrderBy('line_no', 'ASC');
        $lines = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $id = (int)$row['id'];
            $lines[(int)$row['order_id']][] = ['id' => $id, 'itemId' => $row['item_id'] === null ? null : (int)$row['item_id'],
                'description' => (string)$row['description'], 'quantity' => (int)$row['quantity'], 'unitPriceMinor' => (int)$row['unit_price_minor'],
                'received' => $done[$id]['receipt'] ?? 0, 'billed' => $done[$id]['bill'] ?? 0];
        }
        return $lines;
    }

    /** @return array{otherApprover:bool,operatorLimitMinor:int,managerLimitMinor:?int} */
    private function settingsOf(int $spaceId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfp_settings')->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative() ?: [];
        return ['otherApprover' => (bool)($row['other_approver'] ?? false), 'operatorLimitMinor' => (int)($row['operator_limit'] ?? 0),
            'managerLimitMinor' => ($row['manager_limit'] ?? null) === null ? null : (int)$row['manager_limit']];
    }

    /** @param list<int> $ids */
    private function belongs(string $table, int $spaceId, array $ids): bool {
        $q = $this->db->getQueryBuilder();
        $q->select($q->func()->count('id'))->from($table)->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('id', $q->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));
        return (int)$q->executeQuery()->fetchOne() === count($ids);
    }

    private function lock(string $table, int $spaceId, int $id, string $column = 'id'): void {
        $q = $this->db->getQueryBuilder();
        $q->update($table)->set('space_id', 'space_id')->where($q->expr()->eq($column, $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))->executeStatement();
    }

    private function requireStatus(array $order, string ...$allowed): void {
        if (!in_array($order['status'], $allowed, true)) {
            throw new DomainException('purchase_order_status');
        }
    }

    private function note(?string $note): ?string {
        $note = trim($note ?? '');
        if (mb_strlen($note) > 500) {
            throw new DomainException('invalid_note');
        }
        return $note === '' ? null : $note;
    }

    private function date(string $date): void {
        $parsed = str_contains($date, "\0") ? false : \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            throw new DomainException('invalid_date');
        }
    }

    private function require(int $spaceId, string $capability): string {
        $this->modules->requireEnabledForCapability($spaceId, self::MODULE, $capability);
        return $this->access->requireFinancialCapability($spaceId, $capability);
    }

    private function audit(int $spaceId, string $action, string $entity, int $id): void {
        $this->write->insert('lf_audit', ['space_id' => $spaceId, 'actor_uid' => $this->access->uid(), 'action' => $action,
            'entity' => $entity, 'entity_id' => $id, 'occurred_at' => $this->clock->timestamp()]);
    }
}
