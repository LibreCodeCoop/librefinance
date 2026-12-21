<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

// Bank check (DICT lookup) of a contact's Pix key destination, the audit trail of destination changes
// and the internal and module readers. Required by tests/integration/domains/banking.php after the Pix
// refund checks; shares its scope ($t, $a, $b, $fxDb, $bcId, $bcBank, $bcMake, $bcStubApp, $bcRegistry,
// $bcActAs, $bcExpect). A synthetic provider answers lookups from memory: no remote request is made.
if (!isset($t, $bcMake, $bcStubApp, $bcRegistry, $bcActAs, $bcExpect, $bcId, $bcBank, $fxDb)) {
    if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) !== __FILE__) {
        throw new \LogicException('banking-payee-verify.php must be required by banking.php');
    }
    require __DIR__ . '/banking.php';
    exit(0);
}

use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext as PvContext;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPayment as PvPayment;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPaymentException as PvException;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPaymentResult as PvResult;
use OCA\LibreFinance\Domain\Banking\Providers\PaymentReceipt as PvReceipt;
use OCA\LibreFinance\Domain\Banking\Providers\PixKeyOwner as PvOwner;
use OCA\LibreFinance\Service\PayeeDestinationService;

$pvStub = new class('lfsynthpayee', $bcStubApp) implements
    \OCA\LibreFinance\Domain\Banking\Providers\BankProviderInterface,
    \OCA\LibreFinance\Domain\Banking\Providers\OutboundPaymentProviderInterface {
    public int $lookups = 0;
    public bool $canLookup = true;
    public function __construct(private string $id, public string $app) {}
    public function appId(): string { return $this->app; }
    public function id(): string { return $this->id; }
    public function name(): string { return 'Synthetic payee bank'; }
    public function fetch(PvContext $context, \DateTimeImmutable $from, \DateTimeImmutable $through): iterable {
        throw new \LogicException('no statement read in this slice');
    }
    public function outboundCapabilities(PvContext $context): array {
        return $this->canLookup ? [PvPayment::CAPABILITY_PIX_KEY_LOOKUP] : ['pix_key'];
    }
    public function lookupPixKey(PvContext $context, string $keyType, string $key): PvOwner {
        $this->lookups++;
        return match ($key) {
            '52998224725' => new PvOwner($keyType, $key, 'Synthetic Holder', '***.982.247-**', '02038232'),
            'other@example.org' => new PvOwner($keyType, $key, 'Somebody Else', '***.444.777-**', '02038232'),
            default => throw new PvException(PvException::PIX_KEY_NOT_FOUND),
        };
    }
    public function sendPayment(PvContext $context, PvPayment $payment): PvResult {
        throw new \LogicException('payee checks never send money');
    }
    public function paymentStatus(PvContext $context, string $requestKey, ?string $bankReference): PvResult {
        throw new \LogicException('payee checks never read payments');
    }
    public function receipt(PvContext $context, string $bankReference): ?PvReceipt {
        return null;
    }
};
\OC::$server->get(\OCP\EventDispatcher\IEventDispatcher::class)->addListener(
    \OCA\LibreFinance\Domain\Banking\Providers\RegisterBankProvidersEvent::class,
    static function (\OCA\LibreFinance\Domain\Banking\Providers\RegisterBankProvidersEvent $event) use ($pvStub): void {
        $event->register($pvStub);
    });
$pvConnections = $bcMake([$bcStubApp]);
$pv = new PayeeDestinationService($fxDb, \OC::$server->get(\OCA\LibreFinance\Service\AccessService::class),
    \OC::$server->get(\OCA\LibreFinance\Service\WriteService::class), $pvConnections,
    $bcRegistry->withEnabledApps([$bcStubApp]), \OC::$server->get(\OCA\LibreFinance\Service\PortalService::class));
$bcActAs($a);
$pvTag = bin2hex(random_bytes(4));
$pvContact = (int)$t->check('payee verify: synthetic member', $a, 'POST', '/spaces/' . $bcId . '/contacts',
    ['name' => 'Synthetic payee ' . $pvTag, 'kind' => 'vendor', 'taxId' => '529.982.247-25'], 201)['id'];
$pvKey = $pv->create($bcId, $pvContact, ['method' => 'pix_key', 'keyType' => 'cpf', 'pixKey' => '52998224725']);
$pvOther = $pv->create($bcId, $pvContact, ['method' => 'pix_key', 'keyType' => 'email', 'pixKey' => 'other@example.org']);
$pvMissing = $pv->create($bcId, $pvContact, ['method' => 'pix_key', 'keyType' => 'email', 'pixKey' => 'missing@example.org']);

// Before the capable connection exists, no connection of the workspace can look keys up.
$bcExpect('payee verify: no capable connection is unsupported', static fn() => $pv->verify($bcId, $pvContact, $pvKey['id']),
    'payment_capability_unsupported');
$pvConn = (int)$pvConnections->create($bcId, $bcBank, 'lfsynthpayee', 'BRL', 'lfsynthpayee/space-' . $bcId . '/account-' . $bcBank)['id'];

