<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Banking;

use OCA\LibreFinance\Domain\Banking\BankingService;
use OCA\LibreFinance\Domain\Banking\ReconciliationCandidateService;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

final class ReconciliationCandidateServiceTest extends TestCase {
    private const JOURNAL_OFFSET = 100;
    private int $currentTx = 0;
    /** Currency the finance stub reports for the bank account. */
    private string $accountCurrency = 'BRL';
    /** Currency carried by the posting on the bank account. */
    private string $postingCurrency = 'BRL';
    /** @var list<int> transactions absent from this workspace */
    private array $missingTransactions = [];
    /** @var list<int> transactions whose candidate journal is absent from this workspace */
    private array $missingJournalsOf = [];
    private bool $emptyCandidates = false;
    private bool $candidatesQueried = false;
    /** A competing claim lands after the candidate lookup has run. */
    private bool $claimAppearsAfterCandidates = false;

    /**
     * The unit environment ships no nextcloud/ocp types. Declare only the minimal
     * boundary the service touches, and only when the real types are absent.
     */
    public static function setUpBeforeClass(): void {
        $stubs = [
            'OCP\\DB\\QueryBuilder\\IExpressionBuilder' => 'public function eq($a, $b); public function gt($a, $b); '
                . 'public function gte($a, $b); public function lte($a, $b); public function isNull($a); public function in($a, $b);',
            'OCP\\DB\\IResult' => 'public function fetchAssociative(); public function fetchAllAssociative(); public function fetchOne();',
            'OCP\\DB\\QueryBuilder\\IQueryBuilder' => 'public const PARAM_INT = 1; public const PARAM_INT_ARRAY = 101; public function expr(); '
                . 'public function createNamedParameter($value, $type = 2, $placeHolder = null); '
                . 'public function select(...$selects); public function selectDistinct($select = null); '
                . 'public function addSelect(...$select); public function from($from, $alias = null); '
                . 'public function innerJoin($fromAlias, $join, $alias, $condition = null); '
                . 'public function leftJoin($fromAlias, $join, $alias, $condition = null); '
                . 'public function where(...$predicates); public function andWhere(...$where); '
                . 'public function orderBy($sort, $order = null); public function setMaxResults($maxResults); '
                . 'public function executeQuery();',
            'OCP\\IDBConnection' => 'public function getQueryBuilder();',
            'OCP\\IUser' => 'public function getUID();',
            'OCP\\IUserSession' => 'public function getUser();',
        ];
        foreach ($stubs as $name => $body) {
            if (interface_exists($name)) {
                continue;
            }
            $pos = strrpos($name, '\\');
            eval('namespace ' . substr($name, 0, $pos) . '; interface ' . substr($name, $pos + 1) . ' { ' . $body . ' }');
        }
    }

    /** Journal id j = transaction id + 100 is the unique candidate of every transaction. */
    private function service(BankingService $banking): ReconciliationCandidateService {
        $expr = $this->createStub(IExpressionBuilder::class);
        foreach (['eq', 'gt', 'gte', 'lte'] as $op) {
            $expr->method($op)->willReturnCallback(static fn($a, $b): string => $a . $op . $b);
        }
        $expr->method('in')->willReturnCallback(static fn($a, $b): string => $a . 'in' . $b);
        $expr->method('isNull')->willReturnCallback(static fn($a): string => $a . ' null');

        $db = $this->createStub(IDBConnection::class);
        $db->method('getQueryBuilder')->willReturnCallback(fn(): IQueryBuilder => $this->builder($expr));

        $finance = $this->createStub(FinanceApi::class);
        $finance->method('requireBankAccount')->willReturnCallback(fn(): string => $this->accountCurrency);
        $user = $this->createStub(IUser::class);
        $user->method('getUID')->willReturn('operator');
        $session = $this->createStub(IUserSession::class);
        $session->method('getUser')->willReturn($user);
        return new ReconciliationCandidateService($finance, $db, $banking, $session);
    }

