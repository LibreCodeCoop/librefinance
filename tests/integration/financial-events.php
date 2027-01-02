<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require_once dirname(__DIR__, 4) . '/lib/base.php';
require_once __DIR__ . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;
use OCA\LibreFinance\Flow\CategoryCheck;
use OCA\LibreFinance\Flow\FinancialRecord;
use OCA\LibreFinance\Flow\RecordTypeCheck;
use OCA\LibreFinance\Flow\WorkspaceCheck;
use OCA\LibreFinance\PublicAPI\Events\FinancialEvent;
use OCA\LibreFinance\PublicAPI\Events\InvoiceIssuedEvent;
use OCA\LibreFinance\PublicAPI\Events\PaymentRecordedEvent;
use OCA\LibreFinance\Service\FinancialEventService;
use OCA\WorkflowEngine\Helper\ScopeContext;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\WorkflowEngine\IManager;
use OCP\WorkflowEngine\IRuleMatcher;

/** Keeps the published events, and can fail as a broken rule does. */
final class CapturingDispatcher implements IEventDispatcher {
    /** @var list<FinancialEvent> */
    public array $events = [];
    public bool $fails = false;
    public function addListener(string $eventName, callable $listener, int $priority = 0): void {}
    public function removeListener(string $eventName, callable $listener): void {}
    public function addServiceListener(string $eventName, string $className, int $priority = 0): void {}
    public function hasListeners(string $eventName): bool { return true; }
    public function dispatch(string $eventName, Event $event): void { $this->dispatchTyped($event); }
    public function dispatchTyped(Event $event): void {
        $this->events[] = $event;
        if ($this->fails) { throw new \RuntimeException('Synthetic broken rule'); }
    }
}
/** An action of Nextcloud Flow, to ask the installed rule engine which rules match. */
final class SyntheticOperation implements \OCP\WorkflowEngine\IOperation {
    public function getDisplayName(): string { return 'Synthetic'; }
    public function getDescription(): string { return ''; }
    public function getIcon(): string { return ''; }
    public function isAvailableForScope(int $scope): bool { return true; }
    public function validateOperation(string $name, array $checks, string $operation): void {}
    public function onEvent(string $eventName, Event $event, IRuleMatcher $ruleMatcher): void {}
}

$t = new TestHarness();
[$a, $b] = ['lfmaintestA', 'lfmaintestB'];
$server = \OC::$server;
$db = $server->get(\OCP\IDBConnection::class);
$dispatcher = new CapturingDispatcher();
$service = new FinancialEventService($server->get(\OCA\LibreFinance\Service\AccessService::class),
    $server->get(\OCA\LibreFinance\Service\BusinessClock::class), $db, $dispatcher, $server->get(\OCP\IURLGenerator::class),
    $server->get(\OCP\IUserManager::class), $server->get(\OCP\IUserSession::class), $server->get(\Psr\Log\LoggerInterface::class));

