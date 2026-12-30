<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DomainException;
use OCA\LibreFinance\AppInfo\Application;
use OCA\LibreFinance\Domain\Currency\CurrencyMetadata;
use OCA\LibreFinance\Domain\Obligations\RecurrenceRule;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use Sabre\VObject\Component\VCalendar;

/**
 * Financial dates of a workspace as calendar events: due dates of open
 * receivables and payables, of draft documents and of approved recurrences
 * not generated yet. Read-only: events are computed from the books on every
 * read, so they always match them, and nothing a calendar does changes the
 * books. Each person chooses which workspaces appear in their calendars.
 */
class CalendarFeedService {
    private const OBLIGATIONS = 'librefinance_obligations';
    private const INVOICING = 'librefinance_invoicing';
    private const CONFIG_KEY = 'calendar_spaces';
    /** Past due dates still shown, so overdue items stay visible for a while. */
    public const PAST_DAYS = 180;
    public const MAX_EVENTS = 3000;
    /** Hour of the day of an alarm on an all-day event. */
    private const ALARM_HOUR = 9;

    public function __construct(
        private FinanceApi $finance,
        private AccessService $access,
        private IDBConnection $db,
        private BusinessClock $clock,
        private IConfig $config,
        private IFactory $l10nFactory,
        private IURLGenerator $urls,
        private DueReminderSettings $reminders,
    ) {}

    /**
     * Workspaces the current person can read, with whether their calendar is on.
     *
     * @return list<array{spaceId:int,name:string,enabled:bool,calendarUri:string,davUrl:string}>
     */
    public function feeds(): array {
        $uid = $this->access->uid();
        $enabled = $this->enabledIds($uid);
        $out = [];
        foreach ($this->access->accessibleSpaces() as $space) {
            $id = (int)$space['id'];
            $out[] = ['spaceId' => $id, 'name' => (string)$space['name'], 'enabled' => in_array($id, $enabled, true),
                'calendarUri' => self::calendarUri($id), 'davUrl' => $this->davUrl($uid, $id)];
        }
        return $out;
    }

    /** @return array{spaceId:int,enabled:bool,calendarUri:string,davUrl:string} */
    public function setEnabled(int $spaceId, bool $enabled): array {
        $uid = $this->access->uid();
        $this->finance->requireModuleCapability($spaceId, self::OBLIGATIONS, 'obligations.read');
        $ids = array_values(array_diff($this->enabledIds($uid), [$spaceId]));
        if ($enabled) {
            $ids[] = $spaceId;
            sort($ids);
        }
        $this->config->setUserValue($uid, Application::APP_ID, self::CONFIG_KEY, json_encode($ids, JSON_THROW_ON_ERROR));
        return ['spaceId' => $spaceId, 'enabled' => $enabled, 'calendarUri' => self::calendarUri($spaceId),
            'davUrl' => $this->davUrl($uid, $spaceId)];
    }

    /**
     * Enabled workspaces of $uid that the current session can still read.
     *
     * @return list<array{id:int,name:string,color:string}>
     */
    public function enabledSpaces(string $uid): array {
        $enabled = $this->enabledIds($uid);
        if ($enabled === []) {
            return [];
        }
        $out = [];
        foreach ($this->access->accessibleSpaces() as $space) {
            if (in_array((int)$space['id'], $enabled, true)) {
                $out[] = ['id' => (int)$space['id'], 'name' => (string)$space['name'],
                    'color' => (string)($space['accent_color'] ?? '') !== '' ? (string)$space['accent_color'] : '#64748B'];
            }
        }
        return $out;
    }

    /** CalDAV address of the workspace calendar in the person's own calendar home. */
    private function davUrl(string $uid, int $spaceId): string {
        return $this->urls->getAbsoluteURL('/remote.php/dav/calendars/' . rawurlencode($uid)
            . '/app-generated--' . Application::APP_ID . '--' . self::calendarUri($spaceId) . '/');
    }

    public static function calendarUri(int $spaceId): string {
        return 'space-' . $spaceId;
    }

    public static function spaceIdOf(string $calendarUri): ?int {
        return preg_match('/^space-([1-9][0-9]{0,9})$/D', $calendarUri, $m) ? (int)$m[1] : null;
    }

