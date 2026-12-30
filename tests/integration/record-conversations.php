<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require_once dirname(__DIR__, 4) . '/lib/base.php';
require_once __DIR__ . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;
use OCA\LibreFinance\Service\ConversationService;
use OCP\Collaboration\Reference\IReference;
use OCP\Collaboration\Reference\IReferenceManager;
use OCP\Talk\IBroker;
use OCP\Talk\IConversation;
use OCP\Talk\IConversationOptions;

/** The public Talk interface of Nextcloud, without Talk. */
final class SyntheticTalk implements IBroker {
    /** @var list<array{name:string,people:list<string>}> */
    public array $created = [];
    public bool $allowed = true;
    public function hasBackend(): bool { return true; }
    public function newConversationOptions(): IConversationOptions { throw new \LogicException('not used'); }
    public function createConversation(string $name, array $moderators, ?IConversationOptions $options = null): IConversation {
        $this->created[] = ['name' => $name, 'people' => array_map(static fn(\OCP\IUser $u): string => $u->getUID(), $moderators)];
        return new class(count($this->created)) implements IConversation {
            public function __construct(private int $n) {}
            public function getId(): string { return 'synthetic' . $this->n; }
            public function getAbsoluteUrl(): string { return 'https://cloud.example.org/call/synthetic' . $this->n; }
        };
    }
    public function deleteConversation(string $id): void {}
    public function isAllowedToCreateConversations(): bool { return $this->allowed; }
    public function isEnabledForUser(): bool { return $this->allowed; }
}

$t = new TestHarness();
[$a, $b] = ['lfmaintestA', 'lfmaintestB'];
$server = \OC::$server;
$server->get(\OCP\App\IAppManager::class)->loadApp('librefinance');
$session = $server->get(\OCP\IUserSession::class);
$users = $server->get(\OCP\IUserManager::class);
$talk = new SyntheticTalk();
$service = new ConversationService($server->get(\OCA\LibreFinance\Service\RecordService::class), $server->get(\OCA\LibreFinance\Service\AccessService::class),
    $server->get(\OCA\LibreFinance\Service\BusinessClock::class), $server->get(\OCP\IDBConnection::class), $talk, $users, $server->get(\OCP\L10N\IFactory::class));
