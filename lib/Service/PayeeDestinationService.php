<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DomainException;
use OCA\LibreFinance\Domain\Banking\BankConnectionService;
use OCA\LibreFinance\Domain\Banking\PayeeDestinations;
use OCA\LibreFinance\Domain\Banking\Providers\BankProviderRegistry;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPayment;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPaymentException;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPaymentProviderInterface;
use OCA\LibreFinance\Domain\Banking\Providers\PaymentDestination;
use OCA\LibreFinance\Domain\Banking\Providers\PixKeyOwner;
use OCA\LibreFinance\Domain\Saas\FinancialCapabilities;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Payment destinations of a contact (dados de pagamento do favorecido): Pix keys and bank accounts the
 * workspace pays a contact with. contacts.read lists them masked, payees.read in full, payees.manage
 * creates, changes, archives, prefers and verifies them. Every change is written to lf_audit; changing the
 * key or account clears the verification. At most one active destination per contact is preferred.
 *
 * Portal: a cooperative member granted the portal view of their contact (PortalService::requireGrant) lists
 * that contact's active destinations masked, adds one (source `portal`), asks to prefer one and archives the
 * ones sent through the portal. A portal destination pays nothing until someone with payees.manage confirms
 * it; it is never preferred before that (a requested preference waits for the confirmation), so the
 * preferred destination of a contact is always usable. The member may also say a destination is still
 * correct (user_confirmed_at, see PayeePromptService); a change of the data by the finance team clears it.
 * Nothing here moves money.
 */
class PayeeDestinationService {
    private const TABLE = 'lf_payee_destinations';
    private const ENTITY = 'payee_destination';
    private const VERIFICATION_COLUMNS = ['verified_at', 'verified_holder_name', 'verified_by_provider',
        'verified_tax_id_match'];
    /** Portal destinations of one contact that may wait for confirmation at once. */
    public const MAX_PORTAL_PENDING = 5;
    public const REJECTION_REASON_MAX_LENGTH = 255;

    public function __construct(private IDBConnection $db, private AccessService $access,
        private WriteService $writer, private BankConnectionService $connections,
        private BankProviderRegistry $providers, private PortalService $portal) {}

