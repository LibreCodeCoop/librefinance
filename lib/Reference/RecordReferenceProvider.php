<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Reference;

use DomainException;
use OCA\LibreFinance\Domain\Records\RecordLink;
use OCA\LibreFinance\Service\RecordService;
use OCP\Collaboration\Reference\IReference;
use OCP\Collaboration\Reference\IReferenceProvider;
use OCP\Collaboration\Reference\Reference;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserSession;

/**
 * Preview of a link to a record in Talk and in other apps. Each person gets their own preview, read with
 * their access. Guests and public pages get none, because this is not a public provider.
 */
final class RecordReferenceProvider implements IReferenceProvider {
    public function __construct(private RecordService $records, private IURLGenerator $urls, private IUserSession $session, private IL10N $l) {}

    public function matchReference(string $referenceText): bool {
        return $this->link($referenceText) !== null;
    }

    public function resolveReference(string $referenceText): ?IReference {
        $link = $this->link($referenceText);
        if ($link === null) {
            return null;
        }
        $reference = new Reference($referenceText);
        $record = $this->read($link);
        if ($record === null) {
            $reference->setAccessible(false);
            return $reference;
        }
        $reference->setTitle('LibreFinance: ' . $this->kind($record['kind']) . ' ' . $record['number']);
        $reference->setDescription($this->l->t('%1$s. Due date: %2$s', [$this->status($record['status'], $record['kind']),
            $this->l->l('date', new \DateTime($record['dueOn'] . ' 12:00:00 UTC'), ['width' => 'short'])]));
        $reference->setImageUrl($this->urls->getAbsoluteURL($this->urls->imagePath('librefinance', 'logo.svg')));
        $reference->setUrl($record['url']);
        return $reference;
    }

    public function getCachePrefix(string $referenceId): string {
        return $referenceId;
    }

    /** Nextcloud asks for the key on every view, so a change of the record or of the access is seen at once. */
    public function getCacheKey(string $referenceId): ?string {
        $link = $this->link($referenceId);
        return ($this->session->getUser()?->getUID() ?? '') . '|' . $this->l->getLanguageCode() . '|'
            . json_encode($link === null ? null : $this->read($link));
    }

    /** @return ?array{record:string,kind:string,id:int,number:string,status:string,dueOn:string,url:string} */
    private function read(RecordLink $link): ?array {
        try {
            return $this->session->getUser() === null ? null : $this->records->read($link->spaceId, $link->record());
        } catch (DomainException) {
            return null;
        }
    }

    private function link(string $text): ?RecordLink {
        return RecordLink::fromUrl($text, [$this->urls->linkToRouteAbsolute('librefinance.page.index'),
            $this->urls->getAbsoluteURL('/apps/librefinance/'), $this->urls->getAbsoluteURL('/index.php/apps/librefinance/')]);
    }

    private function kind(string $kind): string {
        return match ($kind) {
            'invoice' => $this->l->t('Invoice'),
            'bill' => $this->l->t('Bill'),
            'payable' => $this->l->t('Payable'),
            default => $this->l->t('Receivable'),
        };
    }

    private function status(string $status, string $kind): string {
        $out = in_array($kind, ['bill', 'payable'], true);
        return match ($status) {
            'draft' => $this->l->t('Draft'),
            'issued', 'open' => $out ? $this->l->t('To pay') : $this->l->t('To receive'),
            'partially_paid', 'partial' => $out ? $this->l->t('Partly paid') : $this->l->t('Partly received'),
            'paid', 'settled' => $out ? $this->l->t('Paid') : $this->l->t('Received'),
            'overdue' => $this->l->t('Overdue'),
            'cancelled' => $this->l->t('Cancelled'),
            default => $this->l->t('Archived'),
        };
    }
}
