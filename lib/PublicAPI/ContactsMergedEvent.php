<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\PublicAPI;

use OCP\EventDispatcher\Event;

/**
 * Dispatched by core while it merges duplicate contacts of one workspace into one.
 *
 * Core has already moved its own references (documents, obligations, payments,
 * portal access, import mappings, custom fields) from each merged contact to the
 * kept one, inside a database transaction that is still open. A module that
 * keeps contact ids in its own tables must move them here, in the same
 * transaction, from every id of mergedContactIds to keptContactId: the merged
 * contacts are deleted right after this event. A module that cannot move its
 * references (e.g. two records would collide) throws DomainException with a
 * short error code; core then rolls the whole merge back and reports that code.
 */
final class ContactsMergedEvent extends Event {
    /** @param list<int> $mergedContactIds */
    public function __construct(
        public readonly int $spaceId,
        public readonly int $keptContactId,
        public readonly array $mergedContactIds,
    ) {
        parent::__construct();
    }
}
