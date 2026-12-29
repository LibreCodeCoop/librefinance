<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

// Asking portal members for their payment details (synthetic only): the workspace setting and who may change it,
// the member's confirmation of a destination (only their own contact's, only usable ones, audited), what the
// portal asks (off, missing, missing_and_confirm, the interval, "not now", workspace members never) and the
// notification sent once per cycle. No bank is called and no real notification app is needed: a recording one
// is registered for this run.
require_once dirname(__DIR__, 5) . '/lib/base.php';
require_once dirname(__DIR__) . '/TestHarness.php';
use LibreFinance\Tests\Integration\TestHarness;
use OCA\LibreFinance\Notification\Notifier;
use OCA\LibreFinance\Service\PayeeDestinationService;
use OCA\LibreFinance\Service\PayeePromptService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Notification\IApp;
use OCP\Notification\IManager;
use OCP\Notification\INotification;

/** Keeps the notifications of this run in memory, keyed by user and object. */
final class LfPayeePromptRecordingApp implements IApp {
    /** @var array<string,list<string>> key => subjects */
    public static array $sent = [];

    private static function key(INotification $n): string {
        return $n->getUser() . '|' . $n->getObjectType() . '|' . $n->getObjectId();
    }

    public function notify(INotification $notification): void {
        self::$sent[self::key($notification)][] = $notification->getSubject();
    }

    public function markProcessed(INotification $notification): void {
        unset(self::$sent[self::key($notification)]);
    }

    public function getCount(INotification $notification): int {
        return count(self::$sent[self::key($notification)] ?? []);
    }
}

$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$tag = bin2hex(random_bytes(4));
$db = \OC::$server->get(IDBConnection::class);
$config = \OC::$server->get(IConfig::class);
$users = \OC::$server->get(IUserManager::class);
$session = \OC::$server->get(IUserSession::class);
$notifications = \OC::$server->get(IManager::class);
$notifications->registerApp(LfPayeePromptRecordingApp::class);
$code = static fn(string $expected): \Closure => static fn(array $r): bool => ($r['error'] ?? null) === $expected;
$audits = static function (int $spaceId, string $entity, int $entityId, string $action) use ($db): array {
    $q = $db->getQueryBuilder();
    $q->select('actor_uid')->from('lf_audit')
        ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
        ->andWhere($q->expr()->eq('entity', $q->createNamedParameter($entity)))
        ->andWhere($q->expr()->eq('entity_id', $q->createNamedParameter($entityId, IQueryBuilder::PARAM_INT)))
        ->andWhere($q->expr()->eq('action', $q->createNamedParameter($action)));
    return array_map('strval', $q->executeQuery()->fetchFirstColumn());
};

$version = static function (int $destinationId) use ($db): int {
    $q = $db->getQueryBuilder();
    $q->select('updated_at')->from('lf_payee_destinations')
        ->where($q->expr()->eq('id', $q->createNamedParameter($destinationId, IQueryBuilder::PARAM_INT)));
    return (int)$q->executeQuery()->fetchOne();
};

// --- the migration ---
$t->record('the prompt settings table exists', $db->tableExists('lf_payee_prompts'), 'schema');
$probe = $db->getQueryBuilder();
$probe->select('user_confirmed_at', 'user_confirmed_by')->from('lf_payee_destinations')->setMaxResults(1);
$probe->executeQuery()->fetchAllAssociative();
$t->record('destinations have the member confirmation columns', true, 'schema');

