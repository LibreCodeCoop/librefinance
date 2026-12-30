<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Dashboard;

use OCA\LibreFinance\AppInfo\Application;
use OCA\LibreFinance\Service\AccessService;
use OCA\LibreFinance\Service\FinancialTasksService;
use OCP\Dashboard\IAPIWidgetV2;
use OCP\Dashboard\IButtonWidget;
use OCP\Dashboard\IIconWidget;
use OCP\Dashboard\IReloadableWidget;
use OCP\Dashboard\Model\WidgetButton;
use OCP\Dashboard\Model\WidgetItem;
use OCP\Dashboard\Model\WidgetItems;
use OCP\IL10N;
use OCP\IURLGenerator;

/**
 * Pending approvals, overdue and soon due titles on the Nextcloud dashboard.
 * The dashboard draws the widget itself and asks for its items in a request
 * of its own after the page is shown, so nothing is read while it loads.
 */
final class FinancialTasksWidget implements IAPIWidgetV2, IReloadableWidget, IButtonWidget, IIconWidget {
    public function __construct(
        private FinancialTasksService $tasks,
        private AccessService $access,
        private IURLGenerator $urls,
        private IL10N $l10n,
    ) {}

    public function getId(): string {
        return 'librefinance-tasks';
    }

    public function getTitle(): string {
        return $this->l10n->t('Financial tasks');
    }

    public function getOrder(): int {
        return 40;
    }

    public function getIconClass(): string {
        return '';
    }

    public function getIconUrl(): string {
        return $this->urls->getAbsoluteURL($this->urls->imagePath(Application::APP_ID, 'app-dark.svg'));
    }

    public function getUrl(): ?string {
        return $this->urls->linkToRouteAbsolute('librefinance.page.index');
    }

    public function load(): void {}

    public function getReloadInterval(): int {
        return 900;
    }

    public function getWidgetButtons(string $userId): array {
        return [
            new WidgetButton(WidgetButton::TYPE_MORE, (string)$this->getUrl(), $this->l10n->t('Open LibreFinance')),
            new WidgetButton(WidgetButton::TYPE_SETUP, $this->screen(['view' => 'spaces']),
                $this->l10n->t('Choose workspaces')),
        ];
    }

    public function getItemsV2(string $userId, ?string $since = null, int $limit = 7): WidgetItems {
        try {
            // The tasks always belong to the signed-in person, never to another account.
            if ($this->access->uid() !== $userId) {
                return new WidgetItems();
            }
            if (!$this->tasks->configured()) {
                return new WidgetItems([], $this->l10n->t('Choose in LibreFinance the workspaces to show here.'));
            }
            $items = array_map(fn(array $task): WidgetItem => $this->item($task),
                $this->tasks->tasks(max(1, min(30, $limit))));
        } catch (\DomainException) {
            return new WidgetItems();
        }
        return new WidgetItems($items, $this->l10n->t('Nothing needs your attention.'));
    }

    /** @param array{type:'approval'|'overdue'|'due',id:int,spaceId:int,spaceName:string,kind:string,label:string,reference:string,date:string,amount:?string} $task */
    private function item(array $task): WidgetItem {
        $date = (string)$this->l10n->l('date', new \DateTime($task['date'] . ' 12:00:00', new \DateTimeZone('UTC')),
            ['width' => 'medium']);
        $what = match (true) {
            $task['type'] === 'approval' => $this->l10n->t('Awaiting your approval, scheduled for %s', [$date]),
            $task['type'] === 'overdue' => $task['kind'] === 'payable'
                ? $this->l10n->t('Payable overdue since %s', [$date]) : $this->l10n->t('Receivable overdue since %s', [$date]),
            default => $task['kind'] === 'payable'
                ? $this->l10n->t('Payable due on %s', [$date]) : $this->l10n->t('Receivable due on %s', [$date]),
        };
        $title = trim($task['label']) !== '' ? $task['label'] : $task['reference'];
        $link = $task['type'] === 'approval'
            ? ['view' => 'payments', 'spaceId' => $task['spaceId'], 'status' => 'pending_approval']
            : ['view' => 'finance', 'spaceId' => $task['spaceId'], 'state' => 'planned',
                'direction' => $task['kind'] === 'payable' ? 'out' : 'in',
                'from' => $task['date'], 'through' => $task['date'], 'search' => $task['reference']];
        return new WidgetItem($title, implode(' · ', array_filter([$task['amount'], $what, $task['spaceName']])),
            $this->screen($link), $this->urls->getAbsoluteURL($this->urls->imagePath(Application::APP_ID, 'logo.svg')),
            $task['date'] . '-' . $task['id']);
    }

    /** @param array<string,int|string> $query */
    private function screen(array $query): string {
        return $this->getUrl() . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }
}
