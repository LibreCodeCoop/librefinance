<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Notification;

use OCA\LibreFinance\AppInfo\Application;
use OCA\LibreFinance\Service\DueReminderService;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Notification\AlreadyProcessedException;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

/**
 * Renders LibreFinance notifications (native Nextcloud notifications): a
 * recurring title or document that could not be generated or issued, and the
 * payables and receivables of a day the person asked to be reminded of.
 */
final class Notifier implements INotifier {
    public function __construct(
        private IFactory $l10nFactory,
        private IURLGenerator $urls,
        private DueReminderService $reminders,
    ) {}

    public function getID(): string {
        return Application::APP_ID;
    }

    public function getName(): string {
        return $this->l10nFactory->get(Application::APP_ID)->t('LibreFinance');
    }

    public function prepare(INotification $notification, string $languageCode): INotification {
        if ($notification->getApp() !== Application::APP_ID) {
            throw new UnknownNotificationException();
        }
        $l = $this->l10nFactory->get(Application::APP_ID, $languageCode);
        $p = $notification->getSubjectParameters();
        if ($notification->getSubject() === DueReminderService::OBJECT) {
            return $this->dueReminder($notification, $l, (int)($p['spaceId'] ?? 0), (string)($p['dueOn'] ?? ''));
        }
        $what = (string)($p['description'] ?? '');
        $date = (string)($p['date'] ?? '');
        $reason = RecurrenceReasons::label($l, (string)($p['reason'] ?? ''));
        switch ($notification->getSubject()) {
            case 'recurrence_blocked':
                $notification->setParsedSubject($l->t('Recurring entry "%1$s" of %2$s was not created', [$what, $date]));
                break;
            case 'recurrence_issue_failed':
                $notification->setParsedSubject($l->t('Recurring document "%1$s" of %2$s was created as a draft but not issued', [$what, $date]));
                break;
            case 'recurrence_extend_failed':
                $notification->setParsedSubject($l->t('The next dates of recurring entry "%s" could not be scheduled', [$what]));
                break;
            default:
                throw new UnknownNotificationException();
        }
        $notification->setParsedMessage($l->t('Reason: %s. Fix it and resume the recurrence to try again.', [$reason]));
        $notification->setIcon($this->urls->getAbsoluteURL($this->urls->imagePath(Application::APP_ID, 'app-dark.svg')));
        $notification->setLink($this->urls->linkToRouteAbsolute('librefinance.page.index'));
        return $notification;
    }

    /** The text is read from the books now, so a paid title is never announced as due. */
    private function dueReminder(INotification $notification, IL10N $l, int $spaceId, string $dueOn): INotification {
        $s = $this->reminders->summary($notification->getUser(), $spaceId, $dueOn);
        if ($s === null) {
            throw new AlreadyProcessedException();
        }
        $date = (string)$l->l('date', new \DateTime($dueOn . ' 12:00:00', new \DateTimeZone('UTC')), ['width' => 'medium']);
        $notification->setParsedSubject(match ($s['when']) {
            'before' => $l->n('%n item is due on %s', '%n items are due on %s', $s['count'], [$date]),
            'today' => $l->n('%n item is due today', '%n items are due today', $s['count']),
            'overdue' => $l->n('%n item due on %s is overdue', '%n items due on %s are overdue', $s['count'], [$date]),
        });
        $lines = [];
        if ($s['details'] !== null) {
            $lines[] = $s['details']['space'];
            foreach ($s['details']['items'] as $item) {
                $lines[] = $item['label'] . ' · ' . $item['amount'];
            }
            $more = $s['count'] - count($s['details']['items']);
            if ($more > 0) {
                $lines[] = $l->n('and %n more', 'and %n more', $more);
            }
        } else {
            if ($s['payable'] > 0) {
                $lines[] = $l->t('To pay: %s', [(string)$s['payable']]);
            }
            if ($s['receivable'] > 0) {
                $lines[] = $l->t('To receive: %s', [(string)$s['receivable']]);
            }
        }
        $notification->setParsedMessage(implode("\n", $lines));
        $notification->setIcon($this->urls->getAbsoluteURL($this->urls->imagePath(Application::APP_ID, 'app-dark.svg')));
        $query = ['view' => 'finance', 'spaceId' => $spaceId, 'state' => 'planned', 'from' => $dueOn, 'through' => $dueOn];
        if ($s['payable'] === 0 || $s['receivable'] === 0) {
            $query['direction'] = $s['payable'] > 0 ? 'out' : 'in';
        }
        $notification->setLink($this->urls->linkToRouteAbsolute('librefinance.page.index', $query));
        return $notification;
    }
}
