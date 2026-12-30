<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DomainException;
use OCA\LibreFinance\AppInfo\Application;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;

/**
 * What backup tools reported about this instance. LibreFinance makes no backup
 * and cannot check one: it only keeps who reported what and when, so nothing
 * here ever says that the data is protected.
 */
class BackupReportService {
    public const BACKUP = 'backup';
    public const RESTORE_TEST = 'restore-test';
    public const KINDS = [self::BACKUP, self::RESTORE_TEST];
    public const SUCCESS = 'success';
    public const PARTIAL = 'partial';
    public const FAILED = 'failed';
    public const RESULTS = [self::SUCCESS, self::PARTIAL, self::FAILED];
    /** Days after which a report is old: a week for a backup, half a year for a restore test. */
    public const MAX_AGE_DAYS = [self::BACKUP => 7, self::RESTORE_TEST => 180];
    private const PAID_SERVICES_KEY = 'paid_services_hidden';

    public function __construct(private IAppConfig $config, private ITimeFactory $time) {}

    /**
     * Keep the newest report of a kind, and the newest successful one.
     *
     * @return array{at:int,result:string,tool:string}
     */
    public function report(string $kind, string $result, string $tool, ?int $at = null): array {
        $now = $this->time->getTime();
        $report = self::validate($kind, $result, $tool, $at ?? $now, $now);
        $current = $this->stored($kind);
        if ($current['last'] !== null && $report['at'] < $current['last']['at']) {
            throw new DomainException('backup_report_outdated');
        }
        $this->config->setValueArray(Application::APP_ID, self::key($kind), array_filter(
            ['last' => $report, 'success' => $result === self::SUCCESS ? $report : $current['success']]));
        return $report;
    }

    /**
     * @return array{kinds:list<array{kind:string,state:string,at:?int,tool:?string,lastSuccessAt:?int,maxAgeDays:int}>,paidServices:bool}
     */
    public function status(): array {
        $now = $this->time->getTime();
        $kinds = [];
        foreach (self::KINDS as $kind) {
            $stored = $this->stored($kind);
            $kinds[] = ['kind' => $kind, 'state' => self::state($kind, $stored['last'], $now),
                'at' => $stored['last']['at'] ?? null, 'tool' => $stored['last']['tool'] ?? null,
                'lastSuccessAt' => $stored['success']['at'] ?? null, 'maxAgeDays' => self::MAX_AGE_DAYS[$kind]];
        }
        return ['kinds' => $kinds, 'paidServices' => $this->paidServices()];
    }

    /** Whether links to paid services may be shown in LibreFinance. */
    public function paidServices(): bool {
        return !$this->config->getValueBool(Application::APP_ID, self::PAID_SERVICES_KEY);
    }

    public function showPaidServices(bool $visible): void {
        $this->config->setValueBool(Application::APP_ID, self::PAID_SERVICES_KEY, !$visible);
    }

    /**
     * missing, failed, partial, old or reported (successful and recent).
     *
     * @param array{at:int,result:string,tool:string}|null $last
     */
    public static function state(string $kind, ?array $last, int $now): string {
        if ($last === null) {
            return 'missing';
        }
        if ($last['result'] !== self::SUCCESS) {
            return $last['result'];
        }
        return $now - $last['at'] > self::MAX_AGE_DAYS[$kind] * 86400 ? 'old' : 'reported';
    }

    /**
     * The tool is a plain name and version: slashes, @ and colons are refused, so
     * a path, an address or a credential cannot be stored by mistake.
     *
     * @return array{at:int,result:string,tool:string}
     */
    public static function validate(string $kind, string $result, string $tool, int $at, int $now): array {
        if (!in_array($kind, self::KINDS, true)) {
            throw new DomainException('invalid_backup_report_kind');
        }
        if (!in_array($result, self::RESULTS, true)) {
            throw new DomainException('invalid_backup_report_result');
        }
        $tool = trim($tool);
        if (preg_match('/^[\p{L}\p{N}][\p{L}\p{N} ._+()-]{0,59}$/Du', $tool) !== 1) {
            throw new DomainException('invalid_backup_report_tool');
        }
        // A few minutes of clock difference between machines are normal.
        if ($at < 946684800 || $at > $now + 300) {
            throw new DomainException('invalid_backup_report_time');
        }
        return ['at' => $at, 'result' => $result, 'tool' => $tool];
    }

    private static function key(string $kind): string {
        return 'backup_report_' . str_replace('-', '_', $kind);
    }

    /** @return array{last:?array{at:int,result:string,tool:string},success:?array{at:int,result:string,tool:string}} */
    private function stored(string $kind): array {
        $value = $this->config->getValueArray(Application::APP_ID, self::key($kind));
        $read = static function (mixed $report) use ($kind): ?array {
            try {
                return is_array($report) ? self::validate($kind, (string)($report['result'] ?? ''),
                    (string)($report['tool'] ?? ''), (int)($report['at'] ?? 0), PHP_INT_MAX - 300) : null;
            } catch (DomainException) {
                return null;
            }
        };
        return ['last' => $read($value['last'] ?? null), 'success' => $read($value['success'] ?? null)];
    }
}
