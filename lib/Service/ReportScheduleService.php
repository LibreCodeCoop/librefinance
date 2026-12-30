<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DomainException;
use OCA\LibreFinance\Domain\Reports\AuditInconsistenciesService;
use OCA\LibreFinance\Domain\Reports\ReportCsv;
use OCA\LibreFinance\Domain\Reports\ReportPeriod;
use OCA\LibreFinance\Domain\Reports\SavedReportService;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use OCP\Mail\IMailer;
use Psr\Log\LoggerInterface;

/**
 * Saved reports delivered every week or month: a CSV file in the Nextcloud Files of the
 * person who scheduled it, or an e-mail with a link to workspace members. Every delivery
 * runs with the rights of the person who receives it, at that moment.
 */
final class ReportScheduleService {
    private const MODULE = 'librefinance_reports';
    private const CHANNELS = ['files', 'email'];
    private const FOLDER = 'LibreFinance/Reports';
    private const MAX_RECIPIENTS = 50;
    private const MAX_SCHEDULES = 50;
    private const MAX_ATTEMPTS = 3;
    /** Schedules per background run; the rest waits for the next run. */
    public const BATCH = 50;

    public function __construct(private FinanceApi $finance, private BusinessClock $clock, private IDBConnection $db,
        private IUserSession $session, private IUserManager $users, private IRootFolder $files, private IMailer $mailer,
        private IURLGenerator $urls, private IFactory $l10nFactory, private LoggerInterface $logger) {}

