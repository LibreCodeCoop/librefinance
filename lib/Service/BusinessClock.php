<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use DomainException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDateTimeZone;
use OCP\IConfig;
use OCP\IDBConnection;

/**
 * The one source of "now" and of business dates in LibreFinance (docs/DATES.md).
 *
 * Instants (created_at, paid_at, sent_at...) are UTC epoch seconds from
 * Nextcloud's ITimeFactory, never time() or date(), so tests can freeze them.
 *
 * Business dates (Y-m-d: today, entry date, reversal date, due date,
 * "paid on") belong to the space's calendar, not to the server's or to the
 * user's browser: two members in different places see the same "today", and a
 * background job decides like an interactive request. A space's time zone is,
 * in order: its own setting (lf_spaces.timezone), its owner's Nextcloud time
 * zone (Personal settings, user config core/timezone), the instance default
 * (default_timezone in config.php, UTC when unset). The owner's zone is read
 * from the setting itself, never guessed from the browser offset of whoever
 * is signed in, so every member and every background job get the same day.
 */
class BusinessClock {
    public const MAX_NAME = 64;

    /** @var array<int,array{0:DateTimeZone,1:string}> */
    private array $spaceZones = [];

    public function __construct(
        private ITimeFactory $time,
        private IDateTimeZone $dateTimeZone,
        private IDBConnection $db,
        private IConfig $config,
    ) {
    }

    /** Current instant, UTC epoch seconds. */
    public function timestamp(): int {
        return $this->time->getTime();
    }

    /** Current instant as an immutable UTC date-time. */
    public function now(): DateTimeImmutable {
        return (new DateTimeImmutable('@' . $this->time->getTime()))->setTimezone(new DateTimeZone('UTC'));
    }

    /** The calendar a space's business dates are counted in. */
    public function timeZone(int $spaceId): DateTimeZone {
        return $this->resolve($spaceId)[0];
    }

    /** Where the space's time zone comes from: space, owner or instance. */
    public function timeZoneSource(int $spaceId): string {
        return $this->resolve($spaceId)[1];
    }

    /** @return array{0:DateTimeZone,1:string} */
    private function resolve(int $spaceId): array {
        if (isset($this->spaceZones[$spaceId])) {
            return $this->spaceZones[$spaceId];
        }
        $q = $this->db->getQueryBuilder();
        $q->select('timezone', 'owner_uid')->from('lf_spaces')
            ->where($q->expr()->eq('id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        $resolved = null;
        if ($row !== false) {
            $zone = self::zone((string)($row['timezone'] ?? ''));
            if ($zone !== null) {
                $resolved = [$zone, 'space'];
            } elseif ((string)$row['owner_uid'] !== '') {
                $zone = self::zone($this->config->getUserValue((string)$row['owner_uid'], 'core', 'timezone', ''));
                $resolved = $zone === null ? null : [$zone, 'owner'];
            }
        }
        return $this->spaceZones[$spaceId] = $resolved ?? [$this->dateTimeZone->getDefaultTimeZone(), 'instance'];
    }

    /** Today (Y-m-d) in the space's calendar. */
    public function today(int $spaceId): string {
        return $this->dateOf($this->time->getTime(), $spaceId);
    }

    /** Calendar date (Y-m-d) of an instant in the space's calendar. */
    public function dateOf(int $timestamp, int $spaceId): string {
        return self::dateIn($timestamp, $this->timeZone($spaceId));
    }

    /** Calendar date (Y-m-d) of an instant in a given zone. */
    public static function dateIn(int $timestamp, DateTimeZone $zone): string {
        return (new DateTimeImmutable('@' . $timestamp))->setTimezone($zone)->format('Y-m-d');
    }

    /** An instant shown in the space's calendar. */
    public function local(DateTimeInterface|int $instant, int $spaceId): DateTimeImmutable {
        $at = is_int($instant) ? new DateTimeImmutable('@' . $instant) : DateTimeImmutable::createFromInterface($instant);
        return $at->setTimezone($this->timeZone($spaceId));
    }

    /** [start, end) instants of a calendar day of the space. */
    public function dayBounds(string $date, int $spaceId): array {
        return self::dayBoundsIn($date, $this->timeZone($spaceId));
    }

    /** @return array{0:DateTimeImmutable,1:DateTimeImmutable} [start, end) instants of a calendar day in a zone */
    public static function dayBoundsIn(string $date, DateTimeZone $zone): array {
        $start = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $zone);
        if ($start === false || $start->format('Y-m-d') !== $date) {
            throw new DomainException('invalid_date');
        }
        return [$start, $start->modify('+1 day')];
    }

    /** Forget cached zones (after a space's setting or its owner changed). */
    public function forget(?int $spaceId = null): void {
        if ($spaceId === null) {
            $this->spaceZones = [];
        } else {
            unset($this->spaceZones[$spaceId]);
        }
    }

    /** A valid IANA zone name, or null for '' and anything else. */
    public static function zone(string $name): ?DateTimeZone {
        static $known = null;
        $known ??= array_flip(DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC));
        if ($name === '' || strlen($name) > self::MAX_NAME || !isset($known[$name])) {
            return null;
        }
        return new DateTimeZone($name);
    }
}
