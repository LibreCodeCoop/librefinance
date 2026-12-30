<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

/**
 * Contracts linked to recurring billing (#608): versions, amendments that only reach open periods,
 * one document per period, totals from the linked documents and access between workspaces.
 */
require_once dirname(__DIR__, 5) . '/lib/base.php';
require_once dirname(__DIR__) . '/TestHarness.php';
use LibreFinance\Tests\Integration\TestHarness;

$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$app = 'librefinance_invoicing';
$tag = bin2hex(random_bytes(4));
$error = static fn(string $code): callable => static fn(array $v): bool => ($v['error'] ?? null) === $code;
$recurring = \OC::$server->get(\OCA\LibreFinance\Domain\Invoicing\RecurringInvoiceTemplateService::class);

$space = $t->check('create contracts workspace', $a, 'POST', '/spaces',
    ['name' => 'Synthetic contracts ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$base = '/spaces/' . (int)$space['id'];
$other = $t->check('create another workspace', $a, 'POST', '/spaces',
    ['name' => 'Synthetic other contracts ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$otherBase = '/spaces/' . (int)$other['id'];
$contact = (int)$t->check('create contract party', $a, 'POST', $base . '/contacts',
    ['name' => 'Synthetic contract party', 'kind' => 'both'], 201)['id'];
$foreign = (int)$t->check('create party of another workspace', $a, 'POST', $otherBase . '/contacts',
    ['name' => 'Synthetic foreign party', 'kind' => 'both'], 201)['id'];
$lines = [['description' => 'Synthetic support', 'quantity' => 1, 'unitPriceMinor' => 10000, 'taxRuleId' => null]];
$terms = ['country' => 'BR', 'region' => null, 'lines' => $lines, 'firstIssueOn' => '2028-01-31',
    'frequency' => 'monthly', 'interval' => 1, 'endOfMonth' => 'clamp', 'dueDays' => 10, 'leadDays' => 0, 'autoIssue' => false];
$body = static fn(array $o = []): array => $o + ['kind' => 'customer', 'number' => 'C-' . $tag, 'contactId' => $contact,
    'title' => 'Synthetic support contract', 'startsOn' => '2028-01-01', 'endsOn' => '2028-06-15',
    'notes' => 'Synthetic note', 'responsible' => 'Synthetic person', 'renewal' => 'manual', 'noticeDays' => 30,
    'terms' => $terms];
$approve = static fn(array $changes, string $key = 'changes'): array => [
    'approvedIssueOn' => array_column($changes[$key], 'issueOn'),
    'approvedTotalsMinor' => array_column($changes[$key], 'totalMinor')];
$issueOn = static fn(array $detail): array => array_column($detail['periods'], 'issueOn');
$agreed = static fn(array $detail): array => array_column($detail['periods'], 'agreedMinor');
$statuses = static fn(array $detail): array => array_column($detail['periods'], 'status');

// Draft: full validation, unique number, no schedule yet.
$t->checkModule('an outsider cannot register a contract', $b, $app, 'POST', $base . '/contracts', $body(), 404);
$t->checkModule('a party of another workspace is refused', $a, $app, 'POST', $base . '/contracts',
    $body(['contactId' => $foreign]), 404, $error('contact_not_found'));
$t->checkModule('an end before the start is refused', $a, $app, 'POST', $base . '/contracts',
    $body(['endsOn' => '2027-12-31']), 422, $error('invalid_contract_period'));
$draft = $t->checkModule('register a draft contract', $a, $app, 'POST', $base . '/contracts', $body(), 201,
    static fn(array $v): bool => $v['contract']['status'] === 'draft' && $v['contract']['version'] === 1
        && $v['contract']['noticeOn'] === '2028-05-16' && $v['periods'] === [] && count($v['versions']) === 1
        && $v['versions'][0]['author'] === $a && $v['versions'][0]['createdAt'] > 0);
$id = (int)$draft['contract']['id'];
$root = $base . '/contracts/' . $id;
$t->checkModule('the number is unique per kind', $a, $app, 'POST', $base . '/contracts', $body(), 409,
    $error('contract_number_conflict'));
$supplier = $t->checkModule('a supplier contract may use the same number', $a, $app, 'POST', $base . '/contracts',
    $body(['kind' => 'supplier', 'terms' => null, 'endsOn' => null]), 201,
    static fn(array $v): bool => $v['contract']['terms'] === null && $v['contract']['noticeOn'] === null);
$t->checkModule('edit the draft', $a, $app, 'PUT', $root, $body(['title' => 'Synthetic support plan']) + ['expectedVersion' => 1], 200,
    static fn(array $v): bool => $v['contract']['title'] === 'Synthetic support plan' && $v['contract']['version'] === 2
        && $v['versions'][1]['details']['title'] === 'Synthetic support contract');
$t->checkModule('a stale edit is refused', $a, $app, 'PUT', $root, $body() + ['expectedVersion' => 1], 409, $error('concurrent_change'));

// Activation approves exactly the reviewed billing.
$preview = $t->checkModule('preview the billing', $a, $app, 'GET', $root . '/billing-preview', null, 200,
    static fn(array $v): bool => $v['complete'] === true && $v['totalMinor'] === 50000
        && array_column($v['occurrences'], 'issueOn') === ['2028-01-31', '2028-02-29', '2028-03-31', '2028-04-30', '2028-05-31']);
$t->checkModule('an unreviewed billing is refused', $a, $app, 'POST', $root . '/activate',
    ['expectedVersion' => 2, 'approvedIssueOn' => ['2028-01-31'], 'approvedTotalsMinor' => [10000]], 409, $error('preview_changed'));
$t->checkModule('a refused activation leaves the draft as it was', $a, $app, 'GET', $root, null, 200,
    static fn(array $v): bool => $v['contract']['status'] === 'draft' && $v['contract']['version'] === 2 && $v['periods'] === []);
$active = $t->checkModule('activate the contract', $a, $app, 'POST', $root . '/activate',
    ['expectedVersion' => 2] + $approve($preview, 'occurrences'), 200,
    static fn(array $v): bool => $v['contract']['status'] === 'active' && $v['contract']['totals']['agreedMinor'] === 50000
        && $v['contract']['totals']['agreedThrough'] === null && $v['contract']['totals']['invoicedMinor'] === 0
        && $v['contract']['totals']['nextIssueOn'] === '2028-01-31' && count($v['periods']) === 5);
$t->checkModule('a retried activation bills nothing twice', $a, $app, 'POST', $root . '/activate',
    ['expectedVersion' => 2] + $approve($preview, 'occurrences'), 409, $error('contract_status_conflict'));
$template = (int)$active['contract']['totals']['templateId'];
$templates = $t->checkModule('one recurring template belongs to the contract', $a, $app, 'GET', $base . '/invoice-recurring-templates', null, 200,
    static fn(array $v): bool => count($v['templates']) === 1 && $v['templates'][0]['id'] === $template
        && $v['templates'][0]['contractId'] === $id)['templates'];
foreach (['pause', 'stop'] as $action) {
    $t->checkModule($action . ' of a contract template goes through the contract', $a, $app, 'POST',
        $base . '/invoice-recurring-templates/' . $template . '/' . $action, [], 409, $error('recurrence_managed_by_contract'));
}
$t->checkModule('agreed terms are locked after activation', $a, $app, 'PUT', $root, $body(['endsOn' => null]) + ['expectedVersion' => 3], 409,
    $error('contract_terms_locked'));
$t->checkModule('notes stay editable', $a, $app, 'PUT', $root, $body(['notes' => 'New note']) + ['expectedVersion' => 3], 200,
    static fn(array $v): bool => $v['contract']['notes'] === 'New note' && $v['contract']['version'] === 4);

// Two periods get a draft; one is issued and partly paid.
$recurring->generateDue('2028-02-29');
$recurring->generateDue('2028-02-29');
$now = $t->checkModule('each due period has exactly one document', $a, $app, 'GET', $root, null, 200,
    static fn(array $v): bool => array_slice($statuses($v), 0, 3) === ['created', 'created', 'pending']
        && $v['contract']['totals']['draftMinor'] === 20000 && $v['contract']['totals']['invoicedMinor'] === 0);
$first = (int)$now['periods'][0]['document']['id'];
$t->checkModule('issue the first invoice', $a, $app, 'POST', $base . '/invoices/' . $first . '/issue', [], 200);
$journals = count($t->check('journals before the amendment', $a, 'GET', $base . '/journals', null, 200)['journals']);

// An index adjustment reaches only the periods without a document, after preview and approval.
$adjust = ['effectiveOn' => '2028-02-01', 'percent' => '4.62'];
$plan = $t->checkModule('preview an index adjustment', $a, $app, 'POST', $root . '/amendments/preview', $adjust, 200,
    static fn(array $v): bool => array_column($v['changes'], 'issueOn') === ['2028-03-31', '2028-04-30', '2028-05-31']
        && array_column($v['changes'], 'totalMinor') === [10462, 10462, 10462]
        && array_column($v['alreadyCreated'], 'issueOn') === ['2028-02-29'] && $v['lines'][0]['unitPriceMinor'] === 10462);
$t->checkModule('the preview wrote nothing', $a, $app, 'GET', $root, null, 200,
    static fn(array $v): bool => $v['contract']['version'] === 4 && $agreed($v) === [10000, 10000, 10000, 10000, 10000]);
$t->checkModule('an amendment needs a reason', $a, $app, 'POST', $root . '/amendments',
    $adjust + ['expectedVersion' => 4, 'reason' => ''] + $approve($plan), 422, $error('contract_reason_required'));
$t->checkModule('an unreviewed amendment is refused', $a, $app, 'POST', $root . '/amendments',
    $adjust + ['expectedVersion' => 4, 'reason' => 'Index', 'approvedIssueOn' => ['2028-03-31'], 'approvedTotalsMinor' => [1]],
    409, $error('preview_changed'));
$t->checkModule('approve the adjustment', $a, $app, 'POST', $root . '/amendments',
    $adjust + ['expectedVersion' => 4, 'reason' => 'Yearly adjustment', 'indexName' => 'Synthetic index'] + $approve($plan), 200,
    static fn(array $v): bool => $agreed($v) === [10000, 10000, 10462, 10462, 10462] && $v['contract']['version'] === 5
        && $v['contract']['totals']['agreedMinor'] === 51386
        && $v['versions'][0]['action'] === 'amended' && $v['versions'][0]['percent'] === '4.62'
        && $v['versions'][0]['indexName'] === 'Synthetic index' && $v['versions'][0]['author'] === $a
        && $v['versions'][1]['terms']['lines'][0]['unitPriceMinor'] === 10000);
$t->checkModule('a retried amendment is refused', $a, $app, 'POST', $root . '/amendments',
    $adjust + ['expectedVersion' => 4, 'reason' => 'Yearly adjustment'] + $approve($plan), 409, $error('concurrent_change'));
$t->checkModule('the issued invoice kept its amount', $a, $app, 'GET', $base . '/invoices/' . $first, null, 200,
    static fn(array $v): bool => (int)$v['invoice']['total_minor'] === 10000 && $v['invoice']['status'] === 'issued');
$t->check('the amendment posted nothing', $a, 'GET', $base . '/journals', null, 200,
    static fn(array $v): bool => count($v['journals']) === $journals);

// A later amendment keeps March with the terms approved for it.
$raise = ['effectiveOn' => '2028-04-01', 'lines' => [['description' => 'Synthetic support plus', 'quantity' => 2,
    'unitPriceMinor' => 6000, 'taxRuleId' => null]], 'dueDays' => 20];
$plan = $t->checkModule('preview new items from April', $a, $app, 'POST', $root . '/amendments/preview', $raise, 200,
    static fn(array $v): bool => array_column($v['changes'], 'totalMinor') === [12000, 12000]
        && array_column($v['changes'], 'dueOn') === ['2028-05-20', '2028-06-20']);
$t->checkModule('approve new items', $a, $app, 'POST', $root . '/amendments',
    $raise + ['expectedVersion' => 5, 'reason' => 'More hours'] + $approve($plan), 200);
$recurring->generateDue('2028-04-30');
$late = $t->checkModule('each period used the terms in force on its date', $a, $app, 'GET', $root, null, 200,
    static fn(array $v): bool => array_map(static fn(array $p): ?int => $p['document']['totalMinor'] ?? null, $v['periods'])
        === [10000, 10000, 10462, 12000, null]);
$t->checkModule('March kept its item description', $a, $app, 'GET', $base . '/invoices/' . (int)$late['periods'][2]['document']['id'], null, 200,
    static fn(array $v): bool => $v['lines'][0]['description'] === 'Synthetic support');

// Shorten, then extend: cut periods return once and the extension adds the rest.
$short = ['effectiveOn' => '2028-05-01', 'changeEnd' => true, 'endsOn' => '2028-05-15'];
$plan = $t->checkModule('preview an earlier end', $a, $app, 'POST', $root . '/amendments/preview', $short, 200,
    static fn(array $v): bool => array_column($v['changes'], 'change') === ['cancelled'] && $v['endsOn'] === '2028-05-15');
$t->checkModule('approve the earlier end', $a, $app, 'POST', $root . '/amendments',
    $short + ['expectedVersion' => 6, 'reason' => 'Shorter'] + $approve($plan), 200,
    static fn(array $v): bool => $statuses($v)[4] === 'cancelled' && $v['contract']['endsOn'] === '2028-05-15'
        && $v['contract']['noticeOn'] === '2028-04-15');
$long = ['effectiveOn' => '2028-05-01', 'changeEnd' => true, 'endsOn' => '2028-07-31'];
$plan = $t->checkModule('preview a later end', $a, $app, 'POST', $root . '/amendments/preview', $long, 200,
    static fn(array $v): bool => array_column($v['changes'], 'issueOn') === ['2028-05-31', '2028-06-30', '2028-07-31']
        && array_unique(array_column($v['changes'], 'change')) === ['added']);
$t->checkModule('approve the later end', $a, $app, 'POST', $root . '/amendments',
    $long + ['expectedVersion' => 7, 'reason' => 'Extended'] + $approve($plan), 200,
    static fn(array $v): bool => $issueOn($v) === ['2028-01-31', '2028-02-29', '2028-03-31', '2028-04-30', '2028-05-31',
        '2028-06-30', '2028-07-31'] && $statuses($v)[4] === 'pending');

// Suspend, resume and end: nothing new while suspended, nothing deleted.
$t->checkModule('a suspension needs a reason', $a, $app, 'POST', $root . '/suspend', ['expectedVersion' => 8], 422,
    $error('contract_reason_required'));
$t->checkModule('suspend', $a, $app, 'POST', $root . '/suspend', ['expectedVersion' => 8, 'reason' => 'Synthetic pause'], 200,
    static fn(array $v): bool => $v['contract']['status'] === 'suspended' && $v['contract']['suspendedOn'] !== null);
$t->checkModule('a suspended contract cannot be amended', $a, $app, 'POST', $root . '/amendments/preview', $long, 409,
    $error('contract_status_conflict'));
$recurring->generateDue('2028-05-31');
$t->checkModule('a suspended contract creates nothing', $a, $app, 'GET', $root, null, 200,
    static fn(array $v): bool => $statuses($v)[4] === 'pending');
$t->checkModule('the template cannot be resumed around the contract', $a, $app, 'POST',
    $base . '/invoice-recurring-templates/' . $template . '/resume', [], 409, $error('recurrence_managed_by_contract'));
// Pretend the suspension started before the May period and today is in June.
$db = \OC::$server->get(\OCP\IDBConnection::class);
$int = \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT;
$recurring->skipPeriods(...(static function () use ($template, $space): array {
    \OC::$server->get(\OCP\IUserSession::class)->setUser(\OC::$server->get(\OCP\IUserManager::class)->get('lfmaintestA'));
    return [(int)$space['id'], $template, '2028-05-01', '2028-06-01'];
})());
$t->checkModule('resume', $a, $app, 'POST', $root . '/resume', ['expectedVersion' => 9], 200,
    static fn(array $v): bool => $v['contract']['status'] === 'active' && $v['contract']['suspendedOn'] === null);
$recurring->generateDue('2028-06-30');
$t->checkModule('the suspended period is not billed afterwards', $a, $app, 'GET', $root, null, 200,
    static fn(array $v): bool => array_slice($statuses($v), 4) === ['cancelled', 'created', 'pending']);
$end = $t->checkModule('end the contract', $a, $app, 'POST', $root . '/end', ['expectedVersion' => 10, 'reason' => 'Synthetic end'], 200,
    static fn(array $v): bool => $v['contract']['status'] === 'ended' && $statuses($v)
        === ['created', 'created', 'created', 'created', 'cancelled', 'created', 'cancelled'] && $v['contract']['needsAttention'] === false);
$recurring->generateDue('2028-12-31');
$t->checkModule('an ended contract creates nothing and keeps its documents', $a, $app, 'GET', $root, null, 200,
    static fn(array $v): bool => $statuses($v) === $statuses($end) && count($v['versions']) === 11
        && array_column($v['versions'], 'version') === range(11, 1));
$t->checkModule('the documents of the contract are exactly one per period', $a, $app, 'GET', $base . '/invoices', null, 200,
    static fn(array $v): bool => count($v['invoices']) === 5);

// Totals equal the linked documents, also after a payment and a cancellation.
$account = $t->check('create contract bank account', $a, 'POST', $base . '/accounts',
    ['code' => 'CTRBANK', 'name' => 'Synthetic bank', 'class' => 'asset', 'isBank' => true], 201);
$chart = array_column($t->check('chart of accounts', $a, 'GET', $base . '/accounts', null, 200)['accounts'], 'id', 'code');
$journal = $t->check('receive part of the first invoice', $a, 'POST', $base . '/journals', ['debitId' => (int)$account['id'],
    'creditId' => (int)$chart['4000'], 'amountMinor' => 2500, 'date' => '2028-02-05', 'memo' => 'Synthetic receipt',
    'externalKey' => 'ctr:' . $tag], 201);
$t->checkModule('allocate the receipt', $a, $app, 'POST', $base . '/invoices/' . $first . '/allocations',
    ['bankAccountId' => (int)$account['id'], 'journalId' => (int)($journal['id'] ?? $journal['journalId']), 'amountMinor' => 2500], 201);
$second = (int)$late['periods'][1]['document']['id'];
$t->checkModule('issue the second invoice', $a, $app, 'POST', $base . '/invoices/' . $second . '/issue', [], 200);
$sum = $t->checkModule('contract totals', $a, $app, 'GET', $root, null, 200)['contract']['totals'];
$documents = $t->checkModule('documents behind the totals', $a, $app, 'GET', $base . '/invoices', null, 200)['invoices'];
$issued = array_filter($documents, static fn(array $i): bool => in_array($i['status'], ['issued', 'partially_paid', 'paid'], true));
$t->record('totals match the linked documents exactly', $sum['invoicedMinor'] === array_sum(array_map(static fn(array $i): int => (int)$i['total_minor'], $issued))
    && $sum['paidMinor'] === 2500 && $sum['openMinor'] === 17500 && $sum['draftMinor'] === 10462 + 12000 + 12000, 'compared', $sum);

// Take over an existing recurrence; one without a contract keeps working.
$spec = ['kind' => 'bill', 'contactId' => $contact, 'country' => 'BR', 'lines' => $lines, 'startOn' => '2028-01-10', 'count' => 3,
    'dueDays' => 5, 'numberPrefix' => 'OLD'];
$seen = $t->checkModule('preview a recurrence without a contract', $a, $app, 'POST', $base . '/invoice-recurring-templates/preview', $spec, 200);
$free = $t->checkModule('approve a recurrence without a contract', $a, $app, 'POST', $base . '/invoice-recurring-templates',
    $spec + ['requestKey' => 'contract-free-' . $tag] + $approve($seen, 'occurrences'), 201,
    static fn(array $v): bool => $v['contractId'] === null);
$t->checkModule('a recurrence without a contract still pauses', $a, $app, 'POST',
    $base . '/invoice-recurring-templates/' . (int)$free['id'] . '/pause', [], 200);
$t->checkModule('and resumes', $a, $app, 'POST', $base . '/invoice-recurring-templates/' . (int)$free['id'] . '/resume', [], 200);
$supplierRoot = $base . '/contracts/' . (int)$supplier['contract']['id'];
$t->checkModule('a customer contract cannot take a purchase recurrence', $a, $app, 'POST',
    $base . '/contracts/' . (int)$t->checkModule('register another customer contract', $a, $app, 'POST', $base . '/contracts',
        $body(['number' => 'X-' . $tag, 'terms' => null]), 201)['contract']['id'] . '/activate',
    ['expectedVersion' => 1, 'templateId' => (int)$free['id']], 422, $error('contract_recurrence_mismatch'));
$linked = $t->checkModule('a supplier contract takes over the recurrence', $a, $app, 'POST', $supplierRoot . '/activate',
    ['expectedVersion' => 1, 'templateId' => (int)$free['id']], 200, static fn(array $v): bool =>
        $v['contract']['totals']['templateId'] === (int)$free['id'] && $v['contract']['terms']['dueDays'] === 5
        && $v['contract']['totals']['agreedMinor'] === 30000);
$t->checkModule('a recurrence belongs to one contract', $a, $app, 'POST',
    $base . '/contracts/' . (int)$t->checkModule('register a second supplier contract', $a, $app, 'POST', $base . '/contracts',
        $body(['kind' => 'supplier', 'number' => 'Y-' . $tag, 'terms' => null, 'endsOn' => null]), 201)['contract']['id'] . '/activate',
    ['expectedVersion' => 1, 'templateId' => (int)$free['id']], 422, $error('contract_recurrence_mismatch'));

// Expiring: only contracts in force whose notice day arrived.
$soon = $t->checkModule('register a contract about to end', $a, $app, 'POST', $base . '/contracts',
    $body(['number' => 'S-' . $tag, 'terms' => null, 'startsOn' => '2020-01-01',
        'endsOn' => date('Y-m-d', time() + 20 * 86400), 'noticeDays' => 30]), 201);
$t->checkModule('a draft is not expiring', $a, $app, 'GET', $base . '/contracts?expiring=1', null, 200,
    static fn(array $v): bool => $v['contracts'] === []);
$t->checkModule('activate it without billing', $a, $app, 'POST', $base . '/contracts/' . (int)$soon['contract']['id'] . '/activate',
    ['expectedVersion' => 1], 200);
$t->checkModule('the expiring list shows only it', $a, $app, 'GET', $base . '/contracts?expiring=1', null, 200,
    static fn(array $v): bool => array_column($v['contracts'], 'id') === [(int)$soon['contract']['id']]
        && $v['contracts'][0]['needsAttention'] === true);
$t->checkModule('filter by kind and status', $a, $app, 'GET', $base . '/contracts?kind=supplier&status=active', null, 200,
    static fn(array $v): bool => array_column($v['contracts'], 'id') === [(int)$supplier['contract']['id']]);

// Access: another workspace, an outsider and a viewer.
$t->checkModule('a contract is not readable from another workspace', $a, $app, 'GET', $otherBase . '/contracts/' . $id, null, 404,
    $error('contract_not_found'));
$t->checkModule('nor changed from it', $a, $app, 'POST', $otherBase . '/contracts/' . (int)$soon['contract']['id'] . '/end',
    ['expectedVersion' => 2, 'reason' => 'x'], 404, $error('contract_not_found'));
$t->checkModule('nor can it take a template of another workspace', $a, $app, 'POST',
    $otherBase . '/contracts/' . (int)$t->checkModule('register a contract elsewhere', $a, $app, 'POST', $otherBase . '/contracts',
        $body(['contactId' => $foreign, 'terms' => null]), 201)['contract']['id'] . '/activate',
    ['expectedVersion' => 1, 'templateId' => $template], 404, $error('recurring_template_not_found'));
foreach ([['GET', '', null], ['GET', '/' . $id, null], ['POST', '/' . $id . '/end', ['expectedVersion' => 11, 'reason' => 'x']]] as [$method, $path, $data]) {
    $t->checkModule('an outsider gets nothing from ' . $method . ' ' . ($path ?: '/'), $b, $app, $method, $base . '/contracts' . $path, $data, 404);
}
$t->check('grant viewer', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->checkModule('a viewer reads contracts', $b, $app, 'GET', $root, null, 200);
$t->checkModule('a viewer cannot register', $b, $app, 'POST', $base . '/contracts', $body(['number' => 'V-' . $tag]), 403);
$t->checkModule('a viewer cannot end', $b, $app, 'POST', $base . '/contracts/' . (int)$soon['contract']['id'] . '/end',
    ['expectedVersion' => 2, 'reason' => 'x'], 403);
$t->checkModule('a viewer cannot amend', $b, $app, 'POST', $base . '/contracts/' . (int)$soon['contract']['id'] . '/amendments',
    ['expectedVersion' => 2, 'reason' => 'x', 'effectiveOn' => '2028-01-01', 'approvedIssueOn' => [], 'approvedTotalsMinor' => []], 403);
$t->check('a file cannot be linked to a contract by a viewer', $b, 'POST', '/evidence/v1' . $base . '/evidence',
    ['fileId' => 1, 'subjectType' => 'contract', 'subjectId' => 'contract:' . $id], 403);
$t->check('a file is not listed from another workspace', $b, 'GET',
    '/evidence/v1' . $otherBase . '/evidence?subjectType=contract&subjectId=contract:' . $id, null, 404);
$t->finish();