    /**
     * The events of one workspace, newest window only, as stable records.
     *
     * @return list<array{uid:string,name:string,date:string,summary:string,description:string,status:string,category:string,url:string,alarms:list<string>}>
     */
    public function events(int $spaceId, ?IL10N $l = null): array {
        $this->finance->requireModuleCapability($spaceId, self::OBLIGATIONS, 'obligations.read');
        $l ??= $this->l10nFactory->get(Application::APP_ID);
        $documents = true;
        try {
            $this->finance->requireModuleCapability($spaceId, self::INVOICING, 'invoice.read');
        } catch (DomainException $e) {
            if (!in_array($e->getMessage(), ['module_disabled', 'module_not_found', 'permission_denied'], true)) {
                throw $e;
            }
            $documents = false;
        }
        $today = $this->clock->today($spaceId);
        $from = RecurrenceRule::minusDays($today, self::PAST_DAYS);
        $through = RecurrenceRule::horizon($today);
        $url = $this->urls->linkToRouteAbsolute('librefinance.page.index');
        $rows = $this->titles($spaceId, $from, $through);
        $rows = array_merge($rows, $this->scheduledTitles($spaceId, $from, $through));
        if ($documents) {
            $rows = array_merge($rows, $this->drafts($spaceId, $from, $through),
                $this->scheduledDocuments($spaceId, $from, $through));
        }
        usort($rows, static fn(array $a, array $b): int => [$a['date'], $a['key']] <=> [$b['date'], $b['key']]);
        if (count($rows) > self::MAX_EVENTS) {
            // Over the cap, upcoming dates win over old overdue ones.
            $upcoming = array_values(array_filter($rows, static fn(array $r): bool => $r['date'] >= $today));
            $past = array_values(array_filter($rows, static fn(array $r): bool => $r['date'] < $today));
            $keepPast = max(0, self::MAX_EVENTS - count($upcoming));
            $rows = array_merge($keepPast > 0 ? array_slice($past, -$keepPast) : [], array_slice($upcoming, 0, self::MAX_EVENTS));
        }
        $choice = $this->reminders->of($this->access->uid(), $spaceId);
        $alarmKinds = $choice['calendarAlarms'] ? DueReminderSettings::kindList($choice['kinds']) : [];
        $events = [];
        foreach ($rows as $r) {
            $direction = $r['direction'] === 'payable' ? $l->t('To pay') : $l->t('To receive');
            $amount = self::money((int)$r['amount'], (string)$r['currency']);
            $label = trim((string)$r['label']) !== '' ? (string)$r['label'] : (string)$r['reference'];
            $state = match ($r['source']) {
                'draft' => $l->t('draft'),
                'scheduled' => $l->t('scheduled'),
                default => '',
            };
            $summary = sprintf('%s: %s · %s', $direction, $label, $amount) . ($state !== '' ? ' (' . $state . ')' : '');
            $lines = array_filter([
                $r['contact'] !== '' ? $l->t('Contact: %s', [$r['contact']]) : '',
                $l->t('Reference: %s', [$r['reference']]),
                $l->t('Amount: %s', [$amount]),
                $r['source'] === 'scheduled' ? $l->t('Approved recurrence; the entry is created on %s.', [$r['generateOn']]) : '',
                $r['source'] === 'draft' ? $l->t('Draft document, not issued yet.') : '',
                $r['date'] < $today ? $l->t('Overdue.') : '',
            ]);
            $events[] = [
                'uid' => sprintf('librefinance-%d-%s@%s', $spaceId, $r['key'], 'librefinance'),
                'name' => sprintf('librefinance-%d-%s.ics', $spaceId, $r['key']),
                'date' => (string)$r['date'], 'summary' => mb_substr($summary, 0, 250),
                'description' => implode("\n", $lines), 'status' => $r['source'] === 'title' ? 'CONFIRMED' : 'TENTATIVE',
                'category' => $direction, 'url' => $url,
                // Drafts and entries not created yet never remind anyone.
                'alarms' => $r['source'] === 'title' && in_array($r['direction'], $alarmKinds, true)
                    ? self::alarmTriggers($choice['daysBefore']) : [],
            ];
        }
        return $events;
    }

    /**
     * Alarm times relative to the start of the day: some days before and on the day.
     *
     * @return non-empty-list<string> iCalendar durations
     */
    public static function alarmTriggers(int $daysBefore): array {
        $triggers = ['PT' . self::ALARM_HOUR . 'H'];
        if ($daysBefore > 0) {
            array_unshift($triggers, sprintf('-P%dDT%dH', $daysBefore - 1, 24 - self::ALARM_HOUR));
        }
        return $triggers;
    }