    /** @return array{timeZone:string,schedules:list<array<string,mixed>>} */
    public function list(int $spaceId): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'reports.manage');
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfr_schedules')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'ASC');
        return ['timeZone' => $this->clock->timeZone($spaceId)->getName(),
            'schedules' => array_map($this->present(...), $q->executeQuery()->fetchAllAssociative())];
    }

    /**
     * @param array<mixed> $recipients Members who receive the e-mail; ignored for files
     * @return array<string,mixed>
     */
    public function create(int $spaceId, int $reportId, string $frequency, string $channel, array $recipients): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'reports.manage');
        $this->report($spaceId, $reportId);
        if (!in_array($channel, self::CHANNELS, true)) {
            throw new DomainException('invalid_report_channel');
        }
        $uid = $this->session->getUser()?->getUID() ?? throw new DomainException('authentication_required');
        // A file goes only to the Files of who asks for it, never into another person's.
        $recipients = $channel === 'files' ? [$uid] : array_values(array_unique($recipients, SORT_REGULAR));
        if ($recipients === [] || count($recipients) > self::MAX_RECIPIENTS) {
            throw new DomainException('invalid_report_recipients');
        }
        foreach ($recipients as $recipient) {
            // One answer for an unknown account and for a person outside the workspace.
            if (!is_string($recipient) || $this->denied($recipient, $spaceId, 'reports.read') !== null) {
                throw new DomainException('invalid_report_recipients');
            }
        }
        if (count($this->list($spaceId)['schedules']) >= self::MAX_SCHEDULES) {
            throw new DomainException('too_many_report_schedules');
        }
        $row = ['space_id' => $spaceId, 'report_id' => $reportId, 'frequency' => $frequency, 'channel' => $channel,
            'recipients' => json_encode($recipients, JSON_THROW_ON_ERROR),
            'next_on' => ReportPeriod::nextDue($frequency, $this->clock->today($spaceId)),
            'created_by' => $uid, 'created_at' => time()];
        $q = $this->db->getQueryBuilder();
        $q->insert('lfr_schedules')->values(array_map(static fn(string|int $v) => $q->createNamedParameter($v), $row))
            ->executeStatement();
        return $this->present(['id' => $q->getLastInsertId(), 'stopped_reason' => null] + $row);
    }

    /** @return array{id:int,deleted:bool} */
    public function delete(int $spaceId, int $scheduleId): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'reports.manage');
        $q = $this->db->getQueryBuilder();
        $q->delete('lfr_schedules')
            ->where($q->expr()->eq('id', $q->createNamedParameter($scheduleId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        if ($q->executeStatement() !== 1) {
            throw new DomainException('report_schedule_not_found');
        }
        $q = $this->db->getQueryBuilder();
        $q->delete('lfr_deliveries')
            ->where($q->expr()->eq('schedule_id', $q->createNamedParameter($scheduleId, IQueryBuilder::PARAM_INT)))
            ->executeStatement();
        return ['id' => $scheduleId, 'deleted' => true];
    }

    /** Background entry point. Returns how many schedules were due. */
    public function runDue(int $limit = self::BATCH): int {
        $q = $this->db->getQueryBuilder();
        // A day may already have begun in the easternmost time zone; each workspace is checked below.
        $q->select('*')->from('lfr_schedules')
            ->where($q->expr()->isNull('stopped_reason'))
            ->andWhere($q->expr()->lte('next_on', $q->createNamedParameter(gmdate('Y-m-d', $this->clock->timestamp() + 14 * 3600))))
            ->orderBy('next_on', 'ASC')->addOrderBy('id', 'ASC')->setMaxResults($limit);
        $due = 0;
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            try {
                $due += $this->runOne($row) ? 1 : 0;
            } catch (\Throwable $e) {
                $this->logger->error('LibreFinance scheduled report failed', ['exception' => $e, 'schedule' => (int)$row['id']]);
            }
        }
        return $due;
    }

    /** @param array<string,mixed> $row */
    private function runOne(array $row): bool {
        [$id, $spaceId] = [(int)$row['id'], (int)$row['space_id']];
        $today = $this->clock->today($spaceId);
        if (strcmp((string)$row['next_on'], $today) > 0) {
            return false;
        }
        // Who scheduled it must still manage reports here; otherwise nothing is sent to anyone.
        $reason = $this->denied((string)$row['created_by'], $spaceId, 'reports.manage');
        try {
            $report = $reason === null ? $this->report($spaceId, (int)$row['report_id']) : [];
        } catch (DomainException $e) {
            $reason = $e->getMessage();
        }
        if ($reason !== null) {
            $this->update('lfr_schedules', $id, ['stopped_reason' => $reason]);
            return true;
        }
        // A late run delivers only the last complete period, never the older ones.
        $period = ReportPeriod::completed((string)$row['frequency'], $today);
        $again = false;
        foreach (json_decode((string)$row['recipients'], true) as $uid) {
            $again = $this->deliver($row, $report, $period, (string)$uid) || $again;
        }
        if (!$again) {
            $this->update('lfr_schedules', $id, ['next_on' => ReportPeriod::nextDue((string)$row['frequency'], $today)]);
        }
        return true;
    }

    /**
     * @param array<string,mixed> $row
     * @param array<string,mixed> $report
     * @param array{from:string,through:string} $period
     * @return bool Whether another attempt is safe and still worth it
     */
    private function deliver(array $row, array $report, array $period, string $uid): bool {
        $spaceId = (int)$row['space_id'];
        $claim = $this->claim((int)$row['id'], $period, $uid);
        if ($claim === null) {
            return false;
        }
        $error = $this->denied($uid, $spaceId, 'reports.read');
        if ($error !== null) {
            $this->finish($claim['id'], 'skipped', $error);
            return false;
        }
        $user = $this->users->get($uid);
        $files = $row['channel'] === 'files';
        try {
            $this->as($user, fn() => $files
                ? $this->save($user, $spaceId, (int)$row['id'], $report, $period)
                : $this->mail($user, $spaceId, $report, $period));
        } catch (\Throwable $e) {
            $this->logger->warning('LibreFinance scheduled report was not delivered', ['exception' => $e, 'schedule' => (int)$row['id']]);
            $this->finish($claim['id'], 'failed', $e instanceof DomainException ? $e->getMessage()
                : ($files ? 'report_file_not_saved' : 'report_mail_not_sent'));
            // A file can be written again. A mail server may have accepted a message before
            // failing, so an e-mail is never tried twice.
            return $files && $claim['attempts'] < self::MAX_ATTEMPTS;
        }
        $this->finish($claim['id'], 'sent', null);
        return false;
    }

    /**
     * Reserves this period for this person before anything is sent. Null when it was already handled.
     *
     * @param array{from:string,through:string} $period
     * @return ?array{id:int,attempts:int}
     */
    private function claim(int $scheduleId, array $period, string $uid): ?array {
        $q = $this->db->getQueryBuilder();
        try {
            $q->insert('lfr_deliveries')->values([
                'schedule_id' => $q->createNamedParameter($scheduleId, IQueryBuilder::PARAM_INT),
                'uid' => $q->createNamedParameter($uid),
                'from_on' => $q->createNamedParameter($period['from']),
                'through_on' => $q->createNamedParameter($period['through']),
                'status' => $q->createNamedParameter('sending'),
                'attempts' => $q->createNamedParameter(1, IQueryBuilder::PARAM_INT),
                'updated_at' => $q->createNamedParameter($this->clock->timestamp(), IQueryBuilder::PARAM_INT),
            ])->executeStatement();
            return ['id' => $q->getLastInsertId(), 'attempts' => 1];
        } catch (DbException $e) {
            if ($e->getReason() !== DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw $e;
            }
        }
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'status', 'attempts', 'error')->from('lfr_deliveries')
            ->where($q->expr()->eq('schedule_id', $q->createNamedParameter($scheduleId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('uid', $q->createNamedParameter($uid)))
            ->andWhere($q->expr()->eq('through_on', $q->createNamedParameter($period['through'])));
        $row = $q->executeQuery()->fetchAssociative();
        $attempts = (int)($row['attempts'] ?? 0);
        if ($row === false || $row['status'] !== 'failed' || $row['error'] !== 'report_file_not_saved'
            || $attempts >= self::MAX_ATTEMPTS) {
            return null;
        }
        $q = $this->db->getQueryBuilder();
        $q->update('lfr_deliveries')
            ->set('status', $q->createNamedParameter('sending'))
            ->set('attempts', $q->createNamedParameter($attempts + 1, IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('id', $q->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('status', $q->createNamedParameter('failed')))
            ->andWhere($q->expr()->eq('attempts', $q->createNamedParameter($attempts, IQueryBuilder::PARAM_INT)));
        return $q->executeStatement() === 1 ? ['id' => (int)$row['id'], 'attempts' => $attempts + 1] : null;
    }

    private function finish(int $deliveryId, string $status, ?string $error): void {
        $this->update('lfr_deliveries', $deliveryId, ['status' => $status,
            'error' => $error === null ? null : substr($error, 0, 64), 'updated_at' => $this->clock->timestamp()]);
    }

    /** @param array<string,string|int|null> $values */
    private function update(string $table, int $id, array $values): void {
        $q = $this->db->getQueryBuilder();
        $q->update($table)->where($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
        foreach ($values as $column => $value) {
            $q->set($column, $q->createNamedParameter($value, $value === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR));
        }
        $q->executeStatement();
    }

    /** @return array<string,mixed> */
    private function report(int $spaceId, int $reportId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfr_saved_reports')
            ->where($q->expr()->eq('id', $q->createNamedParameter($reportId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('active', $q->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)));
        $row = $q->executeQuery()->fetchAssociative();
        return $row === false ? throw new DomainException('saved_report_not_found') : SavedReportService::cast($row);
    }

    /** Why a person cannot read or manage this workspace's reports now; null when they can. */
    private function denied(string $uid, int $spaceId, string $capability): ?string {
        $user = $this->users->get($uid);
        if ($user === null || !$user->isEnabled()) {
            return 'user_unavailable';
        }
        try {
            $this->as($user, fn() => $this->finance->requireModuleCapability($spaceId, self::MODULE, $capability));
            return null;
        } catch (DomainException $e) {
            return $e->getMessage();
        }
    }

    private function as(IUser $user, callable $work): void {
        $previous = $this->session->getUser();
        try {
            $this->session->setVolatileActiveUser($user);
            $work();
        } finally {
            $this->session->setVolatileActiveUser($previous);
        }
    }

    /**
     * @param array<string,mixed> $report
     * @param array{from:string,through:string} $period
     */
    private function save(IUser $user, int $spaceId, int $scheduleId, array $report, array $period): void {
        $l = $this->l10n($user);
        $content = ReportCsv::build([...$this->heading($l, $spaceId, $report, $period), [], ...$this->rows($l, $spaceId, $report, $period)]);
        $folder = $this->files->getUserFolder($user->getUID());
        foreach (explode('/', self::FOLDER) as $name) {
            $folder = $folder->nodeExists($name) ? $folder->get($name) : $folder->newFolder($name);
            if (!$folder instanceof Folder) {
                throw new DomainException('report_file_not_saved');
            }
        }
        $name = trim(mb_substr((string)preg_replace('~[\\\\/:*?"<>|\x00-\x1f]+~', '-', $report['name']), 0, 100), ' .');
        // The same name for the same schedule and period: a new attempt replaces its own file.
        $file = $name . ' ' . $period['from'] . ' ' . $period['through'] . ' (' . $scheduleId . ').csv';
        $folder->nodeExists($file) ? $folder->get($file)->putContent($content) : $folder->newFile($file, $content);
    }

    /**
     * @param array<string,mixed> $report
     * @param array{from:string,through:string} $period
     */
    private function mail(IUser $user, int $spaceId, array $report, array $period): void {
        $address = $user->getEMailAddress();
        if ($address === null || $address === '') {
            throw new DomainException('recipient_without_email');
        }
        $l = $this->l10n($user);
        $title = $l->t('Report ready: %s', [$report['name']]);
        $template = $this->mailer->createEMailTemplate('librefinance.ScheduledReport');
        $template->setSubject($title);
        $template->addHeader();
        $template->addHeading($title);
        foreach (array_slice($this->heading($l, $spaceId, $report, $period), 1) as [$label, $value]) {
            $template->addBodyListItem((string)$value, (string)$label);
        }
        $template->addBodyText($l->t('This message has no amounts. The link opens the report only for people with access to the workspace.'));
        $template->addBodyButton($l->t('Open report'), $this->urls->linkToRouteAbsolute('librefinance.page.index', [
            'view' => 'reports', 'spaceId' => $spaceId, 'report' => $report['id'], ...$period]));
        $template->addFooter();
        $message = $this->mailer->createMessage();
        $message->setTo([$address => $user->getDisplayName()]);
        $message->useTemplate($template);
        if ($this->mailer->send($message) !== []) {
            throw new DomainException('report_mail_not_sent');
        }
    }

    /**
     * @param array<string,mixed> $report
     * @param array{from:string,through:string} $period
     * @return list<array{string,string}>
     */
    private function heading(IL10N $l, int $spaceId, array $report, array $period): array {
        $q = $this->db->getQueryBuilder();
        $q->select('name')->from('lf_spaces')
            ->where($q->expr()->eq('id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        return [
            [$l->t('Report'), $report['name']],
            [$l->t('Workspace'), (string)$q->executeQuery()->fetchOne()],
            [$l->t('Period'), $report['kind'] === 'trial_balance'
                ? $l->t('Balances on %s', [$period['through']]) : $l->t('%1$s to %2$s', [$period['from'], $period['through']])],
            [$l->t('Time zone'), $this->clock->timeZone($spaceId)->getName()],
        ];
    }

    /**
     * @param array<string,mixed> $report
     * @param array{from:string,through:string} $period
     * @return list<list<string|int|null>>
     */
    private function rows(IL10N $l, int $spaceId, array $report, array $period): array {
        // The currency column has the exact scale: an amount without one is left empty, never guessed.
        $line = static fn(string $label, int $minor, array $data): array =>
            [$label, AuditInconsistenciesService::decimal($minor, $data['currencyPrecision']), $data['currency']];
        $title = [$l->t('Item'), $l->t('Amount'), $l->t('Currency')];
        if ($report['kind'] === 'profit_loss') {
            $data = $this->finance->profitLoss($spaceId, self::MODULE, $period['from'], $period['through']);
            return [$title, $line($l->t('Income'), $data['revenueMinor'], $data), $line($l->t('Expenses'), $data['expenseMinor'], $data),
                $line($l->t('Result'), $data['resultMinor'], $data)];
        }
        if ($report['kind'] === 'cash_flow') {
            $data = $this->finance->cashFlow($spaceId, self::MODULE, $period['from'], $period['through']);
            return [$title, $line($l->t('Opening balance'), $data['openingMinor'], $data),
                ...array_map(static fn(array $m): array => $line($m['month'], $m['netMinor'], $data), $data['months']),
                $line($l->t('Closing balance'), $data['closingMinor'], $data)];
        }
        $labels = ['code' => $l->t('Accounting code'), 'name' => $l->t('Account name'), 'class' => $l->t('Account nature'),
            'balanceMinor' => $l->t('Ledger balance')];
        $classes = ['asset' => $l->t('Asset'), 'liability' => $l->t('Liability'), 'equity' => $l->t('Equity'),
            'revenue' => $l->t('Revenue'), 'expense' => $l->t('Expense')];
        $rows = [[...array_map(static fn(string $c): string => $labels[$c], $report['columns']), $l->t('Currency')]];
        $after = 0;
        do {
            $data = $this->finance->trialBalance($spaceId, self::MODULE, $period['through'], $after, $report['accountClass'] ?: null);
            foreach ($data['accounts'] as $account) {
                $rows[] = [...array_map(static fn(string $c): ?string => match ($c) {
                    'class' => $classes[$account['class']] ?? $account['class'],
                    'balanceMinor' => AuditInconsistenciesService::decimal($account['balanceMinor'], $account['balanceCurrencyPrecision']),
                    default => (string)$account[$c],
                }, $report['columns']), $account['balanceCurrency']];
            }
            $after = $data['nextAfterId'];
        } while ($after !== null);
        return $rows;
    }

    private function l10n(IUser $user): IL10N {
        return $this->l10nFactory->get('librefinance', $this->l10nFactory->getUserLanguage($user));
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function present(array $row): array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfr_deliveries')
            ->where($q->expr()->eq('schedule_id', $q->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT)))
            ->orderBy('through_on', 'ASC');
        $last = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $delivery) {
            $last[(string)$delivery['uid']] = ['from' => (string)$delivery['from_on'], 'through' => (string)$delivery['through_on'],
                'status' => (string)$delivery['status'], 'error' => $delivery['error'], 'updatedAt' => (int)$delivery['updated_at']];
        }
        return ['id' => (int)$row['id'], 'reportId' => (int)$row['report_id'], 'frequency' => (string)$row['frequency'],
            'channel' => (string)$row['channel'], 'nextOn' => (string)$row['next_on'], 'stoppedReason' => $row['stopped_reason'],
            'recipients' => array_map(fn(string $uid): array => ['uid' => $uid,
                'displayName' => $this->users->getDisplayName($uid) ?? $uid, 'last' => $last[$uid] ?? null],
                json_decode((string)$row['recipients'], true))];
    }
}
