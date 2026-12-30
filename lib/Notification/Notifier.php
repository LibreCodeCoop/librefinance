<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Notification;

use OCA\LibreFinance\AppInfo\Application;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

/**
 * Renders LibreFinance notifications (native Nextcloud notifications): a
 * recurring title or document that could not be generated or issued, and portal members asked to complete
 * or confirm their payment details.
 */
final class Notifier implements INotifier {
    public function __construct(
        private IFactory $l10nFactory,
        private IURLGenerator $urls,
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
        $icon = $this->urls->getAbsoluteURL($this->urls->imagePath(Application::APP_ID, 'app-dark.svg'));
        $link = $this->urls->linkToRouteAbsolute('librefinance.page.index');
        // Portal members asked for their payment details (PayeePromptService).
        if (in_array($notification->getSubject(), ['payee_prompt_missing', 'payee_prompt_confirm'], true)) {
            $missing = $notification->getSubject() === 'payee_prompt_missing';
            $notification->setParsedSubject($missing ? $l->t('Complete your payment details')
                : $l->t('Confirm your payment details'));
            $notification->setParsedMessage($missing
                ? $l->t('Tell us the Pix key or bank account where you want to be paid. Open LibreFinance to send them.')
                : $l->t('Check that the Pix key or bank account where you are paid is still correct. Open LibreFinance to confirm it.'));
            $notification->setIcon($icon);
            $notification->setLink($link);
            return $notification;
        }
        $p = $notification->getSubjectParameters();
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
        $notification->setIcon($icon);
        $notification->setLink($link);
        return $notification;
    }
}