$tag = bin2hex(random_bytes(5));
$space = (int)$t->check('create an isolated workspace', $a, 'POST', '/spaces',
    ['name' => 'Events ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$base = "/spaces/{$space}";
$path = $base . '/events';
foreach (['librefinance_invoicing', 'librefinance_obligations', 'librefinance_banking'] as $module) {
    $t->check("enable $module", $a, 'PUT', $base . '/modules/' . $module, ['enabled' => true], 200);
}
$accounts = array_column($t->check('list accounts', $a, 'GET', $base . '/accounts', null, 200)['accounts'], 'id', 'code');
$contact = (int)$t->check('create a contact', $a, 'POST', $base . '/contacts', ['name' => 'Synthetic Secret Name', 'kind' => 'both'], 201)['id'];

// Makes everything recorded so far old enough, then publishes. Only this workspace is looked at.
$publish = static function () use ($db, $space, $service, $dispatcher): array {
    foreach (['lfi_audit', 'lfob_audit', 'lfb_audit', 'lfm_audit'] as $table) {
        $q = $db->getQueryBuilder();
        $q->update($table)->set('occurred_at', $q->createNamedParameter(time() - 120, IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($space, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->gt('occurred_at', $q->createNamedParameter(time() - 120, IQueryBuilder::PARAM_INT)))->executeStatement();
    }
    $dispatcher->events = [];
    $service->publishDue();
    return array_values(array_filter($dispatcher->events, static fn(FinancialEvent $e): bool => $e->workspaceId === $space));
};
// The choice was made an hour ago, so that the rows above are later than it.
$anHourAgo = static function () use ($db, $space): void {
    $q = $db->getQueryBuilder();
    $q->select('events')->from('lfe_settings')->where($q->expr()->eq('space_id', $q->createNamedParameter($space, IQueryBuilder::PARAM_INT)));
    $events = array_map(static fn(): int => time() - 3600, json_decode((string)$q->executeQuery()->fetchOne(), true));
    $u = $db->getQueryBuilder();
    $u->update('lfe_settings')->set('events', $u->createNamedParameter(json_encode($events)))
        ->where($u->expr()->eq('space_id', $u->createNamedParameter($space, IQueryBuilder::PARAM_INT)))->executeStatement();
};
$types = static fn(array $events): array => array_map(static fn(FinancialEvent $e): string => $e::type(), $events);
$issue = static function (string $number, string $kind, int $amount) use ($t, $a, $base, $contact): int {
    $id = (int)$t->checkModule("draft $number", $a, 'librefinance_invoicing', 'POST', $base . '/invoices',
        ['number' => $number, 'kind' => $kind, 'contactId' => $contact, 'issueOn' => '2026-11-20', 'dueOn' => '2099-12-20', 'country' => 'BR',
            'lines' => [['description' => 'Synthetic service', 'quantity' => 1, 'unitPriceMinor' => $amount]]], 201)['id'];
    $t->checkModule("issue $number", $a, 'librefinance_invoicing', 'POST', $base . "/invoices/$id/issue", null, 200);
    return $id;
};

// Who can choose.
$t->check('an outsider cannot read the choice', $b, 'GET', $path, null, 404);
$t->check('an outsider cannot choose', $b, 'PUT', $path, ['events' => []], 404);
$t->check('grant viewer access', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->check('a viewer cannot read the choice', $b, 'GET', $path, null, 403);
$t->check('a viewer cannot choose', $b, 'PUT', $path, ['events' => ['invoice.issued']], 403);
$t->check('nothing is published by default', $a, 'GET', $path, null, 200,
    static fn(array $v): bool => $v['enabled'] === [] && count($v['available']) === 6);
$t->check('an unknown event is refused', $a, 'PUT', $path, ['events' => ['invoice.issued', 'salary.paid']], 422);

$before = $issue('EV-OLD-' . $tag, 'invoice', 1000);
$t->record('a workspace that chose nothing publishes nothing', $publish() === [], 'no event');
$t->check('choose every event', $a, 'PUT', $path, ['events' => ['invoice.issued', 'invoice.cancelled', 'payment.recorded',
    'payment.reversed', 'item.overdue', 'import.completed']], 200, static fn(array $v): bool => count($v['enabled']) === 6);
$anHourAgo();
$t->record('what happened before the choice is not published', $publish() === [], 'no event');

// Documents.
$invoice = $issue('EV-1-' . $tag, 'invoice', 7000);
$dispatcher->events = [];
$service->publishDue();
$t->record('a row that was just written waits for the next run',
    array_filter($dispatcher->events, static fn(FinancialEvent $e): bool => $e->workspaceId === $space) === [], 'no event');
$events = $publish();
$t->record('issuing publishes one event', $types($events) === ['invoice.issued'] && $events[0] instanceof InvoiceIssuedEvent
    && $events[0]->recordId === $invoice && $events[0]->recordType === 'invoice', implode(',', $types($events)));
$issued = $events[0];
$data = $issued->getWebhookSerializable();
$t->record('the data has only the documented fields', array_keys($data) === ['eventId', 'type', 'version', 'workspaceId', 'recordType',
    'recordId', 'categoryId', 'occurredAt', 'url'] && str_contains($data['url'], 'view=documents') && $data['version'] === 1 && $data['type'] === 'invoice.issued', implode(',', array_keys($data)));
$json = json_encode($data);
$t->record('the data has no amount, name or number of the document', !str_contains($json, '7000') && !str_contains($json, '70.00')
    && !str_contains($json, 'Secret') && !str_contains($json, 'EV-1'), $json);
$t->record('the same fact is not published again', $publish() === [], 'no event');
$bill = $issue('EV-2-' . $tag, 'bill', 3000);
$t->checkModule('cancel the bill', $a, 'librefinance_invoicing', 'POST', $base . "/invoices/$bill/cancel",
    ['expectedVersion' => 1, 'reason' => 'Synthetic'], 200);
$events = $publish();
$t->record('issuing and cancelling are published in order', $types($events) === ['invoice.issued', 'invoice.cancelled']
    && $events[1]->recordType === 'bill' && $events[0]->eventId !== $events[1]->eventId, implode(',', $types($events)));

// Payments: of an invoice, which also changes its receivable, and of a payable.
$journal = (int)$t->check('post a deposit', $a, 'POST', $base . '/journals', ['debitId' => (int)$accounts['1000'],
    'creditId' => (int)$accounts['4000'], 'amountMinor' => 7000, 'date' => '2026-11-21', 'memo' => 'Synthetic', 'externalKey' => 'events-' . $tag], 201)['id'];
$t->checkModule('allocate the deposit', $a, 'librefinance_invoicing', 'POST', $base . "/invoices/$invoice/allocations",
    ['journalId' => $journal, 'bankAccountId' => (int)$accounts['1000'], 'amountMinor' => 7000], 201);
$events = $publish();
$t->record('the payment of an invoice is one event, not two', $types($events) === ['payment.recorded']
    && $events[0]->recordType === 'invoice', implode(',', $types($events)));
$obligation = static fn(string $reference, string $due): int => (int)$t->checkModule("payable $reference", $a, 'librefinance_obligations', 'POST',
    $base . '/obligations', ['kind' => 'payable', 'description' => 'Synthetic', 'amountMinor' => 5000, 'issuedOn' => $due < '2026' ? '2020-01-01' : '2026-11-01',
        'dueOn' => $due, 'reference' => $reference, 'contactId' => $contact], 201)['id'];
$payable = $obligation('EV-P1-' . $tag, '2099-01-01');
$t->checkModule('settle part of the payable', $a, 'librefinance_obligations', 'POST', $base . "/obligations/$payable/settlements",
    ['amountMinor' => 2000, 'paidOn' => '2026-11-21', 'operationKey' => 'events:pay:' . $tag], 201);
$t->checkModule('an impossible settlement fails', $a, 'librefinance_obligations', 'POST', $base . "/obligations/$payable/settlements",
    ['amountMinor' => 999999, 'paidOn' => '2026-11-21', 'operationKey' => 'events:bad:' . $tag], 409);
$events = $publish();
$t->record('a payable has an event, and an operation that failed has none', $types($events) === ['payment.recorded']
    && $events[0] instanceof PaymentRecordedEvent && $events[0]->recordType === 'payable' && $events[0]->recordId === $payable,
    implode(',', $types($events)));

// An import is one event.
$t->checkModule('import a bank statement', $a, 'librefinance_banking', 'POST', $base . '/imports', ['bankAccountId' => (int)$accounts['1000'],
    'csv' => "id,date,amount,description\ne1-$tag,2026-11-20,100.00,One\ne2-$tag,2026-11-20,-25.00,Two\ne3-$tag,2026-11-20,5.00,Three\n"], 201);
$events = $publish();
$t->record('three imported transactions are one event', $types($events) === ['import.completed'] && $events[0]->recordType === 'import'
    && $events[0]->recordId === 0, implode(',', $types($events)));

// Overdue items, once each. The cursor goes back to the day before the due date.
$late = $obligation('EV-L1-' . $tag, '2020-01-10');
$paid = $obligation('EV-L2-' . $tag, '2020-01-10');
$t->checkModule('pay one of them', $a, 'librefinance_obligations', 'POST', $base . "/obligations/$paid/settlements",
    ['amountMinor' => 5000, 'paidOn' => '2020-01-09', 'operationKey' => 'events:late:' . $tag], 201);
$publish();
$q = $db->getQueryBuilder();
$q->select('cursors')->from('lfe_settings')->where($q->expr()->eq('space_id', $q->createNamedParameter($space, IQueryBuilder::PARAM_INT)));
$cursors = json_decode((string)$q->executeQuery()->fetchOne(), true);
$u = $db->getQueryBuilder();
$u->update('lfe_settings')->set('cursors', $u->createNamedParameter(json_encode(['overdue' => '2020-01-09'] + $cursors)))
    ->where($u->expr()->eq('space_id', $u->createNamedParameter($space, IQueryBuilder::PARAM_INT)))->executeStatement();
$events = $publish();
$t->record('only the open item is overdue', $types($events) === ['item.overdue'] && $events[0]->recordId === $late, implode(',', $types($events)));
$t->record('an overdue item is published once', $publish() === [], 'no event');

// A broken rule and an event that was turned off.
$dispatcher->fails = true;
$x = $issue('EV-3-' . $tag, 'invoice', 100);
$y = $issue('EV-4-' . $tag, 'invoice', 100);
$events = $publish();
$t->record('a broken rule does not stop the next event', array_map(static fn(FinancialEvent $e): int => $e->recordId, $events) === [$x, $y], (string)count($events));
$dispatcher->fails = false;
$t->record('nor is the failed event offered again', $publish() === [], 'no event');
$t->check('turn off all but one', $a, 'PUT', $path, ['events' => ['invoice.cancelled']], 200);
$issue('EV-5-' . $tag, 'invoice', 100);
$t->record('an event that is off is not published', $publish() === [], 'no event');

// The installed rule engine of Nextcloud Flow.
$manager = $server->get(\OCA\WorkflowEngine\Manager::class);
$entity = $server->get(FinancialRecord::class);
$operation = $server->get(SyntheticOperation::class);
$check = static fn(string $class, string $operator, string $value): array => ['class' => $class, 'operator' => $operator, 'value' => $value];
$rules = [];
$rule = static function (string $name, array $checks, ScopeContext $scope) use ($manager, &$rules): void {
    $rules[] = [(int)$manager->addOperation(SyntheticOperation::class, $name, $checks, '', $scope, FinancialRecord::class, [InvoiceIssuedEvent::class])['id'], $scope];
};
$matching = static function (FinancialEvent $event) use ($manager, $entity, $operation, $tag): array {
    $matcher = $manager->getRuleMatcher();
    $matcher->setEventName($event::class);
    $matcher->setEntity($entity);
    $matcher->setOperation($operation);
    $entity->prepareRuleMatcher($matcher, $event::class, $event);
    $names = array_filter(array_column($matcher->getFlows(false), 'name'), static fn(string $n): bool => str_ends_with($n, $tag));
    sort($names);
    return array_map(static fn(string $n): string => explode(' ', $n)[0], $names);
};
$admin = new ScopeContext(IManager::SCOPE_ADMIN);
$event = new InvoiceIssuedEvent('synthetic-1', $space, 'invoice', $invoice, 7, time(), 'https://cloud.example.org/');
try {
    $rule('here ' . $tag, [$check(WorkspaceCheck::class, 'is', (string)$space)], $admin);
    $rule('elsewhere ' . $tag, [$check(WorkspaceCheck::class, '!is', (string)$space)], $admin);
    $rule('category ' . $tag, [$check(CategoryCheck::class, 'is', '3, 7'), $check(RecordTypeCheck::class, 'is', 'invoice,bill')], $admin);
    $rule('payables ' . $tag, [$check(RecordTypeCheck::class, 'is', 'payable')], $admin);
    $rule('ofviewer ' . $tag, [$check(WorkspaceCheck::class, 'is', (string)$space)], new ScopeContext(IManager::SCOPE_USER, $b));
    $t->record('Flow runs the rules whose conditions match', $matching($event) === ['category', 'here', 'ofviewer'], implode(',', $matching($event)));
    $t->check('remove the viewer', $a, 'DELETE', $base . '/members/' . $b, null, 200);
    $t->record('a personal rule stops when its owner loses access', $matching($event) === ['category', 'here'], implode(',', $matching($event)));
    $t->record('the text for Flow actions has no amount or name', in_array($entity->getDisplayText(), ['LibreFinance: Invoice issued', 'LibreFinance: Fatura emitida'], true)
        && $entity->getUrl() === 'https://cloud.example.org/', $entity->getDisplayText());
    foreach ([[WorkspaceCheck::class, 'is', 'home'], [RecordTypeCheck::class, 'is', 'salary'], [CategoryCheck::class, 'matches', '7']] as [$class, $operator, $value]) {
        try {
            $server->get($class)->validateCheck($operator, $value);
            $refused = false;
        } catch (\UnexpectedValueException) {
            $refused = true;
        }
        $t->record("the condition '$operator $value' is refused", $refused, 'validation');
    }
} finally {
    foreach ($rules as [$id, $scope]) {
        $manager->deleteOperation($id, $scope);
    }
}
$t->finish();
