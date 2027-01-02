<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Flow;

use OCA\LibreFinance\Domain\Events\EventCatalog;
use OCA\LibreFinance\PublicAPI\Events\FinancialEvent;
use OCA\LibreFinance\Service\FinancialEventService;
use OCP\EventDispatcher\Event;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\WorkflowEngine\EntityContext\IDisplayText;
use OCP\WorkflowEngine\EntityContext\IUrl;
use OCP\WorkflowEngine\GenericEntityEvent;
use OCP\WorkflowEngine\IEntity;
use OCP\WorkflowEngine\IRuleMatcher;

/** A financial record in Nextcloud Flow. Its text says what happened, without amounts or names. */
final class FinancialRecord implements IEntity, IDisplayText, IUrl {
    private ?FinancialEvent $event = null;

    public function __construct(private IL10N $l, private IURLGenerator $urls, private FinancialEventService $events) {}

    public function getName(): string {
        return $this->l->t('Financial record');
    }

    public function getIcon(): string {
        return $this->urls->imagePath('librefinance', 'app-dark.svg');
    }

    public function getEvents(): array {
        return array_map(fn(string $type): GenericEntityEvent => new GenericEntityEvent($this->label($type), EventCatalog::EVENTS[$type]),
            array_keys(EventCatalog::EVENTS));
    }

    public function prepareRuleMatcher(IRuleMatcher $ruleMatcher, string $eventName, Event $event): void {
        $this->event = $event instanceof FinancialEvent ? $event : null;
        if ($this->event !== null) {
            $ruleMatcher->setEntitySubject($this, $this->event);
        }
    }

    /** A personal rule runs only while its owner has access to the workspace of the event. */
    public function isLegitimatedForUserId(string $userId): bool {
        return $this->event !== null && $this->events->canRead($userId, $this->event->workspaceId);
    }

    public function getDisplayText(int $verbosity = 0): string {
        return $this->event === null ? '' : 'LibreFinance: ' . $this->label($this->event::type());
    }

    public function getUrl(): string {
        return $this->event?->url ?? '';
    }

    private function label(string $type): string {
        return match ($type) {
            'invoice.issued' => $this->l->t('Invoice issued'),
            'invoice.cancelled' => $this->l->t('Invoice cancelled'),
            'payment.recorded' => $this->l->t('Payment recorded'),
            'payment.reversed' => $this->l->t('Payment reversed'),
            'item.overdue' => $this->l->t('Item overdue'),
            'import.completed' => $this->l->t('Import completed'),
        };
    }
}