$as = static function (string $uid, callable $work) use ($session, $users): mixed {
    $session->setUser($users->get($uid));
    try { return $work(); } catch (\DomainException $e) { return $e->getMessage(); } finally { $session->setUser(null); }
};
$tag = strtoupper(bin2hex(random_bytes(5)));
$space = (int)$t->check('create an isolated workspace', $a, 'POST', '/spaces', ['name' => 'Records ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$other = (int)$t->check('create another workspace', $a, 'POST', '/spaces', ['name' => 'Other ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$base = "/spaces/{$space}";
foreach (['librefinance_invoicing', 'librefinance_obligations'] as $module) {
    $t->check("enable $module", $a, 'PUT', $base . '/modules/' . $module, ['enabled' => true], 200);
}
$contact = (int)$t->check('create a contact', $a, 'POST', $base . '/contacts', ['name' => 'Synthetic Secret Name', 'kind' => 'both'], 201)['id'];
$invoice = (int)$t->checkModule('draft an invoice', $a, 'librefinance_invoicing', 'POST', $base . '/invoices',
    ['number' => 'RL-' . $tag, 'kind' => 'invoice', 'contactId' => $contact, 'issueOn' => '2026-11-20', 'dueOn' => '2099-12-20', 'country' => 'BR',
        'lines' => [['description' => 'Synthetic service', 'quantity' => 1, 'unitPriceMinor' => 765432]]], 201)['id'];
$payable = (int)$t->checkModule('create a payable', $a, 'librefinance_obligations', 'POST', $base . '/obligations',
    ['kind' => 'payable', 'description' => 'Synthetic Secret Rent', 'amountMinor' => 765432, 'issuedOn' => '2020-01-01', 'dueOn' => '2020-01-10',
        'reference' => 'RP-' . $tag, 'contactId' => $contact], 201)['id'];
$record = 'invoice-' . $invoice;
$path = $base . '/records/' . $record;

// One record, over HTTP.
$data = $t->check('read the record', $a, 'GET', $path, null, 200, static fn(array $v): bool => $v['number'] === 'RL-' . $tag && $v['status'] === 'draft');
$t->record('it has no amount or name', !str_contains(json_encode($data), 'Secret') && !str_contains(json_encode($data), '765432'), json_encode($data));
$t->check('a late payable is overdue', $a, 'GET', $base . '/records/obligation-' . $payable, null, 200,
    static fn(array $v): bool => $v['kind'] === 'payable' && $v['status'] === 'overdue');
$t->check('an outsider cannot read it', $b, 'GET', $path, null, 404);
$t->check('an outsider cannot list conversations', $b, 'GET', $path . '/conversations', null, 404);
$t->check('an outsider cannot start one', $b, 'POST', $path . '/conversations', ['people' => [$a]], 404);
$t->check('the record is not in another workspace', $a, 'GET', "/spaces/{$other}/records/{$record}", null, 404);
$t->check('an unknown type is not a record', $a, 'GET', $base . '/records/journal-1', null, 404);
$t->check('without Talk only the link is offered', $a, 'GET', $path . '/conversations', null, 200,
    static fn(array $v): bool => $v['canStart'] === false && $v['conversations'] === [] && str_contains($v['url'], 'record=' . $record));
$t->check('without Talk a conversation cannot start', $a, 'POST', $path . '/conversations', ['people' => [$b]], 422);

// Conversations.
$t->record('a person without access cannot be chosen', $as($a, fn() => $service->start($space, $record, [$b])) === 'invalid_conversation_people', 'refused');
$t->record('nor an unknown person, with the same answer', $as($a, fn() => $service->start($space, $record, ['nobody-' . $tag])) === 'invalid_conversation_people', 'refused');
$t->record('nor nobody', $as($a, fn() => $service->start($space, $record, [])) === 'invalid_conversation_people', 'refused');
$t->record('nothing was created in Talk', $talk->created === [], (string)count($talk->created));
$t->check('add a viewer', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$started = $as($a, fn() => $service->start($space, $record, [$b, $a, $b]));
$t->record('a conversation starts with each person once', count($started['conversations'] ?? []) === 1 && $talk->created[0]['people'] === [$a, $b]
    && str_contains($talk->created[0]['name'], 'RL-' . $tag) && !str_contains($talk->created[0]['name'], 'Secret'), json_encode($talk->created));
$t->record('a chosen person sees it', count($as($b, fn() => $service->list($space, $record))['conversations']) === 1, 'listed');
$id = $started['conversations'][0]['id'];
$t->record('only who started it can remove the link', $as($b, fn() => $service->unlink($space, $record, $id)) === 'record_not_found', 'refused');
$talk->allowed = false;
$t->record('a person who may not use Talk cannot start one', $as($a, fn() => $service->start($space, $record, [$b])) === 'talk_unavailable', 'refused');
$talk->allowed = true;

// Previews of links, through the reference manager of Nextcloud.
$references = $server->get(IReferenceManager::class);
$preview = static fn(string $uid, string $url): ?IReference => $as($uid, fn() => $references->resolveReference($url));
// As this process knows the address of the server.
$url = $as($a, fn() => $server->get(\OCA\LibreFinance\Service\RecordService::class)->read($space, $record))['url'];
$seen = $preview($a, $url);
$t->record('a member sees the preview', $seen?->getAccessible() === true && str_contains($seen->getTitle(), 'RL-' . $tag), (string)$seen?->getTitle());
$t->record('the preview has no amount or name', !str_contains(json_encode($seen), 'Secret') && !str_contains(json_encode($seen), '7654') && !str_contains(json_encode($seen), '7.654'), (string)$seen?->getDescription());
$t->record('the viewer sees it too', $preview($b, $url)?->getAccessible() === true, 'accessible');
$t->checkModule('issue the invoice', $a, 'librefinance_invoicing', 'POST', $base . "/invoices/$invoice/issue", null, 200);
$t->record('a change is in the next preview', $preview($a, $url)?->getDescription() !== $seen?->getDescription(), (string)$preview($a, $url)?->getDescription());
$t->check('remove the viewer', $a, 'DELETE', $base . '/members/' . $b, null, 200);
$lost = $preview($b, $url);
$t->record('without access there is no preview, even with one in cache', $lost?->getAccessible() === false && !str_contains(json_encode($lost), $tag), json_encode($lost));
$t->record('nor a list of conversations', $as($b, fn() => $service->list($space, $record)) === 'space_not_found', 'refused');
$guest = $references->resolveReference($url, true);
$t->record('a guest gets nothing of the record', !str_contains(json_encode($guest), $tag), 'public');
$t->record('the link can be removed by who started it', $as($a, fn() => $service->unlink($space, $record, $id))['conversations'] === [], 'removed');
$t->finish();
