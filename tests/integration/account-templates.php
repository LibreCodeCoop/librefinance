<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require_once dirname(__DIR__, 4) . '/lib/base.php';
require_once __DIR__ . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;
use OCA\LibreFinance\PublicAPI\AccountSchemeInterface;
use OCA\LibreFinance\PublicAPI\AccountTemplateInterface;
use OCA\LibreFinance\PublicAPI\RegisterAccountSchemesEvent;
use OCA\LibreFinance\PublicAPI\RegisterAccountTemplatesEvent;
use OCA\LibreFinance\Service\AccountMappingService;
use OCA\LibreFinance\Service\LedgerService;

// Templates registered by apps, through the real OCP dispatcher and the real
// services. The synthetic descriptors claim the always-enabled "files" app as
// owner; no app is installed and every listener is removed at the end.
$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$tag = bin2hex(random_bytes(4));
$space = $t->check('create isolated template ledger', $a, 'POST', '/spaces',
    ['name' => 'Synthetic templates ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$id = (int)$space['id'];
$root = '/spaces/' . $id;

$t->check('built-in templates are listed with core as owner', $a, 'GET', $root . '/account-templates', null, 200,
    static function (array $r): bool {
        $ids = array_column($r['templates'], 'id');
        foreach ($r['templates'] as $tpl) {
            if (in_array($tpl['id'], ['starter-business', 'starter-household'], true)
                && ($tpl['appId'] !== 'librefinance' || $tpl['label'] !== null)) {
                return false;
            }
        }
        return array_slice($ids, 0, 2) === ['starter-business', 'starter-household'];
    });
$t->check('built-in preview carries empty nature and mappings', $a, 'POST',
    $root . '/account-templates/starter-household/preview', null, 200,
    static fn (array $r): bool => $r['create'] !== [] && array_filter($r['create'],
        static fn (array $c): bool => $c['nature'] !== null || $c['mappings'] !== []) === []);
$t->check('other user cannot list templates', $b, 'GET', $root . '/account-templates', null, 404);

$scheme = new class implements AccountSchemeInterface {
    public function id(): string { return 'synthetic.ref'; }
    public function appId(): string { return 'files'; }
    public function label(): string { return 'Synthetic referential'; }
    public function isValidCode(string $code): bool { return preg_match('/^9\.\d{2}$/D', $code) === 1; }
    public function describeCode(string $code): ?string { return null; }
};
$template = static fn (string $tid, array $accounts, string $appId = 'files'): AccountTemplateInterface =>
    new class($tid, $accounts, $appId) implements AccountTemplateInterface {
        public function __construct(private string $tid, private array $accounts, private string $appId) {}
        public function id(): string { return $this->tid; }
        public function appId(): string { return $this->appId; }
        public function label(): string { return 'Synthetic chart ' . $this->tid; }
        public function version(): int { return 2; }
        public function accounts(): array { return $this->accounts; }
        public function mappingsValidFrom(): string { return '2026-01-01'; }
    };
$chart = [
    ['code' => 'SYN-ATIVO', 'name' => 'Ativo sintético', 'class' => 'asset', 'kind' => 'group'],
    ['code' => 'SYN-CAIXA', 'name' => 'Caixa sintético', 'class' => 'asset', 'parent' => 'SYN-ATIVO',
        'mappings' => ['synthetic.ref' => '9.01']],
    ['code' => 'SYN-COMP', 'name' => 'Compensação sintética', 'class' => 'asset', 'parent' => 'SYN-ATIVO',
        'nature' => 'memorandum', 'mappings' => ['synthetic.ref' => '9.02']],
];
$templates = [
    $template('synthetic.chart', $chart),
    $template('synthetic.noscheme', [['code' => 'SYN-X', 'name' => 'X', 'class' => 'asset',
        'mappings' => ['synthetic.missing' => '9.01']]]),
    $template('synthetic.badcode', [['code' => 'SYN-Y', 'name' => 'Y', 'class' => 'asset',
        'mappings' => ['synthetic.ref' => 'not-a-code']]]),
    $template('synthetic.off', [['code' => 'SYN-Z', 'name' => 'Z', 'class' => 'asset']], 'librefinance_syntheticgone'),
    $template('starter-business', [['code' => 'SYN-W', 'name' => 'W', 'class' => 'asset']]),
];
$active = true;
$dispatcher = \OC::$server->get(\OCP\EventDispatcher\IEventDispatcher::class);
$listener = static function (\OCP\EventDispatcher\Event $event) use (&$active, $scheme, $templates): void {
    if (!$active) {
        return;
    }
    if ($event instanceof RegisterAccountSchemesEvent) {
        $event->register($scheme);
    }
    if ($event instanceof RegisterAccountTemplatesEvent) {
        foreach ($templates as $tpl) {
            $event->register($tpl);
        }
    }
};
$expectDomain = static function (string $name, callable $fn, string $code) use ($t): void {
    try {
        $fn();
        $t->record($name, false, 'no exception');
    } catch (\DomainException $e) {
        $t->record($name, $e->getMessage() === $code, $e->getMessage());
    }
};
$owner = \OC::$server->get(\OCP\IUserManager::class)->get($a);
if ($owner === null) {
    throw new \RuntimeException('Synthetic owner account not found');
}
\OC::$server->get(\OCP\IUserSession::class)->setUser($owner);
$dispatcher->addListener(RegisterAccountSchemesEvent::class, $listener);
$dispatcher->addListener(RegisterAccountTemplatesEvent::class, $listener);
try {
    $ledger = \OC::$server->get(LedgerService::class);
    $listed = [];
    foreach ($ledger->accountTemplates($id) as $row) {
        $listed[$row['id']] = $row;
    }
    $t->record('registered template is listed with its app and label',
        ($listed['synthetic.chart']['appId'] ?? null) === 'files'
            && ($listed['synthetic.chart']['label'] ?? null) === 'Synthetic chart synthetic.chart'
            && ($listed['synthetic.chart']['version'] ?? null) === 2
            && ($listed['synthetic.chart']['accountCount'] ?? null) === 3
            && ($listed['synthetic.chart']['groupCount'] ?? null) === 1, json_encode($listed['synthetic.chart'] ?? null));
    $t->record('template of a disabled app is not listed', !isset($listed['synthetic.off']), implode(',', array_keys($listed)));
    $t->record('built-in id cannot be shadowed',
        ($listed['starter-business']['appId'] ?? null) === 'librefinance'
            && ($listed['starter-business']['version'] ?? null) === 1, json_encode($listed['starter-business'] ?? null));

    $preview = $ledger->previewAccountTemplate($id, 'synthetic.chart');
    $byCode = array_column($preview['create'], null, 'code');
    $t->record('preview carries nature override and mappings',
        count($preview['create']) === 3
            && $byCode['SYN-COMP']['nature'] === 'memorandum' && $byCode['SYN-CAIXA']['nature'] === null
            && $byCode['SYN-CAIXA']['mappings'] === [['scheme' => 'synthetic.ref', 'code' => '9.01']]
            && $byCode['SYN-ATIVO']['mappings'] === [], json_encode($preview['create']));
    $expectDomain('mapping to a scheme that is not installed is refused',
        static fn () => $ledger->previewAccountTemplate($id, 'synthetic.noscheme'), 'template_scheme_unavailable');
    $expectDomain('mapping code the scheme rejects is refused',
        static fn () => $ledger->previewAccountTemplate($id, 'synthetic.badcode'), 'invalid_account_scheme_code');
    $expectDomain('template of a disabled app cannot be previewed',
        static fn () => $ledger->previewAccountTemplate($id, 'synthetic.off'), 'template_not_found');
    $expectDomain('unconfirmed apply writes nothing',
        static fn () => $ledger->applyAccountTemplate($id, 'synthetic.chart', $preview['digest'], false), 'confirmation_required');

    $applied = $ledger->applyAccountTemplate($id, 'synthetic.chart', $preview['digest'], true);
    $t->record('apply creates accounts and their mappings',
        $applied['created'] === ['SYN-ATIVO', 'SYN-CAIXA', 'SYN-COMP'] && $applied['mapped'] === 2, json_encode($applied));
    $mappingRows = \OC::$server->get(AccountMappingService::class)->list($id, 'synthetic.ref')['mappings'];
    $codes = array_map(static fn (array $m): string => $m['code'] . '@' . $m['validFrom'], $mappingRows);
    sort($codes);
    $t->record('mappings start on the template date', $codes === ['9.01@2026-01-01', '9.02@2026-01-01'], json_encode($mappingRows));

    $replayPreview = $ledger->previewAccountTemplate($id, 'synthetic.chart');
    $replay = $ledger->applyAccountTemplate($id, 'synthetic.chart', $replayPreview['digest'], true);
    $t->record('replay creates nothing and adds no mapping',
        $replay['created'] === [] && $replay['mapped'] === 0 && count($replay['unchanged']) === 3, json_encode($replay));
} finally {
    $active = false;
    if (method_exists($dispatcher, 'removeListener')) {
        $dispatcher->removeListener(RegisterAccountSchemesEvent::class, $listener);
        $dispatcher->removeListener(RegisterAccountTemplatesEvent::class, $listener);
    }
}

$t->check('applied accounts expose the stored nature override', $a, 'GET', $root . '/accounts', null, 200,
    static function (array $r): bool {
        $byCode = array_column($r['accounts'], null, 'code');
        return ($byCode['SYN-COMP']['nature'] ?? null) === 'memorandum'
            && ($byCode['SYN-COMP']['nature_override'] ?? null) === 'memorandum'
            && ($byCode['SYN-CAIXA']['nature'] ?? null) === 'asset'
            && isset($byCode['SYN-CAIXA']) && array_key_exists('nature_override', $byCode['SYN-CAIXA'])
            && $byCode['SYN-CAIXA']['nature_override'] === null;
    });
$t->check('apply of a template not registered in this request is unknown', $a, 'POST',
    $root . '/account-templates/synthetic.chart/apply', ['previewHash' => str_repeat('0', 64), 'confirmed' => true], 422,
    static fn (array $r): bool => ($r['error'] ?? null) === 'template_not_found');
$t->finish();