    /**
     * Destinations of a contact, preferred first, then newest. Archived ones only with $includeArchived.
     * @return array{destinations:list<array<string,mixed>>,full:bool,canManage:bool}
     */
    public function list(int $spaceId, int $contactId, bool $includeArchived = false): array {
        $role = $this->access->requireFinancialCapability($spaceId, 'contacts.read');
        $this->contact($spaceId, $contactId);
        $full = FinancialCapabilities::allows($role, 'payees.read');
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from(self::TABLE)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('contact_id', $q->createNamedParameter($contactId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'DESC');
        if (!$includeArchived) {
            $q->andWhere($q->expr()->isNull('archived_at'));
        }
        $rows = $q->executeQuery()->fetchAllAssociative();
        // Preferred first, then active before archived, then newest.
        $rank = static fn (array $row): array => [(bool)$row['is_preferred'], $row['archived_at'] === null, (int)$row['id']];
        usort($rows, static fn (array $a, array $b): int => $rank($b) <=> $rank($a));
        return [
            'destinations' => array_map(static fn (array $row): array => PayeeDestinations::present($row, $full), $rows),
            'full' => $full,
            'canManage' => FinancialCapabilities::allows($role, 'payees.manage'),
        ];
    }

    /**
     * @param array<string,mixed> $input see PayeeDestinations::fromInput()
     * @return array<string,mixed> the new destination, in full
     */
    public function create(int $spaceId, int $contactId, array $input, bool $preferred = false,
        string $source = PayeeDestinations::SOURCE_MANUAL): array {
        $this->access->requireFinancialCapability($spaceId, 'payees.manage');
        $this->contact($spaceId, $contactId);
        if (!in_array($source, PayeeDestinations::SOURCES, true)) {
            throw new DomainException('invalid_payment_destination');
        }
        $destination = PayeeDestinations::fromInput($input);
        $columns = PayeeDestinations::columns($destination);
        $now = time();
        $this->db->beginTransaction();
        try {
            $active = $this->rows($spaceId, $contactId, false);
            $this->rejectDuplicate($active, $columns, 0);
            $this->writer->insert(self::TABLE, $columns + [
                'space_id' => $spaceId, 'contact_id' => $contactId, 'is_preferred' => false,
                'source' => $source, 'created_by' => $this->access->uid(), 'created_at' => $now, 'updated_at' => $now,
            ]);
            $id = (int)$this->db->lastInsertId('*PREFIX*' . self::TABLE);
            $this->audit($spaceId, $id, 'payee_destination.created');
            // A contact without a preferred destination is paid with this one (portal destinations waiting for
            // confirmation are never preferred).
            if ($preferred || $this->preferredRow($spaceId, $contactId) === null) {
                $this->prefer($spaceId, $contactId, $id);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return PayeeDestinations::present($this->row($spaceId, $contactId, $id), true);
    }

    /**
     * Replace the key or account of an active destination. A real change clears its verification.
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function update(int $spaceId, int $contactId, int $destinationId, array $input): array {
        $this->access->requireFinancialCapability($spaceId, 'payees.manage');
        $this->contact($spaceId, $contactId);
        $columns = PayeeDestinations::columns(PayeeDestinations::fromInput($input));
        $this->db->beginTransaction();
        try {
            $row = $this->activeRow($spaceId, $contactId, $destinationId);
            $current = [];
            foreach (PayeeDestinations::COLUMNS as $column) {
                $current[$column] = $row[$column] === null ? null : (string)$row[$column];
            }
            if ($current !== $columns) {
                $this->rejectDuplicate($this->rows($spaceId, $contactId, false), $columns, $destinationId);
                // Data typed by the finance team needs no other confirmation: a portal destination it corrects
                // is confirmed by whoever corrected it.
                $confirmation = PayeeDestinations::status($row) === PayeeDestinations::STATUS_CONFIRMED ? []
                    : ['confirmed_at' => time(), 'confirmed_by' => $this->access->uid()];
                // New data was never confirmed by the member either: a prompt asks them again.
                $this->writer->update(self::TABLE, $columns + $confirmation
                    + array_fill_keys(self::VERIFICATION_COLUMNS, null)
                    + ['user_confirmed_at' => null, 'user_confirmed_by' => null, 'updated_at' => time()],
                    ['space_id' => $spaceId, 'contact_id' => $contactId, 'id' => $destinationId]);
                $this->audit($spaceId, $destinationId, 'payee_destination.updated');
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return PayeeDestinations::present($this->row($spaceId, $contactId, $destinationId), true);
    }

    /**
     * Archive a destination (never deleted, so past payments keep naming it). It stops being preferred.
     * Archiving an archived destination changes nothing.
     * @return array<string,mixed>
     */
    public function archive(int $spaceId, int $contactId, int $destinationId): array {
        $this->access->requireFinancialCapability($spaceId, 'payees.manage');
        $this->contact($spaceId, $contactId);
        $this->db->beginTransaction();
        try {
            $row = $this->row($spaceId, $contactId, $destinationId);
            if ($row['archived_at'] === null) {
                $now = time();
                $this->writer->update(self::TABLE, ['archived_at' => $now, 'is_preferred' => false, 'updated_at' => $now],
                    ['space_id' => $spaceId, 'contact_id' => $contactId, 'id' => $destinationId]);
                $this->audit($spaceId, $destinationId, 'payee_destination.archived');
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return PayeeDestinations::present($this->row($spaceId, $contactId, $destinationId), true);
    }

    /** @return array<string,mixed> the destination, now the contact's only preferred one */
    public function setPreferred(int $spaceId, int $contactId, int $destinationId): array {
        $this->access->requireFinancialCapability($spaceId, 'payees.manage');
        $this->contact($spaceId, $contactId);
        $this->db->beginTransaction();
        try {
            $row = $this->activeRow($spaceId, $contactId, $destinationId);
            if (!PayeeDestinations::isUsable($row)) {
                throw new DomainException('payee_destination_unconfirmed');
            }
            if (!(bool)$row['is_preferred']) {
                $this->prefer($spaceId, $contactId, $destinationId);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return PayeeDestinations::present($this->row($spaceId, $contactId, $destinationId), true);
    }

    /**
     * Ask a bank who owns a Pix key destination (DICT lookup) and store the holder name and whether the
     * holder's tax id agrees with the contact's. With $connectionId that connection is used; without it,
     * the first active connection of the workspace whose provider can look keys up. Optional: no such
     * provider, and any destination that is not a Pix key, answer payment_capability_unsupported without
     * calling the bank.
     * @return array<string,mixed>
     */
    public function verify(int $spaceId, int $contactId, int $destinationId, ?int $connectionId = null): array {
        $this->access->requireFinancialCapability($spaceId, 'payees.manage');
        $contactTaxId = $this->contact($spaceId, $contactId);
        $row = $this->activeRow($spaceId, $contactId, $destinationId);
        $destination = PayeeDestinations::fromRow($row);
        if ($destination->method !== PaymentDestination::PIX_KEY) {
            throw new DomainException(OutboundPaymentException::PAYMENT_CAPABILITY_UNSUPPORTED);
        }
        [$context, $provider] = $this->lookupProvider($spaceId, $connectionId);
        try {
            $owner = $provider->lookupPixKey($context, (string)$destination->keyType, (string)$destination->key);
            if (!$owner instanceof PixKeyOwner) {
                throw new OutboundPaymentException(OutboundPaymentException::PAYMENT_PROVIDER_UNAVAILABLE);
            }
        } catch (\Throwable $e) {
            throw new DomainException(OutboundPaymentException::normalize($e, false)->code(), 0, $e);
        }
        $result = PayeeDestinations::verification($destination, $owner, $contactTaxId);
        $this->db->beginTransaction();
        try {
            $current = $this->activeRow($spaceId, $contactId, $destinationId);
            // The key changed while the bank answered: the answer is about another key.
            if (PayeeDestinations::fromRow($current)->toArray() !== $destination->toArray()) {
                throw new DomainException('concurrent_change');
            }
            $this->writer->update(self::TABLE, [
                'verified_at' => time(), 'verified_holder_name' => $result['holderName'],
                'verified_by_provider' => $context->providerId, 'verified_tax_id_match' => $result['taxIdMatch'],
            ], ['space_id' => $spaceId, 'contact_id' => $contactId, 'id' => $destinationId]);
            $this->audit($spaceId, $destinationId, 'payee_destination.verified');
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return PayeeDestinations::present($this->row($spaceId, $contactId, $destinationId), true);
    }

    /**
     * Confirm a destination a member sent through the portal: it becomes usable for payments and, when the
     * member asked for it, the contact's preferred one. Confirming a confirmed destination changes nothing.
     * @return array<string,mixed>
     */
    public function confirm(int $spaceId, int $contactId, int $destinationId): array {
        $this->access->requireFinancialCapability($spaceId, 'payees.manage');
        $this->contact($spaceId, $contactId);
        $this->db->beginTransaction();
        try {
            $row = $this->activeRow($spaceId, $contactId, $destinationId);
            if (PayeeDestinations::status($row) === PayeeDestinations::STATUS_PENDING) {
                $now = time();
                $q = $this->db->getQueryBuilder();
                $q->update(self::TABLE)
                    ->set('confirmed_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT))
                    ->set('confirmed_by', $q->createNamedParameter($this->access->uid()))
                    ->set('preference_requested_at', $q->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
                    ->set('updated_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT))
                    ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                    ->andWhere($q->expr()->eq('contact_id', $q->createNamedParameter($contactId, IQueryBuilder::PARAM_INT)))
                    ->andWhere($q->expr()->eq('id', $q->createNamedParameter($destinationId, IQueryBuilder::PARAM_INT)))
                    ->andWhere($q->expr()->isNull('confirmed_at'))
                    ->andWhere($q->expr()->isNull('archived_at'));
                // Only the request that confirms it acts on the confirmation (a concurrent one changes nothing).
                if ($q->executeStatement() === 1) {
                    $this->audit($spaceId, $destinationId, 'payee_destination.confirmed');
                    if ($row['preference_requested_at'] !== null || $this->preferredRow($spaceId, $contactId) === null) {
                        $this->prefer($spaceId, $contactId, $destinationId);
                    }
                }
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return PayeeDestinations::present($this->row($spaceId, $contactId, $destinationId), true);
    }

    /**
     * Reject a destination a member sent through the portal and is still waiting for confirmation: it is
     * archived with the reason, which the member does not see. Only pending portal destinations can be rejected.
     * @return array<string,mixed>
     */
    public function reject(int $spaceId, int $contactId, int $destinationId, string $reason): array {
        $this->access->requireFinancialCapability($spaceId, 'payees.manage');
        $this->contact($spaceId, $contactId);
        $reason = trim((string)preg_replace('/\s+/u', ' ', $reason));
        if (preg_match('/^[^\p{C}]{1,' . self::REJECTION_REASON_MAX_LENGTH . '}$/uD', $reason) !== 1) {
            throw new DomainException('payee_rejection_reason_invalid');
        }
        $this->db->beginTransaction();
        try {
            $row = $this->activeRow($spaceId, $contactId, $destinationId);
            if (PayeeDestinations::status($row) !== PayeeDestinations::STATUS_PENDING) {
                throw new DomainException('payee_destination_not_pending');
            }
            $now = time();
            $q = $this->db->getQueryBuilder();
            $q->update(self::TABLE)
                ->set('archived_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT))
                ->set('rejected_by', $q->createNamedParameter($this->access->uid()))
                ->set('rejection_reason', $q->createNamedParameter($reason))
                ->set('is_preferred', $q->createNamedParameter(false, IQueryBuilder::PARAM_BOOL))
                ->set('preference_requested_at', $q->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
                ->set('updated_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT))
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('contact_id', $q->createNamedParameter($contactId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('id', $q->createNamedParameter($destinationId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->isNull('confirmed_at'))
                ->andWhere($q->expr()->isNull('archived_at'));
            if ($q->executeStatement() !== 1) {
                throw new DomainException('payee_destination_not_pending');
            }
            $this->audit($spaceId, $destinationId, 'payee_destination.rejected');
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return PayeeDestinations::present($this->row($spaceId, $contactId, $destinationId), true);
    }

    /**
     * Portal destinations of the workspace waiting for confirmation, oldest first (at most 200), with the
     * contact name. payees.read sees them in full, as in a contact's list.
     * @return array{destinations:list<array{contactName:string,destination:array<string,mixed>}>,canManage:bool}
     */
    public function pending(int $spaceId): array {
        $role = $this->access->requireFinancialCapability($spaceId, 'payees.read');
        $q = $this->db->getQueryBuilder();
        $q->select('d.*', 'c.name AS contact_name')->from(self::TABLE, 'd')
            ->innerJoin('d', 'lf_contacts', 'c', 'c.id = d.contact_id AND c.space_id = d.space_id')
            ->where($q->expr()->eq('d.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('d.source', $q->createNamedParameter(PayeeDestinations::SOURCE_PORTAL)))
            ->andWhere($q->expr()->isNull('d.confirmed_at'))
            ->andWhere($q->expr()->isNull('d.archived_at'))
            ->orderBy('d.created_at', 'ASC')->addOrderBy('d.id', 'ASC')
            ->setMaxResults(200);
        $out = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $out[] = ['contactName' => (string)$row['contact_name'], 'destination' => PayeeDestinations::present($row, true)];
        }
        return ['destinations' => $out, 'canManage' => FinancialCapabilities::allows($role, 'payees.manage')];
    }

    /**
     * PORTAL: the active destinations of the caller's granted contact, masked, preferred first.
     * @return array{destinations:list<array<string,mixed>>,maxPending:int}
     */
    public function portalList(int $spaceId, int $contactId): array {
        $this->portal->requireGrant($spaceId, $contactId);
        $rows = $this->rows($spaceId, $contactId, false);
        $rank = static fn (array $row): array => [(bool)$row['is_preferred'], (int)$row['id']];
        usort($rows, static fn (array $a, array $b): int => $rank($b) <=> $rank($a));
        return ['destinations' => array_map(static fn (array $row): array => PayeeDestinations::presentForPortal($row), $rows),
            'maxPending' => self::MAX_PORTAL_PENDING];
    }

    /**
     * PORTAL: a destination the member of the granted contact sends. It must belong to the contact (a bank
     * account's holder CPF/CNPJ, or a CPF/CNPJ Pix key, equal to the contact's) and waits for the finance
     * team's confirmation; with $preferred it becomes preferred once confirmed.
     * @param array<string,mixed> $input see PayeeDestinations::fromInput()
     * @return array<string,mixed> the new destination, masked
     */
    public function portalCreate(int $spaceId, int $contactId, array $input, bool $preferred = false): array {
        $this->portal->requireGrant($spaceId, $contactId);
        $contactTaxId = $this->contact($spaceId, $contactId);
        $destination = PayeeDestinations::fromInput($input);
        if (!PayeeDestinations::belongsTo($destination, $contactTaxId)) {
            throw new DomainException('payee_holder_tax_id_mismatch');
        }
        $columns = PayeeDestinations::columns($destination);
        $now = time();
        $this->db->beginTransaction();
        try {
            $this->portal->requireGrant($spaceId, $contactId);
            $active = $this->rows($spaceId, $contactId, false);
            $this->rejectDuplicate($active, $columns, 0);
            $waiting = array_filter($active, static fn (array $row): bool =>
                PayeeDestinations::status($row) === PayeeDestinations::STATUS_PENDING);
            if (count($waiting) >= self::MAX_PORTAL_PENDING) {
                throw new DomainException('portal_destination_limit');
            }
            $this->writer->insert(self::TABLE, $columns + [
                'space_id' => $spaceId, 'contact_id' => $contactId, 'is_preferred' => false,
                'source' => PayeeDestinations::SOURCE_PORTAL, 'created_by' => $this->access->uid(),
                'created_at' => $now, 'updated_at' => $now,
                // The member typed these details: they need no confirmation of the member's own.
                'user_confirmed_at' => $now, 'user_confirmed_by' => $this->access->uid(),
            ]);
            $id = (int)$this->db->lastInsertId('*PREFIX*' . self::TABLE);
            $this->audit($spaceId, $id, 'payee_destination.portal_created');
            if ($preferred) {
                $this->requestPreference($spaceId, $contactId, $id);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return PayeeDestinations::presentForPortal($this->row($spaceId, $contactId, $id));
    }

    /**
     * PORTAL: the member asks to be paid with one of the contact's active destinations. A confirmed one becomes
     * preferred at once; one waiting for confirmation is marked and becomes preferred when it is confirmed.
     * @return array<string,mixed>
     */
    public function portalPrefer(int $spaceId, int $contactId, int $destinationId): array {
        $this->portal->requireGrant($spaceId, $contactId);
        $this->db->beginTransaction();
        try {
            $row = $this->activeRow($spaceId, $contactId, $destinationId);
            if (PayeeDestinations::isUsable($row)) {
                if (!(bool)$row['is_preferred']) {
                    $this->clearPreferenceRequests($spaceId, $contactId);
                    $this->prefer($spaceId, $contactId, $destinationId);
                }
            } elseif ($row['preference_requested_at'] === null) {
                $this->requestPreference($spaceId, $contactId, $destinationId);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return PayeeDestinations::presentForPortal($this->row($spaceId, $contactId, $destinationId));
    }

    /**
     * PORTAL: the member archives a destination sent through the portal (confirmed or not). Destinations the
     * finance team entered are archived by the finance team.
     * @return array<string,mixed>
     */
    public function portalArchive(int $spaceId, int $contactId, int $destinationId): array {
        $this->portal->requireGrant($spaceId, $contactId);
        $this->db->beginTransaction();
        try {
            $row = $this->activeRow($spaceId, $contactId, $destinationId);
            if ($row['source'] !== PayeeDestinations::SOURCE_PORTAL) {
                throw new DomainException('portal_destination_read_only');
            }
            $now = time();
            $this->writer->update(self::TABLE, ['archived_at' => $now, 'is_preferred' => false,
                'preference_requested_at' => null, 'updated_at' => $now],
                ['space_id' => $spaceId, 'contact_id' => $contactId, 'id' => $destinationId]);
            $this->audit($spaceId, $destinationId, 'payee_destination.portal_archived');
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return PayeeDestinations::presentForPortal($this->row($spaceId, $contactId, $destinationId));
    }

    /**
     * PORTAL: the member says an active destination of the granted contact is still correct ("Está correto").
     * Only confirmed destinations (the finance team's, or the member's once confirmed) can be confirmed: details
     * waiting for the finance team need nothing more from the member. $updatedAt is the version the member
     * reviewed (updatedAt of the portal list): a destination changed since then is not confirmed
     * (concurrent_change), so a confirmation always names the details the member saw. Recorded per destination
     * and audited; confirming again renews the date.
     * @return array<string,mixed>
     */
    public function portalConfirm(int $spaceId, int $contactId, int $destinationId, int $updatedAt): array {
        $this->portal->requireGrant($spaceId, $contactId);
        $this->db->beginTransaction();
        try {
            $row = $this->activeRow($spaceId, $contactId, $destinationId);
            if (!PayeeDestinations::isUsable($row)) {
                throw new DomainException('payee_destination_unconfirmed');
            }
            // The member's confirmation leaves updated_at alone: it is not a change of the details.
            $q = $this->db->getQueryBuilder();
            $q->update(self::TABLE)
                ->set('user_confirmed_at', $q->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
                ->set('user_confirmed_by', $q->createNamedParameter($this->access->uid()))
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('contact_id', $q->createNamedParameter($contactId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('id', $q->createNamedParameter($destinationId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('updated_at', $q->createNamedParameter($updatedAt, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->isNull('archived_at'));
            if ((int)$row['updated_at'] !== $updatedAt) {
                throw new DomainException('concurrent_change');
            }
            if ($q->executeStatement() !== 1) {
                // MariaDB/MySQL count an update that writes the same values (a repeat within the same second) as
                // no change: only a row that is still the reviewed version and holds this confirmation is fine.
                $now = $this->row($spaceId, $contactId, $destinationId);
                if ((int)$now['updated_at'] !== $updatedAt || $now['archived_at'] !== null
                    || $now['user_confirmed_by'] !== $this->access->uid()) {
                    throw new DomainException('concurrent_change');
                }
            }
            $this->audit($spaceId, $destinationId, 'payee_destination.user_confirmed');
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return PayeeDestinations::presentForPortal($this->row($spaceId, $contactId, $destinationId));
    }

    /**
     * INTERNAL, no authorization: active destinations of the given contacts of a workspace, keyed by contact id
     * (contacts without any are absent).
     * @param list<int> $contactIds
     * @return array<int,list<array<string,mixed>>>
     */
    public function activeRowsByContact(int $spaceId, array $contactIds): array {
        $out = [];
        foreach (array_chunk(array_values(array_unique(array_map('intval', $contactIds))), 500) as $chunk) {
            $q = $this->db->getQueryBuilder();
            $q->select('*')->from(self::TABLE)
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->in('contact_id', $q->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
                ->andWhere($q->expr()->isNull('archived_at'))
                ->orderBy('id', 'ASC');
            foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
                $out[(int)$row['contact_id']][] = $row;
            }
        }
        return $out;
    }

    /** Mark the one destination of the contact whose preference waits for its confirmation; in a transaction. */
    private function requestPreference(int $spaceId, int $contactId, int $destinationId): void {
        $this->clearPreferenceRequests($spaceId, $contactId);
        $this->writer->update(self::TABLE, ['preference_requested_at' => time()],
            ['space_id' => $spaceId, 'contact_id' => $contactId, 'id' => $destinationId]);
        $this->audit($spaceId, $destinationId, 'payee_destination.preference_requested');
    }

    private function clearPreferenceRequests(int $spaceId, int $contactId): void {
        $q = $this->db->getQueryBuilder();
        $q->update(self::TABLE)
            ->set('preference_requested_at', $q->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('contact_id', $q->createNamedParameter($contactId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->isNotNull('preference_requested_at'));
        $q->executeStatement();
    }

    /** @return ?array<string,mixed> the contact's preferred active destination */
    private function preferredRow(int $spaceId, int $contactId): ?array {
        foreach ($this->rows($spaceId, $contactId, false) as $row) {
            if ((bool)$row['is_preferred']) {
                return $row;
            }
        }
        return null;
    }

    /**
     * INTERNAL, no authorization: the stored row of a destination of the workspace (and of the contact, when
     * given), or null.
     * @return ?array<string,mixed>
     */
    public function storedRow(int $spaceId, int $destinationId, ?int $contactId): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from(self::TABLE)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($destinationId, IQueryBuilder::PARAM_INT)));
        if ($contactId !== null) {
            $q->andWhere($q->expr()->eq('contact_id', $q->createNamedParameter($contactId, IQueryBuilder::PARAM_INT)));
        }
        $row = $q->executeQuery()->fetchAssociative();
        return $row === false ? null : $row;
    }

    /**
     * INTERNAL, no authorization: the preferred active destination of a contact, for core services that
     * already authorized the caller (e.g. paying a batch). Null when the contact has none.
     * @return ?array{id:int,destination:PaymentDestination}
     */
    public function preferredDestination(int $spaceId, int $contactId): ?array {
        return $this->preferredDestinations($spaceId, [$contactId])[$contactId] ?? null;
    }

    /**
     * INTERNAL, no authorization: preferred active destinations keyed by contact id; contacts without one
     * are absent.
     * @param list<int> $contactIds
     * @return array<int,array{id:int,destination:PaymentDestination}>
     */
    public function preferredDestinations(int $spaceId, array $contactIds): array {
        $out = [];
        foreach (array_chunk(array_values(array_unique(array_map('intval', $contactIds))), 500) as $chunk) {
            $q = $this->db->getQueryBuilder();
            $q->select('*')->from(self::TABLE)
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->in('contact_id', $q->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
                ->andWhere($q->expr()->eq('is_preferred', $q->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)))
                ->andWhere($q->expr()->isNull('archived_at'))
                ->orderBy('id', 'ASC');
            foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
                // Never preferred unless usable; checked again so an unconfirmed portal row can never pay.
                if (PayeeDestinations::isUsable($row)) {
                    $out[(int)$row['contact_id']] = ['id' => (int)$row['id'], 'destination' => PayeeDestinations::fromRow($row)];
                }
            }
        }
        return $out;
    }

    /**
     * A connection (bank.read on the banking module) whose provider offers pix_key_lookup.
     * @return array{0:\OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext,1:OutboundPaymentProviderInterface}
     */
    private function lookupProvider(int $spaceId, ?int $connectionId): array {
        if ($connectionId !== null) {
            $ids = [$connectionId];
        } else {
            $q = $this->db->getQueryBuilder();
            $q->select('id')->from('lfb_connections')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('status', $q->createNamedParameter('active')))
                ->orderBy('id', 'ASC');
            $ids = array_map('intval', $q->executeQuery()->fetchFirstColumn());
        }
        foreach ($ids as $id) {
            $this->connections->requireReadableConnection($spaceId, $id);
            $context = $connectionId !== null
                ? $this->connections->requireExecutionContext($spaceId, $id)
                : $this->connections->executionContext($spaceId, $id);
            $provider = $context === null ? null : $this->providers->provider($context->providerId);
            if ($context === null || !$provider instanceof OutboundPaymentProviderInterface) {
                continue;
            }
            try {
                $capabilities = $provider->outboundCapabilities($context);
            } catch (\Throwable $e) {
                if ($connectionId === null) {
                    continue;
                }
                throw new DomainException(OutboundPaymentException::normalize($e, false)->code(), 0, $e);
            }
            if (in_array(OutboundPayment::CAPABILITY_PIX_KEY_LOOKUP, $capabilities, true)) {
                return [$context, $provider];
            }
        }
        throw new DomainException(OutboundPaymentException::PAYMENT_CAPABILITY_UNSUPPORTED);
    }

    /** Make one destination the contact's only preferred one; inside the caller's transaction. */
    private function prefer(int $spaceId, int $contactId, int $destinationId): void {
        $q = $this->db->getQueryBuilder();
        $q->update(self::TABLE)
            ->set('is_preferred', $q->createNamedParameter(false, IQueryBuilder::PARAM_BOOL))
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('contact_id', $q->createNamedParameter($contactId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->neq('id', $q->createNamedParameter($destinationId, IQueryBuilder::PARAM_INT)));
        $q->executeStatement();
        $this->writer->update(self::TABLE, ['is_preferred' => true, 'updated_at' => time()],
            ['space_id' => $spaceId, 'contact_id' => $contactId, 'id' => $destinationId]);
        $this->audit($spaceId, $destinationId, 'payee_destination.preferred');
    }

    /**
     * @param list<array<string,mixed>> $active
     * @param array<string,?string> $columns
     */
    private function rejectDuplicate(array $active, array $columns, int $exceptId): void {
        foreach ($active as $row) {
            if ((int)$row['id'] !== $exceptId
                && PayeeDestinations::columns(PayeeDestinations::fromRow($row)) === $columns) {
                throw new DomainException('payee_destination_duplicate');
            }
        }
    }

    /** The contact's tax id (null when it has none); contact_not_found when it is not of this space. */
    private function contact(int $spaceId, int $contactId): ?string {
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'tax_id')->from('lf_contacts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($contactId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        if ($row === false) {
            throw new DomainException('contact_not_found');
        }
        return $row['tax_id'] === null ? null : (string)$row['tax_id'];
    }

    /** @return list<array<string,mixed>> */
    private function rows(int $spaceId, int $contactId, bool $includeArchived): array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from(self::TABLE)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('contact_id', $q->createNamedParameter($contactId, IQueryBuilder::PARAM_INT)));
        if (!$includeArchived) {
            $q->andWhere($q->expr()->isNull('archived_at'));
        }
        return $q->executeQuery()->fetchAllAssociative();
    }

    /** @return array<string,mixed> */
    private function row(int $spaceId, int $contactId, int $destinationId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from(self::TABLE)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('contact_id', $q->createNamedParameter($contactId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($destinationId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        if ($row === false) {
            throw new DomainException('payee_destination_not_found');
        }
        return $row;
    }

    /** @return array<string,mixed> */
    private function activeRow(int $spaceId, int $contactId, int $destinationId): array {
        $row = $this->row($spaceId, $contactId, $destinationId);
        if ($row['archived_at'] !== null) {
            throw new DomainException('payee_destination_archived');
        }
        return $row;
    }

    private function audit(int $spaceId, int $destinationId, string $action): void {
        $this->writer->insert('lf_audit', [
            'space_id' => $spaceId, 'actor_uid' => $this->access->uid(),
            'action' => $action, 'entity' => self::ENTITY,
            'entity_id' => $destinationId, 'occurred_at' => time(),
        ]);
    }
}
