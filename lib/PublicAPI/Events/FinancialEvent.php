<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\PublicAPI\Events;

use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IWebhookCompatibleEvent;

/**
 * Something that happened in a workspace and is already saved. For Nextcloud Flow, Webhook
 * Listeners and other apps. It says what happened and where to look, never amounts, names
 * or documents. Published only for the events that the workspace turned on.
 */
abstract class FinancialEvent extends Event implements IWebhookCompatibleEvent {
    /** Changes when a field is removed or changes its meaning; new fields keep it. */
    public const VERSION = 1;

    /**
     * @param string $eventId Always the same for the same fact, so that a receiver can ignore a repetition
     * @param string $recordType invoice, bill, receivable, payable or import
     * @param int $recordId Record in the workspace; 0 for an import
     * @param int $occurredAt Unix time at which the fact was saved
     * @param string $url Screen with the record. It checks access when opened
     */
    final public function __construct(
        public readonly string $eventId,
        public readonly int $workspaceId,
        public readonly string $recordType,
        public readonly int $recordId,
        public readonly ?int $categoryId,
        public readonly int $occurredAt,
        public readonly string $url,
    ) {
        parent::__construct();
    }

    /** Name in the event catalog, such as invoice.issued. */
    abstract public static function type(): string;

    public function getWebhookSerializable(): array {
        return ['eventId' => $this->eventId, 'type' => static::type(), 'version' => self::VERSION,
            'workspaceId' => $this->workspaceId, 'recordType' => $this->recordType, 'recordId' => $this->recordId,
            'categoryId' => $this->categoryId, 'occurredAt' => $this->occurredAt, 'url' => $this->url];
    }
}
