<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

/**
 * Expense claims and advances (#644): nobody approves their own, one payable per approval,
 * repeated receipts are flagged, advances balance, and people see only their own claims.
 */
require_once dirname(__DIR__, 5) . '/lib/base.php';
require_once dirname(__DIR__) . '/TestHarness.php';
use LibreFinance\Tests\Integration\TestHarness;

$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$app = 'librefinance_obligations';
$tag = bin2hex(random_bytes(4));
$error = static fn(string $code): callable => static fn(array $v): bool => ($v['error'] ?? null) === $code;
$ids = static fn(array $v): array => array_column($v['claims'], 'id');

$space = $t->check('create expenses workspace', $a, 'POST', '/spaces',
    ['name' => 'Synthetic expenses ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$base = '/spaces/' . (int)$space['id'];
$other = $t->check('create another workspace', $a, 'POST', '/spaces',
    ['name' => 'Synthetic other expenses ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$otherBase = '/spaces/' . (int)$other['id'];
$contact = (int)$t->check('create the contact to pay', $a, 'POST', $base . '/contacts',
    ['name' => 'Synthetic team member', 'kind' => 'both'], 201)['id'];
$foreignContact = (int)$t->check('create a contact of another workspace', $a, 'POST', $otherBase . '/contacts',
    ['name' => 'Synthetic foreign member', 'kind' => 'both'], 201)['id'];

$file = 'lf-expense-' . $tag . '.txt';
$copy = 'lf-expense-copy-' . $tag . '.txt';
$foreignFile = 'lf-expense-owner-' . $tag . '.txt';
register_shutdown_function(static function () use ($t, $a, $b, $file, $copy, $foreignFile): void {
    foreach ([[$b, $file], [$b, $copy], [$a, $foreignFile]] as [$user, $name]) {
        try {
            $t->davDelete($user, $name);
        } catch (\Throwable) {
        }
    }
});
$t->record('synthetic receipts are uploaded', $t->davPut($b, $file, 'receipt ' . $tag)['code'] === 201
    && $t->davPut($b, $copy, 'receipt ' . $tag)['code'] === 201
    && $t->davPut($a, $foreignFile, 'owner ' . $tag)['code'] === 201, 'native WebDAV');
$fileId = $t->davFileId($b, $file);
$copyId = $t->davFileId($b, $copy);
$foreignFileId = $t->davFileId($a, $foreignFile);

$item = static fn(array $o = []): array => $o + ['spentOn' => '2026-01-15', 'description' => 'Synthetic taxi',
    'amountMinor' => 4210, 'fileId' => null];
$expense = static fn(array $o = []): array => $o + ['kind' => 'expense', 'title' => 'Synthetic visit', 'notes' => null,
    'advanceId' => null, 'items' => [$item(['fileId' => $fileId]), $item(['description' => 'Synthetic lunch', 'amountMinor' => 3000])]];
$claims = $base . '/expense-claims';

// Access: outsiders learn nothing; a viewer writes only their own claims.
$t->checkModule('an outsider cannot list claims', $b, $app, 'GET', $claims, null, 404, $error('space_not_found'));
$t->checkModule('an outsider cannot write a claim', $b, $app, 'POST', $claims, $expense(), 404, $error('space_not_found'));
$t->check('grant viewer', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->checkModule('a file of another person is refused', $b, $app, 'POST', $claims,
    $expense(['items' => [$item(['fileId' => $foreignFileId])]]), 404, $error('receipt_not_found'));
$t->checkModule('a future expense is refused', $b, $app, 'POST', $claims,
    $expense(['items' => [$item(['spentOn' => '2090-01-01'])]]), 422, $error('invalid_expense_date'));
$claim = $t->checkModule('a viewer writes an own draft', $b, $app, 'POST', $claims, $expense(), 201,
    static fn(array $v): bool => $v['status'] === 'draft' && $v['totalMinor'] === 7210 && $v['own'] && !$v['canReview']
        && $v['items'][0]['receiptName'] === $file && $v['items'][0]['duplicates'] === [] && $v['payable'] === null);
$one = $claims . '/' . $claim['id'];
$t->checkModule('the owner does not see the draft of somebody else', $a, $app, 'GET', $one, null, 404, $error('expense_claim_not_found'));
$t->checkModule('nor finds it in the list', $a, $app, 'GET', $claims . '?scope=all', null, 200,
    static fn(array $v): bool => $v['claims'] === []);
$t->checkModule('another workspace does not know the claim', $a, $app, 'GET', $otherBase . '/expense-claims/' . $claim['id'],
    null, 404, $error('expense_claim_not_found'));
$t->checkModule('a viewer cannot list the claims of everybody', $b, $app, 'GET', $claims . '?scope=all', null, 403, $error('permission_denied'));
$claim = $t->checkModule('edit the draft', $b, $app, 'PUT', $one, ['expectedVersion' => 1, 'title' => 'Synthetic client visit']
    + $expense(), 200, static fn(array $v): bool => $v['version'] === 2 && $v['title'] === 'Synthetic client visit' && count($v['items']) === 2);
$t->checkModule('a stale submission is refused', $b, $app, 'POST', $one . '/submit', ['expectedVersion' => 1], 409, $error('concurrent_change'));

// The receipt is the file that was attached, or nothing.
$t->record('the receipt changes after it was attached', $t->davPut($b, $file, 'other content ' . $tag)['code'] === 204, 'native WebDAV');
$t->checkModule('a changed receipt stops the submission', $b, $app, 'POST', $one . '/submit', ['expectedVersion' => 2], 409, $error('receipt_changed'));
$claim = $t->checkModule('attach the receipt again', $b, $app, 'PUT', $one, ['expectedVersion' => 2] + $expense(), 200);
$claim = $t->checkModule('submit the claim', $b, $app, 'POST', $one . '/submit', ['expectedVersion' => 3], 200,
    static fn(array $v): bool => $v['status'] === 'submitted' && $v['submittedAt'] > 0 && $v['payableMinor'] === 7210);
$t->checkModule('a submitted claim is not edited', $b, $app, 'PUT', $one, ['expectedVersion' => 4] + $expense(), 409, $error('expense_status_conflict'));
$download = $t->requestImage($a, $one . '/items/' . $claim['items'][0]['id'] . '/receipt');
$t->record('the reviewer downloads the receipt', $download['code'] === 200 && $download['body'] === 'other content ' . $tag
    && $download['cacheControl'] === ['private, no-store'], 'HTTP ' . $download['code']);
$t->record('an item without receipt has nothing to download',
    $t->requestImage($a, $one . '/items/' . $claim['items'][1]['id'] . '/receipt')['code'] === 404, 'HTTP 404');

// Review: another person, once.
$payables = static fn(): array => $t->request($a, 'GET', $base . '/obligations?kind=payable')['body']['obligations'];
$approve = ['expectedVersion' => 4, 'payableMinor' => 7210, 'dueOn' => '2090-02-10', 'contactId' => $contact];
$t->checkModule('a viewer cannot approve', $b, $app, 'POST', $one . '/approve', $approve, 403, $error('permission_denied'));
$t->checkModule('an amount different from the reviewed one is refused', $a, $app, 'POST', $one . '/approve',
    ['payableMinor' => 7209] + $approve, 409, $error('preview_changed'));
$t->checkModule('a contact of another workspace is refused', $a, $app, 'POST', $one . '/approve',
    ['contactId' => $foreignContact] + $approve, 404, $error('contact_not_found'));
$t->checkModule('a refused approval leaves the claim waiting', $a, $app, 'GET', $one, null, 200,
    static fn(array $v): bool => $v['status'] === 'submitted' && $v['version'] === 4);
$t->record('and creates no payable', $payables() === [], 'no payable');
$race = $t->parallel(
    ['user' => $a, 'method' => 'POST', 'path' => $one . '/approve', 'data' => $approve, 'module' => $app],
    ['user' => $a, 'method' => 'POST', 'path' => $one . '/approve', 'data' => $approve, 'module' => $app]);
$codes = array_column($race, 'code');
sort($codes);
$t->record('of two simultaneous approvals one wins', $codes === [200, 409], json_encode($race));
$t->record('one payable exists', count($payables()) === 1 && (int)$payables()[0]['amount_minor'] === 7210
    && (int)$payables()[0]['contact_id'] === $contact, json_encode($payables()));
$t->checkModule('approving again is refused', $a, $app, 'POST', $one . '/approve', ['expectedVersion' => 5] + $approve, 409, $error('expense_status_conflict'));
$t->checkModule('the claimant sees the decision and the payable', $b, $app, 'GET', $one, null, 200,
    static fn(array $v): bool => $v['status'] === 'approved' && $v['decidedBy'] === $a && $v['payable']['amountMinor'] === 7210
        && $v['payable']['status'] === 'open');

// Own claims are decided by somebody else, whatever the role.
$mine = $t->checkModule('the owner writes an own claim', $a, $app, 'POST', $claims,
    $expense(['items' => [$item(['fileId' => $foreignFileId, 'amountMinor' => 9900])]]), 201);
$mineUrl = $claims . '/' . $mine['id'];
$t->checkModule('the owner submits it', $a, $app, 'POST', $mineUrl . '/submit', ['expectedVersion' => 1], 200,
    static fn(array $v): bool => !$v['canReview']);
$t->checkModule('nobody approves an own claim', $a, $app, 'POST', $mineUrl . '/approve',
    ['expectedVersion' => 2, 'payableMinor' => 9900, 'dueOn' => '2090-02-10'], 403, $error('expense_own_claim'));
$t->checkModule('nor declines it', $a, $app, 'POST', $mineUrl . '/decline', ['expectedVersion' => 2, 'note' => 'x'], 403, $error('expense_own_claim'));
$t->checkModule('a viewer does not see the claim of the owner', $b, $app, 'GET', $mineUrl, null, 404, $error('expense_claim_not_found'));
$t->checkModule('nor finds it in the own list', $b, $app, 'GET', $claims, null, 200, static fn(array $v): bool => $ids($v) === [$claim['id']]);
$t->record('nor downloads its receipt',
    $t->requestImage($b, $mineUrl . '/items/' . $mine['items'][0]['id'] . '/receipt')['code'] === 404, 'HTTP 404');
$t->check('make the other person an operator', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'operator'], 200);
$t->checkModule('an operator still sees only own claims', $b, $app, 'GET', $mineUrl, null, 404, $error('expense_claim_not_found'));
$t->check('make the other person a manager', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'manager'], 200);
$t->checkModule('a reason is required to decline', $b, $app, 'POST', $mineUrl . '/decline', ['expectedVersion' => 2, 'note' => ' '], 422, $error('expense_note_required'));
$t->checkModule('a manager declines the claim of the owner', $b, $app, 'POST', $mineUrl . '/decline',
    ['expectedVersion' => 2, 'note' => 'Synthetic reason'], 200, static fn(array $v): bool => $v['status'] === 'declined'
        && $v['decisionNote'] === 'Synthetic reason' && $v['payable'] === null);
$t->record('a declined claim creates no payable', count($payables()) === 1, 'one payable');

// Repeated receipts: the same content in another file, and the same day and amount.
$repeated = $t->checkModule('a repeated receipt is flagged', $b, $app, 'POST', $claims, $expense(['items' => [
    $item(['fileId' => $copyId, 'amountMinor' => 1, 'spentOn' => '2026-01-02']), $item(['amountMinor' => 3000])]]), 201,
    static fn(array $v): bool => $v['items'][1]['duplicates'] === [['reason' => 'same_day_and_amount', 'claimId' => $claim['id']]]);
$t->record('the copied file is uploaded with the receipt content',
    $t->davPut($b, $copy, 'other content ' . $tag)['code'] === 204, 'native WebDAV');
$t->checkModule('another file with the same content is the same receipt', $b, $app, 'PUT', $claims . '/' . $repeated['id'],
    ['expectedVersion' => 1] + $expense(['items' => [$item(['fileId' => $copyId, 'amountMinor' => 1, 'spentOn' => '2026-01-02'])]]), 200,
    static fn(array $v): bool => $v['items'][0]['duplicates'] === [['reason' => 'same_file', 'claimId' => $claim['id']]]);
$t->checkModule('discard the repeated claim', $b, $app, 'POST', $claims . '/' . $repeated['id'] . '/cancel', ['expectedVersion' => 2], 200,
    static fn(array $v): bool => $v['status'] === 'cancelled');

// Advance: paid, accounted for by an expense and closed with the rest given back.
$advance = $t->checkModule('ask for an advance', $b, $app, 'POST', $claims,
    ['kind' => 'advance', 'title' => 'Synthetic trip', 'amountMinor' => 10000, 'items' => []], 201);
$advanceUrl = $claims . '/' . $advance['id'];
$t->checkModule('an advance not approved covers nothing', $b, $app, 'POST', $claims, $expense(['advanceId' => $advance['id']]), 409, $error('advance_not_open'));
$t->checkModule('submit the advance', $b, $app, 'POST', $advanceUrl . '/submit', ['expectedVersion' => 1], 200);
$advance = $t->checkModule('approve the advance', $a, $app, 'POST', $advanceUrl . '/approve',
    ['expectedVersion' => 2, 'payableMinor' => 10000, 'dueOn' => '2090-01-10', 'contactId' => $contact], 200,
    static fn(array $v): bool => $v['availableMinor'] === 0);
$t->checkModule('an advance not paid out is not closed', $a, $app, 'POST', $advanceUrl . '/close',
    ['expectedVersion' => 3, 'returnMinor' => 0, 'dueOn' => '2090-03-10'], 409, $error('advance_not_paid'));
$t->checkModule('pay the advance', $a, $app, 'POST', $base . '/obligations/' . $advance['payable']['id'] . '/settlements',
    ['amountMinor' => 10000, 'paidOn' => '2026-06-01', 'operationKey' => 'expense-advance-' . $tag], 201);
$spent = $t->checkModule('account for the advance', $b, $app, 'POST', $claims,
    $expense(['advanceId' => $advance['id'], 'items' => [$item(['amountMinor' => 6500, 'spentOn' => '2026-06-02'])]]), 201,
    static fn(array $v): bool => $v['coveredMinor'] === 6500 && $v['payableMinor'] === 0);
$t->checkModule('submit the expense of the advance', $b, $app, 'POST', $claims . '/' . $spent['id'] . '/submit', ['expectedVersion' => 1], 200);
$t->checkModule('an advance with a claim waiting is not closed', $a, $app, 'POST', $advanceUrl . '/close',
    ['expectedVersion' => 3, 'returnMinor' => 10000, 'dueOn' => '2090-03-10'], 409, $error('advance_in_use'));
$t->checkModule('approve the expense against the advance', $a, $app, 'POST', $claims . '/' . $spent['id'] . '/approve',
    ['expectedVersion' => 2, 'payableMinor' => 0, 'dueOn' => '2090-02-10'], 200,
    static fn(array $v): bool => $v['payable'] === null && $v['coveredMinor'] === 6500);
$t->checkModule('the advance shows what is left', $b, $app, 'GET', $advanceUrl, null, 200,
    static fn(array $v): bool => $v['accountedMinor'] === 6500 && $v['availableMinor'] === 3500 && $v['version'] === 4);
$t->checkModule('nobody closes an own advance', $b, $app, 'POST', $advanceUrl . '/close',
    ['expectedVersion' => 4, 'returnMinor' => 3500, 'dueOn' => '2090-03-10'], 403, $error('expense_own_claim'));
$t->checkModule('close the advance', $a, $app, 'POST', $advanceUrl . '/close',
    ['expectedVersion' => 4, 'returnMinor' => 3500, 'dueOn' => '2090-03-10', 'contactId' => $contact], 200,
    static fn(array $v): bool => $v['status'] === 'settled' && $v['returnedMinor'] === 3500 && $v['availableMinor'] === 0
        && $v['returnReceivable']['amountMinor'] === 3500);
$t->checkModule('the rest is one receivable', $a, $app, 'GET', $base . '/obligations?kind=receivable', null, 200,
    static fn(array $v): bool => count($v['obligations']) === 1 && (int)$v['obligations'][0]['amount_minor'] === 3500);
$t->checkModule('a closed advance covers nothing more', $b, $app, 'POST', $claims, $expense(['advanceId' => $advance['id']]), 409, $error('advance_not_open'));
$t->checkModule('the own list filters by status', $b, $app, 'GET', $claims . '?status=approved', null, 200,
    static fn(array $v): bool => $ids($v) === [$spent['id'], $claim['id']]);
$t->finish();