    /** @param array{uid:string,date:string,summary:string,description:string,status:string,category:string,url:string,alarms:list<string>} $event */
    public static function ics(array $event): string {
        $vcalendar = new VCalendar(['PRODID' => '-//LibreCode//LibreFinance//EN']);
        $day = new \DateTimeImmutable($event['date'] . ' 00:00:00', new \DateTimeZone('UTC'));
        $vevent = $vcalendar->add('VEVENT', [
            'UID' => $event['uid'],
            'SUMMARY' => $event['summary'],
            'DESCRIPTION' => $event['description'],
            'STATUS' => $event['status'],
            'TRANSP' => 'TRANSPARENT',
            'CATEGORIES' => ['LibreFinance', $event['category']],
            'URL' => $event['url'],
            'DTSTAMP' => new \DateTimeImmutable('2000-01-01 00:00:00', new \DateTimeZone('UTC')),
        ]);
        $vevent->add('DTSTART', $day->format('Ymd'), ['VALUE' => 'DATE']);
        $vevent->add('DTEND', $day->modify('+1 day')->format('Ymd'), ['VALUE' => 'DATE']);
        foreach ($event['alarms'] as $trigger) {
            $vevent->add('VALARM', ['ACTION' => 'DISPLAY', 'DESCRIPTION' => $event['summary'], 'TRIGGER' => $trigger]);
        }
        $data = $vcalendar->serialize();
        $vcalendar->destroy();
        return $data;
    }

    /** @return list<int> */
    private function enabledIds(string $uid): array {
        $raw = $this->config->getUserValue($uid, Application::APP_ID, self::CONFIG_KEY, '[]');
        $ids = json_decode($raw, true);
        return is_array($ids) ? array_values(array_unique(array_filter(array_map('intval', $ids),
            static fn(int $id): bool => $id > 0))) : [];
    }

    /** An amount in minor units as text, with its currency code. */
    public static function money(int $minor, string $currency): string {
        $precision = 2;
        try {
            $meta = CurrencyMetadata::readMetadata($currency);
            $precision = is_int($meta['currencyPrecision'] ?? null) ? $meta['currencyPrecision'] : 2;
        } catch (\Throwable) {
        }
        $sign = $minor < 0 ? '-' : '';
        $abs = (string)abs($minor);
        if ($precision > 0) {
            $abs = str_pad($abs, $precision + 1, '0', STR_PAD_LEFT);
            $abs = substr($abs, 0, -$precision) . ',' . substr($abs, -$precision);
        }
        return trim($currency . ' ' . $sign . $abs);
    }

