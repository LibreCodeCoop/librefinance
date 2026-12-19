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
 * Nothing here moves money.
 */
class PayeeDestinationService {
    private const TABLE = 'lf_payee_destinations';
    private const ENTITY = 'payee_destination';
    private const VERIFICATION_COLUMNS = ['verified_at', 'verified_holder_name', 'verified_by_provider',
        'verified_tax_id_match'];

    public function __construct(private IDBConnection $db, private AccessService $access,
        private WriteService $writer, private BankConnectionService $connections,
        private BankProviderRegistry $providers) {}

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
            // The only active destination of a contact is the one to pay with.
            if ($preferred || $active === []) {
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
                $this->writer->update(self::TABLE, $columns
                    + array_fill_keys(self::VERIFICATION_COLUMNS, null) + ['updated_at' => time()],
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
                $out[(int)$row['contact_id']] = ['id' => (int)$row['id'], 'destination' => PayeeDestinations::fromRow($row)];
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