$pvChecked = $pv->verify($bcId, $pvContact, $pvKey['id']);
$t->record('payee verify: the first capable connection checks the key and the CPF matches',
    $pvChecked['verification'] !== null && $pvChecked['verification']['holderName'] === 'Synthetic Holder'
    && $pvChecked['verification']['provider'] === 'lfsynthpayee' && $pvChecked['verification']['taxIdMatch'] === true,
    'verified', $pvChecked);
$pvMismatch = $pv->verify($bcId, $pvContact, $pvOther['id'], $pvConn);
$t->record('payee verify: a holder with another CPF is flagged', $pvMismatch['verification']['taxIdMatch'] === false
    && $pvMismatch['verification']['holderName'] === 'Somebody Else', 'mismatch', $pvMismatch);
$bcExpect('payee verify: an unknown key is reported and nothing is stored',
    static fn() => $pv->verify($bcId, $pvContact, $pvMissing['id'], $pvConn), 'pix_key_not_found');
$pvById = array_column($pv->list($bcId, $pvContact)['destinations'], null, 'id');
$t->record('payee verify: the unknown key stays unchecked', $pvById[$pvMissing['id']]['verification'] === null, 'unchecked');
$pvStub->canLookup = false;
$pvLookups = $pvStub->lookups;
$bcExpect('payee verify: a provider without pix_key_lookup is unsupported',
    static fn() => $pv->verify($bcId, $pvContact, $pvKey['id'], $pvConn), 'payment_capability_unsupported');
$t->record('payee verify: an unsupported check calls no bank', $pvStub->lookups === $pvLookups, 'lookups ' . $pvStub->lookups);
$pvStub->canLookup = true;

$pvChanged = $pv->update($bcId, $pvContact, $pvKey['id'], ['method' => 'pix_key', 'keyType' => 'cpf', 'pixKey' => '111.444.777-35']);
$t->record('payee verify: changing the key clears the check', $pvChanged['verification'] === null
    && $pvChanged['pixKey'] === '11144477735', 'cleared', $pvChanged);
$pvSame = $pv->update($bcId, $pvContact, $pvOther['id'], ['method' => 'pix_key', 'keyType' => 'email', 'pixKey' => 'OTHER@example.org']);
$t->record('payee verify: saving the same key keeps the check', $pvSame['verification'] !== null, 'kept', $pvSame);

$bcActAs($b);
$bcExpect('payee verify: a viewer cannot check keys', static fn() => $pv->verify($bcId, $pvContact, $pvOther['id'], $pvConn), 'permission_denied');
$bcActAs($a);

// Every change of a destination is in the audit trail, with who did it.
$pvAudit = $fxDb->executeQuery('SELECT action, actor_uid FROM *PREFIX*lf_audit WHERE space_id = ? AND entity = ? AND entity_id = ? ORDER BY id',
    [$bcId, 'payee_destination', $pvKey['id']])->fetchAllAssociative();
$t->record('payee verify: create, prefer, verify and update are audited',
    array_column($pvAudit, 'action') === ['payee_destination.created', 'payee_destination.preferred',
        'payee_destination.verified', 'payee_destination.updated']
    && array_unique(array_column($pvAudit, 'actor_uid')) === [$a], 'audit', $pvAudit);

// Internal reader for payment services and the read-only module API.
$pvPreferred = $pv->preferredDestination($bcId, $pvContact);
$t->record('payee verify: the internal reader returns the preferred destination', $pvPreferred !== null
    && $pvPreferred['id'] === $pvKey['id'] && $pvPreferred['destination']->key === '11144477735', 'preferred');
$pv->archive($bcId, $pvContact, $pvKey['id']);
$t->record('payee verify: an archived preferred destination is no longer used', $pv->preferredDestination($bcId, $pvContact) === null,
    'none');
$pvApi = \OC::$server->get(\OCA\LibreFinance\PublicAPI\FinanceApi::class);
$pvStatus = $pvApi->payeeDestinationStatus($bcId, 'librefinance_banking', [$pvContact, 999999999]);
$t->record('payee verify: module status lists active destinations without a preferred one',
    count($pvStatus['contacts']) === 1 && $pvStatus['contacts'][0]['contactId'] === $pvContact
    && $pvStatus['contacts'][0]['activeCount'] === 2 && $pvStatus['contacts'][0]['preferred'] === null, 'status', $pvStatus);
$pv->setPreferred($bcId, $pvContact, $pvOther['id']);
$bcActAs($b);
$pvMasked = $pvApi->payeeDestinationStatus($bcId, 'librefinance_banking', [$pvContact]);
$t->record('payee verify: a viewer gets the masked preferred destination only',
    $pvMasked['contacts'][0]['preferred']['masked'] === 'o***@example.org'
    && $pvMasked['contacts'][0]['preferred']['verified'] === true
    && $pvMasked['contacts'][0]['preferred']['destination'] === null, 'masked', $pvMasked);
$bcActAs($a);
$pvFull = $pvApi->payeeDestinationStatus($bcId, 'librefinance_banking', [$pvContact]);
$t->record('payee verify: payees.read gets the full preferred destination',
    ($pvFull['contacts'][0]['preferred']['destination']['key'] ?? null) === 'other@example.org', 'full');