    private function builder(IExpressionBuilder $expr): IQueryBuilder {
        $state = new \stdClass();
        $state->table = '';
        $state->select = [];
        $state->distinct = false;
        $state->added = false;
        $state->where = [];
        $qb = $this->createStub(IQueryBuilder::class);
        $qb->method('expr')->willReturn($expr);
        $qb->method('createNamedParameter')->willReturnCallback(static fn($v): string => 'p:' . implode(',', (array)$v));
        $qb->method('select')->willReturnCallback(function (...$cols) use ($state, $qb) {
            $state->select = $cols;
            return $qb;
        });
        $qb->method('selectDistinct')->willReturnCallback(function (...$cols) use ($state, $qb) {
            $state->distinct = true;
            return $qb;
        });
        $qb->method('addSelect')->willReturnCallback(function (...$cols) use ($state, $qb) {
            $state->added = true;
            return $qb;
        });
        $qb->method('from')->willReturnCallback(function (string $t) use ($state, $qb) {
            $state->table = $t;
            return $qb;
        });
        foreach (['where', 'andWhere'] as $m) {
            $qb->method($m)->willReturnCallback(function ($c) use ($state, $qb) {
                $state->where[] = (string)$c;
                return $qb;
            });
        }
        foreach (['innerJoin', 'leftJoin', 'orderBy', 'setMaxResults'] as $m) {
            $qb->method($m)->willReturnSelf();
        }
        $qb->method('executeQuery')->willReturnCallback(fn(): IResult => $this->fakeResult($state));
        return $qb;
    }

    private function fakeResult(\stdClass $s): IResult {
        $row = false;
        $all = [];
        $one = false;
        foreach ($s->where as $w) {
            if (preg_match('/\Aideqp:(\d+)\z/', $w, $m) && $s->table === 'lfb_transactions') {
                $this->currentTx = (int)$m[1];
            }
        }
        $journal = $this->currentTx + self::JOURNAL_OFFSET;
        if ($s->table === 'lfb_transactions' && ($s->select[0] ?? '') === 'bank_account_id'
            && in_array('external_id', $s->select, true)) {
            $row = ['bank_account_id' => 5, 'external_id' => 'x', 'booking_date' => '2026-01-10',
                'amount_minor' => 100, 'status' => 'pending'];
        } elseif ($s->table === 'lfb_transactions' && ($s->select[0] ?? '') === 'bank_account_id') {
            $row = in_array($this->currentTx, $this->missingTransactions, true) ? false
                : ['bank_account_id' => 5, 'amount_minor' => 100, 'status' => 'pending', 'matched_journal_id' => null];
        } elseif ($s->table === 'lf_journals' && ($s->select[0] ?? '') === 'status') {
            $row = in_array($this->currentTx, $this->missingJournalsOf, true) ? false
                : ['status' => 'posted', 'reversed_journal_id' => null];
        } elseif ($s->table === 'lf_postings' && !$s->distinct) {
            $all = [['amount_minor' => 100, 'currency' => $this->postingCurrency]];
        } elseif ($s->table === 'lf_postings') {
            $this->candidatesQueried = true;
            $all = $this->emptyCandidates ? [] : ($s->added
                ? [['id' => $journal, 'effective_on' => '2026-01-10', 'memo' => 'm']]
                : [['id' => $journal]]);
        } elseif ($s->table === 'lf_journal_claims' && ($s->select[0] ?? '') === 'id'
            && $this->claimAppearsAfterCandidates && $this->candidatesQueried) {
            $one = 9;
        }
        $r = $this->createStub(IResult::class);
        $r->method('fetchAssociative')->willReturn($row);
        $r->method('fetchAllAssociative')->willReturn($all);
        $r->method('fetchOne')->willReturn($one);
        return $r;
    }

    private function pairs(): array {
        return [
            ['transactionId' => 3, 'journalId' => 103],
            ['transactionId' => 1, 'journalId' => 101],
            ['transactionId' => 2, 'journalId' => 102],
        ];
    }

    public function testEveryValidPairIsMatchedInAscendingOrder(): void {
        $banking = $this->createMock(BankingService::class);
        $banking->expects($this->exactly(3))->method('match')->willReturn([]);
        $out = $this->service($banking)->confirmBatch(1, $this->pairs());
        $this->assertSame([1, 2, 3], array_column($out['results'], 'transactionId'));
        $this->assertSame(['matched', 'matched', 'matched'], array_column($out['results'], 'outcome'));
        $this->assertSame(['requested' => 3, 'matched' => 3, 'alreadyMatched' => 0, 'failed' => 0, 'unverified' => 0],
            $out['summary']);
    }