// --- the setting ---
$id = (int)$t->check('a cooperative', $a, 'POST', '/spaces',
    ['name' => 'Payment prompt ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$base = '/spaces/' . $id;
$setting = $base . '/payment-details-prompt';
$t->check('the setting starts off', $a, 'GET', $setting, null, 200,
    static fn(array $r): bool => $r === ['mode' => 'off', 'intervalMonths' => 0, 'canManage' => true]);
$t->check('an unknown mode is refused', $a, 'PUT', $setting, ['mode' => 'always', 'intervalMonths' => 0], 422,
    $code('invalid_payee_prompt'));
$t->check('an interval over five years is refused', $a, 'PUT', $setting, ['mode' => 'missing_and_confirm',
    'intervalMonths' => 61], 422, $code('invalid_payee_prompt'));
$t->check('a negative interval is refused', $a, 'PUT', $setting, ['mode' => 'missing', 'intervalMonths' => -1], 422,
    $code('invalid_payee_prompt'));
$t->check('someone outside the workspace cannot read it', $b, 'GET', $setting, null, 404, $code('space_not_found'));
$t->check('nor change it', $b, 'PUT', $setting, ['mode' => 'missing', 'intervalMonths' => 0], 404, $code('space_not_found'));
$t->check('make B a viewer', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->check('a viewer does not read payment details settings', $b, 'GET', $setting, null, 403, $code('permission_denied'));
$t->check('make B an operator', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'operator'], 200);
$t->check('an operator reads it but cannot manage it', $b, 'GET', $setting, null, 200,
    static fn(array $r): bool => $r['canManage'] === false && $r['mode'] === 'off');
$t->check('an operator cannot change it', $b, 'PUT', $setting, ['mode' => 'missing', 'intervalMonths' => 0], 403,
    $code('permission_denied'));
$t->check('remove B again', $a, 'DELETE', $base . '/members/' . $b, null, 200);
$t->check('the owner asks for missing details and confirmations every 6 months', $a, 'PUT', $setting,
    ['mode' => 'missing_and_confirm', 'intervalMonths' => 6], 200,
    static fn(array $r): bool => $r === ['mode' => 'missing_and_confirm', 'intervalMonths' => 6, 'canManage' => true]);
$t->check('saving the same again', $a, 'PUT', $setting, ['mode' => 'missing_and_confirm', 'intervalMonths' => 6], 200);
$t->record('a change is audited once, in the name of who changed it',
    $audits($id, 'space', $id, 'space.payee_prompt_changed') === [$a], 'audit');
$t->check('another workspace keeps its own setting', $a, 'GET', '/spaces/' . (int)$t->check('a second workspace', $a,
    'POST', '/spaces', ['name' => 'Payment prompt other ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201)['id']
    . '/payment-details-prompt', null, 200, static fn(array $r): bool => $r['mode'] === 'off');

// --- contacts and their destinations ---
$member = (int)$t->check('a member', $a, 'POST', $base . '/contacts',
    ['name' => 'Cooperada prompt ' . $tag, 'kind' => 'vendor', 'taxId' => '529.982.247-25'], 201)['id'];
$neighbour = (int)$t->check('another member', $a, 'POST', $base . '/contacts',
    ['name' => 'Outro prompt ' . $tag, 'kind' => 'vendor', 'taxId' => '111.444.777-35'], 201)['id'];
$empty = (int)$t->check('a member without payment details', $a, 'POST', $base . '/contacts',
    ['name' => 'Sem dados ' . $tag, 'kind' => 'vendor'], 201)['id'];
$staff = $base . '/contacts/' . $member . '/payment-destinations';
$finance = (int)$t->check('the finance team registers a key', $a, 'POST', $staff,
    ['method' => 'pix_key', 'keyType' => 'cpf', 'pixKey' => '52998224725'], 201,
    static fn(array $r): bool => $r['preferred'] === true && $r['userConfirmedAt'] === null)['id'];
$neighbourKey = (int)$t->check('and a key of the other member', $a, 'POST', $base . '/contacts/' . $neighbour
    . '/payment-destinations', ['method' => 'pix_key', 'keyType' => 'cpf', 'pixKey' => '11144477735'], 201)['id'];

// --- the member confirms (HTTP, portal account B) ---
$mine = '/portal/spaces/' . $id . '/contacts/' . $member . '/payment-destinations';
$t->check('without a grant nothing is confirmed', $b, 'POST', $mine . '/' . $finance . '/confirm', ['updatedAt' => $version($finance)], 404,
    $code('portal_grant_not_found'));
$t->check('grant B the portal of the member', $a, 'POST', $base . '/portal-grants', ['uid' => $b, 'contactId' => $member], 201);
$t->check('another contact\'s destination cannot be confirmed through the granted contact', $b, 'POST',
    $mine . '/' . $neighbourKey . '/confirm', ['updatedAt' => $version($neighbourKey)], 404, $code('payee_destination_not_found'));
$t->check('nor through the other contact', $b, 'POST', '/portal/spaces/' . $id . '/contacts/' . $neighbour
    . '/payment-destinations/' . $neighbourKey . '/confirm', ['updatedAt' => $version($neighbourKey)], 404,
    $code('portal_grant_not_found'));
$sent = $t->check('details the member sends count as confirmed by the member', $b, 'POST', $mine,
    ['method' => 'pix_key', 'keyType' => 'email', 'pixKey' => 'prompt.' . $tag . '@example.org'], 201,
    static fn(array $r): bool => $r['status'] === 'pending' && is_int($r['userConfirmedAt']));
$t->check('details waiting for the finance team cannot be confirmed', $b, 'POST', $mine . '/' . (int)$sent['id'] . '/confirm',
    ['updatedAt' => (int)$sent['updatedAt']], 409, $code('payee_destination_unconfirmed'));
$listed = $t->check('the portal list gives the version the member reviews', $b, 'GET', $mine, null, 200,
    static fn(array $r): bool => is_int($r['destinations'][0]['updatedAt'] ?? null));
$reviewed = (int)array_column($listed['destinations'], 'updatedAt', 'id')[$finance];
$t->check('details changed since they were reviewed are not confirmed', $b, 'POST', $mine . '/' . $finance . '/confirm',
    ['updatedAt' => $reviewed - 1], 409, $code('concurrent_change'));
$t->check('the member confirms the finance team\'s key', $b, 'POST', $mine . '/' . $finance . '/confirm', ['updatedAt' => $reviewed], 200,
    static fn(array $r): bool => $r['id'] === $finance && is_int($r['userConfirmedAt']) && $r['status'] === 'confirmed'
        && !array_key_exists('pixKey', $r));
$t->check('confirming the same version again is fine', $b, 'POST', $mine . '/' . $finance . '/confirm',
    ['updatedAt' => $reviewed], 200, static fn(array $r): bool => $r['updatedAt'] === $reviewed);
$t->record('each confirmation is audited in the member\'s name',
    $audits($id, 'payee_destination', $finance, 'payee_destination.user_confirmed') === [$b, $b], 'audit');
$t->check('the finance team sees who confirmed it', $a, 'GET', $staff, null, 200,
    static function (array $r) use ($finance, $b): bool {
        foreach ($r['destinations'] as $d) {
            if ($d['id'] === $finance) {
                return $d['userConfirmedBy'] === $b && is_int($d['userConfirmedAt']);
            }
        }
        return false;
    });
$t->check('new data from the finance team needs the member again', $a, 'PUT', $staff . '/' . $finance,
    ['method' => 'pix_key', 'keyType' => 'email', 'pixKey' => 'financeiro.' . $tag . '@example.org'], 200,
    static fn(array $r): bool => $r['userConfirmedAt'] === null && $r['userConfirmedBy'] === null);
$t->check('an archived destination cannot be confirmed', $b, 'DELETE', $mine . '/' . (int)$sent['id'], null, 200);
$t->check('confirming it is a conflict', $b, 'POST', $mine . '/' . (int)$sent['id'] . '/confirm',
    ['updatedAt' => $version((int)$sent['id'])], 409,
    $code('payee_destination_archived'));
$until = $t->check('"not now" waits for the next day', $b, 'POST', '/portal/payment-details/postpone', null, 200,
    static fn(array $r): bool => $r['postponedUntil'] > time() && $r['postponedUntil'] <= time() + 86400 + 3600)['postponedUntil'];
$t->check('a postponed account is not asked today', $b, 'GET', '/portal/payment-details/prompt', null, 200,
    static fn(array $r): bool => $r['show'] === false && $r['prompts'] === []);
$config->deleteUserValue($b, 'librefinance', PayeePromptService::POSTPONED_KEY);
$t->check('a finance member is asked nothing', $a, 'GET',
    '/portal/payment-details/prompt', null, 200, static fn(array $r): bool => $r['show'] === false && $r['reason'] === 'none');

// --- what the portal asks (in process, a fresh portal-only account) ---
$uid = 'lf_prompt_' . $tag;
$user = $users->createUser($uid, bin2hex(random_bytes(24)));
if ($user === false || $user === null) {
    throw new RuntimeException('Could not create the synthetic portal account');
}
$prompts = \OC::$server->get(PayeePromptService::class);
$destinations = \OC::$server->get(PayeeDestinationService::class);
$recorded = static function () use ($uid): array {
    return LfPayeePromptRecordingApp::$sent[$uid . '|' . PayeePromptService::NOTIFICATION_OBJECT . '|payment-details'] ?? [];
};
$as = static function (callable $callback) use ($session, $user) {
    $session->setUser($user);
    try {
        return $callback();
    } finally {
        $session->setUser(null);
    }
};
$ask = static fn(): array => $as(static fn(): array => $prompts->prompt());
$reasons = static function (array $r): array {
    $out = [];
    foreach ($r['prompts'] as $p) {
        $out[$p['contactId']] = $p['reason'];
    }
    return $out;
};
try {
    $t->record('an account without a grant is asked nothing', $ask() === ['show' => false, 'reason' => 'none',
        'postponedUntil' => null, 'prompts' => []], 'prompt');
    foreach ([$member, $neighbour, $empty] as $contact) {
        $t->check('grant the fresh account contact ' . $contact, $a, 'POST', $base . '/portal-grants',
            ['uid' => $uid, 'contactId' => $contact], 201);
    }
    $r = $ask();
    $t->record('missing details come first, then the keys never confirmed by the member', $r['show'] === true
        && $r['reason'] === 'missing' && $r['prompts'][0]['contactId'] === $empty
        && $reasons($r) === [$empty => 'missing', $member => 'confirm', $neighbour => 'confirm']
        && $r['prompts'][1]['destinationId'] !== null && !array_key_exists('confirmedAt', $r['prompts'][0]), 'prompt');
    $t->check('only missing details', $a, 'PUT', $setting, ['mode' => 'missing', 'intervalMonths' => 0], 200);
    $t->record('missing mode asks only the contact without details', $reasons($ask()) === [$empty => 'missing'], 'prompt');
    $t->check('off', $a, 'PUT', $setting, ['mode' => 'off', 'intervalMonths' => 0], 200);
    $t->record('off asks nothing', $ask()['show'] === false, 'prompt');
    $t->check('missing and confirm, once', $a, 'PUT', $setting, ['mode' => 'missing_and_confirm', 'intervalMonths' => 0], 200);
    $as(static fn() => $destinations->portalConfirm($id, $member, $finance, $version($finance)));
    $as(static fn() => $destinations->portalConfirm($id, $neighbour, $neighbourKey, $version($neighbourKey)));
    $t->record('confirmed keys are not asked again', $reasons($ask()) === [$empty => 'missing'], 'prompt');
    $refused = null;
    try {
        $as(static fn() => $destinations->portalConfirm((int)$id, $member, $neighbourKey, $version($neighbourKey)));
    } catch (\DomainException $e) {
        $refused = $e->getMessage();
    }
    $t->record('a destination of another granted contact is not confirmed through this one',
        $refused === 'payee_destination_not_found', (string)$refused);
    $old = (new DateTimeImmutable('-7 months'))->getTimestamp();
    $q = $db->getQueryBuilder();
    $q->update('lf_payee_destinations')->set('user_confirmed_at', $q->createNamedParameter($old, IQueryBuilder::PARAM_INT))
        ->where($q->expr()->eq('id', $q->createNamedParameter($finance, IQueryBuilder::PARAM_INT)));
    $q->executeStatement();
    $t->record('with no interval an old confirmation still holds', $reasons($ask()) === [$empty => 'missing'], 'prompt');
    $t->check('confirm again every 6 months', $a, 'PUT', $setting, ['mode' => 'missing_and_confirm', 'intervalMonths' => 6], 200);
    $t->record('a confirmation older than the interval is asked again',
        $reasons($ask()) === [$empty => 'missing', $member => 'confirm'], 'prompt');
    $t->check('every 12 months', $a, 'PUT', $setting, ['mode' => 'missing_and_confirm', 'intervalMonths' => 12], 200);
    $t->record('within the interval it holds', $reasons($ask()) === [$empty => 'missing'], 'prompt');

    // "Not now", workspace members and the notification.
    $postponed = $as(static fn(): array => $prompts->postpone());
    $r = $ask();
    $t->record('not now hides the wizard until the next day', $r['show'] === false && $r['prompts'] === []
        && $r['postponedUntil'] === $postponed['postponedUntil'], 'prompt');
    $prompts->notifyDue();
    $t->record('and no notification is sent meanwhile', $recorded() === [], json_encode($recorded()));
    $config->deleteUserValue($uid, 'librefinance', PayeePromptService::POSTPONED_KEY);
    $prompts->notifyDue();
    $t->record('a portal account asked for details gets one notification',
        $recorded() === ['payee_prompt_missing'], json_encode($recorded()));
    $prompts->notifyDue();
    $t->record('not twice in the same cycle', $recorded() === ['payee_prompt_missing'], json_encode($recorded()));
    $n = $notifications->createNotification();
    $n->setApp('librefinance')->setUser($uid)->setObject(PayeePromptService::NOTIFICATION_OBJECT, 'payment-details')
        ->setSubject('payee_prompt_missing', ['count' => 1])->setDateTime(new DateTime());
    $parsed = \OC::$server->get(Notifier::class)->prepare($n, 'pt_BR');
    $t->record('the notification reads in Portuguese and links to LibreFinance',
        $parsed->getParsedSubject() === 'Complete seus dados de pagamento'
        && str_contains($parsed->getLink(), '/apps/librefinance'), $parsed->getParsedSubject());
    $memberSpace = (int)$t->check('another workspace', $a, 'POST', '/spaces', ['name' => 'Payment prompt member '
        . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
    $t->check('share it with the fresh account', $a, 'POST', '/spaces/' . $memberSpace . '/members',
        ['uid' => $uid, 'role' => 'viewer'], 200);
    $t->record('a workspace member is never asked', $ask()['show'] === false, 'prompt');
    $prompts->notifyDue();
    $t->record('and their notification is withdrawn', $recorded() === [], json_encode($recorded()));
    $t->check('remove the membership', $a, 'DELETE', '/spaces/' . $memberSpace . '/members/' . $uid, null, 200);
    $prompts->notifyDue();
    $t->record('back in the portal, a new cycle notifies again', $recorded() === ['payee_prompt_missing'], json_encode($recorded()));
    $t->check('the workspace stops asking', $a, 'PUT', $setting, ['mode' => 'off', 'intervalMonths' => 0], 200);
    $prompts->notifyDue();
    $t->record('the job withdraws the notification of an account no longer asked', $recorded() === []
        && $config->getUserValue($uid, 'librefinance', PayeePromptService::NOTIFIED_FLAG_KEY, '') === '', json_encode($recorded()));
    $t->check('the workspace asks again', $a, 'PUT', $setting, ['mode' => 'missing_and_confirm', 'intervalMonths' => 12], 200);
    $prompts->notifyDue();
    $t->record('and the job notifies again', $recorded() === ['payee_prompt_missing'], json_encode($recorded()));
    $t->check('the finance team registers a key for the contact without details', $a, 'POST', $base . '/contacts/' . $empty
        . '/payment-destinations', ['method' => 'pix_key', 'keyType' => 'email', 'pixKey' => 'semdados.' . $tag . '@example.org'], 201);
    $r = $ask();
    $t->record('that key is now asked to be confirmed', $reasons($r) === [$empty => 'confirm'] && $r['reason'] === 'confirm', 'prompt');
    $as(static fn() => $destinations->portalConfirm($id, $empty, (int)$r['prompts'][0]['destinationId'],
        $version((int)$r['prompts'][0]['destinationId'])));
    $t->record('everything confirmed: nothing is asked', $ask()['show'] === false, 'prompt');
    $t->record('and opening the portal withdrew the notification', $recorded() === []
        && $config->getUserValue($uid, 'librefinance', PayeePromptService::NOTIFIED_KEY, '') === '', 'notify');
} finally {
    $session->setUser(null);
    $user->delete();
}
$t->finish();