    /** @return list<array<string,mixed>> */
    private function titles(int $spaceId, string $from, string $through): array {
        $q = $this->db->getQueryBuilder();
        $q->select('o.id', 'o.kind', 'o.reference', 'o.description', 'o.amount_minor', 'o.paid_minor', 'o.currency',
                'o.due_on', 'c.name')
            ->from('lfob_obligations', 'o')
            ->leftJoin('o', 'lf_contacts', 'c', 'c.id = o.contact_id AND c.space_id = o.space_id')
            ->where($q->expr()->eq('o.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('o.status', $q->createNamedParameter(['open', 'partial'], IQueryBuilder::PARAM_STR_ARRAY)))
            ->andWhere($q->expr()->gt('o.amount_minor', 'o.paid_minor'))
            ->andWhere($q->expr()->gte('o.due_on', $q->createNamedParameter($from)))
            ->andWhere($q->expr()->lte('o.due_on', $q->createNamedParameter($through)))
            ->orderBy('o.due_on', 'ASC')->addOrderBy('o.id', 'ASC')->setMaxResults(self::MAX_EVENTS);
        return array_map(static fn(array $r): array => ['source' => 'title', 'key' => 'title-' . (int)$r['id'],
            'direction' => $r['kind'] === 'payable' ? 'payable' : 'receivable', 'reference' => (string)$r['reference'],
            'label' => (string)$r['description'], 'contact' => (string)($r['name'] ?? ''),
            'amount' => (int)$r['amount_minor'] - (int)$r['paid_minor'], 'currency' => (string)$r['currency'],
            'date' => (string)$r['due_on'], 'generateOn' => ''], $q->executeQuery()->fetchAllAssociative());
    }

    /** @return list<array<string,mixed>> */
    private function drafts(int $spaceId, string $from, string $through): array {
        $q = $this->db->getQueryBuilder();
        $q->select('i.id', 'i.kind', 'i.number', 'i.total_minor', 'i.paid_minor', 'i.currency', 'i.due_on', 'c.name')
            ->from('lfi_invoices', 'i')
            ->leftJoin('i', 'lf_contacts', 'c', 'c.id = i.contact_id AND c.space_id = i.space_id')
            ->where($q->expr()->eq('i.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('i.status', $q->createNamedParameter('draft')))
            ->andWhere($q->expr()->gt('i.total_minor', 'i.paid_minor'))
            ->andWhere($q->expr()->gte('i.due_on', $q->createNamedParameter($from)))
            ->andWhere($q->expr()->lte('i.due_on', $q->createNamedParameter($through)))
            ->orderBy('i.due_on', 'ASC')->addOrderBy('i.id', 'ASC')->setMaxResults(self::MAX_EVENTS);
        return array_map(static fn(array $r): array => ['source' => 'draft', 'key' => 'draft-' . (int)$r['id'],
            'direction' => $r['kind'] === 'bill' ? 'payable' : 'receivable', 'reference' => (string)$r['number'],
            'label' => (string)$r['number'], 'contact' => (string)($r['name'] ?? ''),
            'amount' => (int)$r['total_minor'] - (int)$r['paid_minor'], 'currency' => (string)$r['currency'],
            'date' => (string)$r['due_on'], 'generateOn' => ''], $q->executeQuery()->fetchAllAssociative());
    }

    /** @return list<array<string,mixed>> */
    private function scheduledTitles(int $spaceId, string $from, string $through): array {
        $q = $this->db->getQueryBuilder();
        $q->select('o.id', 'o.template_id', 'o.template_version', 'o.occurrence_index', 'o.due_on', 'o.issued_on',
                'o.generate_on', 't.kind', 't.description', 't.amount_minor', 't.currency', 'c.name')
            ->from('lfob_rec_occurrences', 'o')
            ->innerJoin('o', 'lfob_rec_templates', 't', 't.id = o.template_id AND t.version = o.template_version')
            ->leftJoin('t', 'lf_contacts', 'c', 'c.id = t.contact_id AND c.space_id = t.space_id')
            ->where($q->expr()->eq('o.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('o.status', $q->createNamedParameter(['pending', 'blocked'], IQueryBuilder::PARAM_STR_ARRAY)))
            ->andWhere($q->expr()->eq('t.status', $q->createNamedParameter('active')))
            ->andWhere($q->expr()->eq('t.paused', $q->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->gte('o.due_on', $q->createNamedParameter($from)))
            ->andWhere($q->expr()->lte('o.due_on', $q->createNamedParameter($through)))
            ->orderBy('o.due_on', 'ASC')->addOrderBy('o.id', 'ASC')->setMaxResults(self::MAX_EVENTS);
        return array_map(static fn(array $r): array => ['source' => 'scheduled', 'key' => 'rec-title-' . (int)$r['id'],
            'direction' => $r['kind'] === 'payable' ? 'payable' : 'receivable',
            'reference' => sprintf('LF-REC-%d-V%d-%d', (int)$r['template_id'], (int)$r['template_version'], (int)$r['occurrence_index']),
            'label' => (string)$r['description'], 'contact' => (string)($r['name'] ?? ''),
            'amount' => (int)$r['amount_minor'], 'currency' => (string)$r['currency'], 'date' => (string)$r['due_on'],
            'generateOn' => (string)($r['generate_on'] ?? $r['issued_on'])], $q->executeQuery()->fetchAllAssociative());
    }

    /** @return list<array<string,mixed>> */
    private function scheduledDocuments(int $spaceId, string $from, string $through): array {
        $q = $this->db->getQueryBuilder();
        $q->select('o.id', 'o.template_id', 'o.occurrence_index', 'o.due_on', 'o.issue_on', 'o.generate_on',
                'o.expected_total_minor', 't.kind', 't.number_prefix', 't.currency', 'c.name')
            ->from('lfi_rec_occurrences', 'o')
            ->innerJoin('o', 'lfi_rec_templates', 't', 't.id = o.template_id')
            ->leftJoin('t', 'lf_contacts', 'c', 'c.id = t.contact_id AND c.space_id = t.space_id')
            ->where($q->expr()->eq('o.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('o.status', $q->createNamedParameter(['pending', 'claimed', 'blocked'], IQueryBuilder::PARAM_STR_ARRAY)))
            ->andWhere($q->expr()->eq('t.status', $q->createNamedParameter('active')))
            ->andWhere($q->expr()->gte('o.due_on', $q->createNamedParameter($from)))
            ->andWhere($q->expr()->lte('o.due_on', $q->createNamedParameter($through)))
            ->orderBy('o.due_on', 'ASC')->addOrderBy('o.id', 'ASC')->setMaxResults(self::MAX_EVENTS);
        return array_map(static function (array $r): array {
            $reference = sprintf('%s-%d-%d', (string)$r['number_prefix'], (int)$r['template_id'], (int)$r['occurrence_index']);
            return ['source' => 'scheduled', 'key' => 'rec-doc-' . (int)$r['id'],
                'direction' => $r['kind'] === 'bill' ? 'payable' : 'receivable', 'reference' => $reference,
                'label' => $reference, 'contact' => (string)($r['name'] ?? ''),
                'amount' => (int)$r['expected_total_minor'], 'currency' => (string)$r['currency'],
                'date' => (string)$r['due_on'], 'generateOn' => (string)($r['generate_on'] ?? $r['issue_on'])];
        }, $q->executeQuery()->fetchAllAssociative());
    }
}