    public function testUnexpectedFailureStopsTheBatchAndLaterPairsAreNeverRun(): void {
        $calls = [];
        $banking = $this->createStub(BankingService::class);
        $banking->method('match')->willReturnCallback(function (int $space, int $tx) use (&$calls): array {
            $calls[] = $tx;
            if ($tx === 2) {
                throw new \RuntimeException('commit failed');
            }
            return [];
        });
        $out = $this->service($banking)->confirmBatch(1, $this->pairs());
        $this->assertSame([1, 2, 3], array_column($out['results'], 'transactionId'));
        $this->assertSame(['matched', 'unknown_commit', 'not_attempted'], array_column($out['results'], 'outcome'));
        $this->assertSame(['requested' => 3, 'matched' => 1, 'alreadyMatched' => 0, 'failed' => 0, 'unverified' => 2],
            $out['summary']);
        $this->assertSame([1, 2], $calls, 'the third pair must never reach match()');
    }

    public function testPostingCurrencyDifferingFromAccountCurrencyIsWrongCurrencyAndNeverMatched(): void {
        $this->accountCurrency = 'BRL';
        $this->postingCurrency = 'USD';
        $banking = $this->createMock(BankingService::class);
        $banking->expects($this->never())->method('match');
        $out = $this->service($banking)->confirmBatch(1, $this->pairs());
        $this->assertSame(['wrong_currency', 'wrong_currency', 'wrong_currency'], array_column($out['results'], 'outcome'));
        $this->assertSame(['requested' => 3, 'matched' => 0, 'alreadyMatched' => 0, 'failed' => 3, 'unverified' => 0],
            $out['summary']);
    }

    public function testPermissionDeniedFromMatchIsDeniedAndLaterPairsStillComplete(): void {
        $calls = [];
        $banking = $this->createStub(BankingService::class);
        $banking->method('match')->willReturnCallback(function (int $space, int $tx) use (&$calls): array {
            $calls[] = $tx;
            if ($tx === 2) {
                throw new \DomainException('permission_denied');
            }
            return [];
        });
        $out = $this->service($banking)->confirmBatch(1, $this->pairs());
        $this->assertSame(['matched', 'denied', 'matched'], array_column($out['results'], 'outcome'));
        $this->assertSame(['requested' => 3, 'matched' => 2, 'alreadyMatched' => 0, 'failed' => 1, 'unverified' => 0],
            $out['summary']);
        $this->assertSame([1, 2, 3], $calls);
    }

    public function testClaimLandingAfterEmptyCandidateLookupIsCompetingClaim(): void {
        $this->emptyCandidates = true;
        $this->claimAppearsAfterCandidates = true;
        $banking = $this->createMock(BankingService::class);
        $banking->expects($this->never())->method('match');
        $out = $this->service($banking)->confirmBatch(1, $this->pairs());
        $this->assertSame(['competing_claim', 'competing_claim', 'competing_claim'], array_column($out['results'], 'outcome'));
    }

    public function testEmptyCandidateLookupWithoutAClaimStaysNoCandidate(): void {
        $this->emptyCandidates = true;
        $banking = $this->createMock(BankingService::class);
        $banking->expects($this->never())->method('match');
        $out = $this->service($banking)->confirmBatch(1, $this->pairs());
        $this->assertSame(['no_candidate', 'no_candidate', 'no_candidate'], array_column($out['results'], 'outcome'));
    }

    public function testMissingTransactionOrJournalIsForeignWorkspaceAndOthersComplete(): void {
        $this->missingTransactions = [1];
        $this->missingJournalsOf = [2];
        $banking = $this->createMock(BankingService::class);
        $banking->expects($this->once())->method('match')->with(1, 3, 103)->willReturn([]);
        $out = $this->service($banking)->confirmBatch(1, $this->pairs());
        $this->assertSame(['foreign_workspace', 'foreign_workspace', 'matched'], array_column($out['results'], 'outcome'));
        $this->assertSame(['requested' => 3, 'matched' => 1, 'alreadyMatched' => 0, 'failed' => 2, 'unverified' => 0],
            $out['summary']);
    }
}
