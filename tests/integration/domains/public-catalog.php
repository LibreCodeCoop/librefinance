<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
require_once dirname(__DIR__, 5) . '/lib/base.php';
require_once dirname(__DIR__) . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;
use OCA\LibreFinance\Controller\PublicCatalogController;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\IAppConfig;
use OCP\IUserManager;
use OCP\Server;

// The public catalog page: what visitors get, what they never get, and that every closed door looks the same.
$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$tag = strtoupper(bin2hex(random_bytes(4)));
$error = static fn(string $code): callable => static fn(array $v): bool => $v === ['error' => $code];
$call = static fn(string $name, string $method, string $path, ?array $data = null, int $status = 200, ?callable $check = null, string $user = 'lfmaintestA'): array =>
    $t->check($name . ' -> ' . $status, $user, $method, $path, $data, $status, $check);
$space = static fn(string $label): string => '/spaces/' . (int)$call('create space ' . $label, 'POST', '/spaces', ['name' => 'INTERNALSPACE ' . $label . ' ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$base = $space('one');
$other = $space('two');
$item = static fn(string $where, string $name, array $more = []): int => (int)$call('create ' . $name, 'POST', $where . '/items', $more + ['sku' => 'SECRETSKU-' . preg_replace('/\W/', '', $name) . '-' . $tag, 'name' => $name,
    'kind' => 'product', 'description' => 'About ' . $name, 'unitPriceMinor' => 771177, 'salePriceMinor' => 123450, 'purchasePriceMinor' => 881188, 'unitLabel' => 'box'], 201)['id'];
$field = $call('a custom field', 'POST', $base . '/custom-fields/item', ['key' => 'supplier_secret', 'label' => 'Supplier secret', 'type' => 'text', 'required' => false, 'visible' => true], 201);
$paper = $item($base, 'Paper<b>', ['customFields' => [(string)$field['id'] => 'SECRETFIELD']]);
$repair = $item($base, 'Repair', ['kind' => 'service', 'salePriceMinor' => null]);
$hidden = $item($base, 'Hiddenitem');
$foreign = $item($other, 'Foreignitem');

// A visitor: no user, no cookies, no app headers.
$root = (string)preg_replace('~/apps/librefinance/api$~', '', rtrim((string)getenv('LF_BASE_URL'), '/'));
$visit = static function (string $url, string $method = 'GET', array $headers = []) use ($root): array {
    $url = $root . (string)preg_replace('~^.*?(/apps/librefinance/)~', '$1', $url);
    $handle = curl_init($url);
    $received = [];
    curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 30,
        CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$received): int {
            [$name, $value] = explode(':', $line, 2) + [1 => ''];
            $received[strtolower(trim($name))] = trim($value);
            return strlen($line);
        }]);
    $body = (string)curl_exec($handle);
    return ['code' => (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'body' => $body, 'headers' => $received];
};
$strip = static fn(string $html): string => (string)preg_replace(['/(?:nonce|data-requesttoken)="[^"]*"/', '/name="initial-state.*?>/s', '~\?v=[^"]*~'], '', $html);
$closed = [];
$gone = static function (string $name, string $url) use ($t, $visit, &$closed, $strip): void {
    $answer = $visit($url);
    $closed[$name] = $strip($answer['body']);
    $t->record($name . ' -> 404', $answer['code'] === 404, 'HTTP ' . $answer['code']);
};

// Off by default, and only managers decide.
$page = $base . '/catalog-page';
$call('nothing exists at first', 'GET', $page, null, 200, static fn(array $v): bool => $v['saved'] === false && $v['enabled'] === false && $v['url'] === null && $v['items'] === [] && $v['allowed'] === true);
$call('no link to replace', 'POST', $page . '/link', null, 404, $error('catalog_link_not_found'));
$settings = ['enabled' => false, 'title' => 'Synthetic shop', 'contactKind' => 'email', 'contactValue' => 'sales@example.org', 'showPrices' => false, 'logoCompanyId' => null];
$save = static fn(string $name, array $more = [], int $status = 200, ?callable $check = null, string $user = 'lfmaintestA', ?string $where = null): array => $call($name, 'PUT', $where ?? $page, $more + $settings, $status, $check, $user);
$save('a name is needed', ['title' => ' '], 422, $error('invalid_catalog_title'));
$save('a script is not a contact', ['contactKind' => 'website', 'contactValue' => 'javascript:alert(1)'], 422, $error('invalid_catalog_contact'));
$save('a company that does not exist', ['logoCompanyId' => 999999], 404, $error('company_not_found'));
$save('save it turned off', [], 200, static fn(array $v): bool => $v['saved'] === true && $v['url'] === null);
$t->check('add an operator', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'operator'], 200);
$call('an operator does not see the link', 'GET', $page, null, 403, null, $b);
$save('an operator does not change the page', [], 403, null, $b);
$call('an operator does not publish', 'PUT', $page . '/items/' . $paper, ['published' => true], 403, null, $b);
$call('an operator does not revoke', 'DELETE', $page . '/link', null, 403, null, $b);
$call('an operator does not set an image', 'POST', $base . '/items/' . $paper . '/logo', ['imageBase64' => 'AAAA'], 403, null, $b);
$t->check('remove the operator', $a, 'DELETE', $base . '/members/' . $b, null, 200);
foreach ([['GET', ''], ['PUT', ''], ['POST', '/link'], ['DELETE', '/link'], ['PUT', '/items/' . $paper]] as [$method, $sub]) {
    $call('an outsider: ' . $method . ' ' . $sub, $method, $page . $sub, $method === 'PUT' ? ['published' => true] + $settings : null, 404, $error('space_not_found'), $b);
}

// Publishing.
$url = (string)$save('turn it on', ['enabled' => true], 200, static fn(array $v): bool => $v['enabled'] === true && preg_match('~/catalog/[A-Za-z0-9]{32}$~', $v['url']) === 1)['url'];
$empty = $visit($url);
$t->record('an empty page is public', $empty['code'] === 200 && str_contains($empty['body'], 'Synthetic shop') && !str_contains($empty['body'], 'Repair'), 'HTTP ' . $empty['code']);
$publish = static fn(int $id, bool $on, int $status = 200, ?callable $check = null, ?string $where = null): array => $call(($on ? 'publish ' : 'unpublish ') . $id, 'PUT', ($where ?? $page) . '/items/' . $id, ['published' => $on], $status, $check);
$publish($paper, true, 200, static fn(array $v): bool => array_column($v['items'], 'name') === ['Paper<b>']);
$publish($paper, true, 200, static fn(array $v): bool => count($v['items']) === 1);
$publish($repair, true);
$publish($foreign, true, 404, $error('item_not_found'));

// What a visitor gets.
$secrets = ['SECRETSKU', 'SECRETFIELD', 'Supplier secret', 'INTERNALSPACE', 'Hiddenitem', 'Foreignitem', '881188', '8.811', '8,811', '771177', '7.711', '7,711', $tag, $a,
    'spaceId', '/spaces/', 'api/', 'itemId'];
$never = static function (string $name, array $answer) use ($t, $secrets): void {
    // The request token and the settings of the server page are Nextcloud's, for any public page.
    $content = (string)preg_replace(['~^.*?<div id="content"~s', '~</main>.*$~s'], '', $answer['body']);
    $found = array_values(array_filter($secrets, static fn(string $secret): bool => str_contains($content, $secret)));
    $t->record($name . ': nothing private', $answer['code'] === 200 && $content !== '' && $found === [], json_encode($found));
};
$open = $visit($url);
$never('the page', $open);
$t->record('it shows the published items', str_contains($open['body'], 'Paper&lt;b&gt;') && !str_contains($open['body'], 'Paper<b>') && str_contains($open['body'], 'About Repair')
    && str_contains($open['body'], 'mailto:sales@example.org') && !str_contains($open['body'], '1,234.50') && !str_contains($open['body'], '1.234,50'), 'HTTP ' . $open['code']);
$t->record('no script of the app', !str_contains($open['body'], '/librefinance/js/'), 'scripts');
$t->record('not kept and not indexed', str_contains($open['headers']['cache-control'] ?? '', 'no-store') && str_contains($open['headers']['x-robots-tag'] ?? '', 'noindex'),
    json_encode([$open['headers']['cache-control'] ?? '', $open['headers']['x-robots-tag'] ?? '']));
$save('show the prices', ['enabled' => true, 'showPrices' => true]);
$priced = $visit($url, 'GET', ['Accept-Language: pt-BR']);
$never('the page with prices', $priced);
$t->record('only the sale price, in the language of the visitor', str_contains($priced['body'], '1.234,50') && str_contains($priced['body'], 'Produtos e serviços'), 'pt_BR');
$t->record('and in English', str_contains($visit($url, 'GET', ['Accept-Language: en'])['body'], '1,234.50'), 'en');
$names = static function (string $query) use ($visit, $url): array {
    preg_match_all('~<h2>([^<]*)</h2>~', $visit($url . $query)['body'], $found);
    return $found[1];
};
$t->record('search in the name and the description', $names('?q=repair') === ['Repair'] && $names('?q=about') === ['Paper&lt;b&gt;', 'Repair'], json_encode($names('?q=about')));
$t->record('a search never finds a hidden field', $names('?q=SECRETSKU') === [] && $names('?q=SECRETFIELD') === [] && $names('?q=Hiddenitem') === [] && $names('?q=%25') === [], 'none');
$t->record('filter by kind', $names('?kind=service') === ['Repair'] && $names('?kind=product') === ['Paper&lt;b&gt;'] && count($names('?kind=x')) === 2, 'kinds');
$t->record('odd values are not errors', $visit($url . '?page=-5&q=%FF&kind=%00')['code'] === 200 && $names('?page=99') === [], '200');
foreach (['POST', 'PUT', 'DELETE'] as $method) {
    $t->record('read-only: ' . $method, in_array($visit($url, $method)['code'], [404, 405], true), $method);
}

// Images.
$png = static function (): string {
    $image = imagecreatetruecolor(6, 4);
    ob_start();
    imagepng($image);
    $bytes = (string)ob_get_clean();
    $text = "Comment\0SECRETPLACE";
    $chunk = pack('N', strlen($text)) . 'tEXt' . $text . pack('N', crc32('tEXt' . $text));
    return substr($bytes, 0, 33) . $chunk . substr($bytes, 33);
};
$call('not an image', 'POST', $base . '/items/' . $paper . '/logo', ['imageBase64' => base64_encode('<svg/>')], 422, $error('invalid_item_logo'));
$call('an image for the item', 'POST', $base . '/items/' . $paper . '/logo', ['imageBase64' => base64_encode($png())], 200, static fn(array $v): bool => is_int($v['logoVersion']));
$call('and for one not published', 'POST', $base . '/items/' . $hidden . '/logo', ['imageBase64' => base64_encode($png())]);
$call('an item of another workspace', 'POST', $base . '/items/' . $foreign . '/logo', ['imageBase64' => base64_encode($png())], 404, $error('item_not_found'));
$call('an outsider does not read it', 'GET', $base . '/items/' . $paper . '/logo', null, 404, null, $b);
$images = static function () use ($visit, $url): array {
    preg_match_all('~<img src="([^"]+/catalog/[^"]+)"~', $visit($url)['body'], $found);
    return $found[1];
};
$address = $images()[0] ?? '';
$picture = $visit($address);
$t->record('the image is public, without its metadata', $picture['code'] === 200 && str_starts_with($picture['headers']['content-type'] ?? '', 'image/png') && !str_contains($picture['body'], 'SECRETPLACE')
    && str_contains($picture['headers']['cache-control'] ?? '', 'no-store') && ($picture['headers']['x-content-type-options'] ?? '') === 'nosniff', 'HTTP ' . $picture['code'] . ' ' . $address);
$t->record('its address has no internal number', preg_match('~/images/[A-Za-z0-9]{16}$~', $address) === 1, $address);
$gone('no logo chosen', $url . '/logo');
$company = (int)$call('a company', 'POST', $base . '/companies', ['legalName' => 'INTERNALSPACE company', 'country' => 'BR'], 201)['id'];
$save('a company without a logo', ['logoCompanyId' => $company], 404, $error('company_not_found'));
$call('its logo', 'POST', $base . '/companies/' . $company . '/logo', ['imageBase64' => base64_encode($png())]);
$save('show the logo', ['enabled' => true, 'showPrices' => true, 'logoCompanyId' => $company]);
$logo = $visit($url . '/logo');
$t->record('the logo is public, without its metadata', $logo['code'] === 200 && !str_contains($logo['body'], 'SECRETPLACE'), 'HTTP ' . $logo['code']);
$never('the page with images', $visit($url));

// The preview is for managers only.
$t->record('a visitor has no preview', $visit('/apps/librefinance' . $base . '/catalog-preview')['code'] !== 200, 'closed');

// Everything closed looks the same, and closes at once.
$publish($paper, false);
$gone('image of an unpublished item', $address);
$t->record('the item left the page', $names('') === ['Repair'], json_encode($names('')));
$publish($paper, true);
$gone('its old address after publishing again', $address);
$address = $images()[1] ?? '';
$call('make the item inactive', 'PUT', $base . '/items/' . $paper, ['sku' => 'SECRETSKU-Paper-' . $tag, 'name' => 'Paper<b>', 'kind' => 'product', 'description' => 'About', 'unitPriceMinor' => 1, 'active' => false]);
$gone('image of an inactive item', $address);
$t->record('an inactive item is not shown', $names('') === ['Repair'], json_encode($names('')));
$publish($paper, true, 409, $error('catalog_item_inactive'));
$save('turn the page off', ['enabled' => false], 200, static fn(array $v): bool => $v['enabled'] === false && $v['url'] !== null);
$gone('a page turned off', $url);
$gone('the logo of a page turned off', $url . '/logo');
$save('turn it on again', ['enabled' => true, 'logoCompanyId' => $company], 200, static fn(array $v): bool => $v['url'] === $url);
$new = (string)$call('replace the link', 'POST', $page . '/link', null, 200, static fn(array $v): bool => $v['url'] !== $url && $v['enabled'] === true)['url'];
$gone('the replaced link', $url);
$t->record('the new link opens', $visit($new)['code'] === 200, 'HTTP 200');
$gone('another letter case', (string)preg_replace_callback('~[^/]+$~', static fn(array $m): string => strtr($m[0], implode('', [...range('a', 'z'), ...range('A', 'Z')]), implode('', [...range('A', 'Z'), ...range('a', 'z')])), $new));

// The administrator's rules for public links.
$config = Server::get(IAppConfig::class);
$rules = ['links not allowed' => ['shareapi_allow_links' => 'no'], 'sharing not allowed' => ['shareapi_enabled' => 'no'],
    'links need an end date' => ['shareapi_default_expire_date' => 'yes', 'shareapi_enforce_expire_date' => 'yes'],
    'links need a password' => ['shareapi_enable_link_password_by_default' => true, 'shareapi_enforce_links_password' => true]];
foreach ($rules as $name => $values) {
    $kept = array_filter(array_combine(array_keys($values), array_map(static fn(string $key): ?string => $config->hasKey('core', $key, null)
        ? $config->getValueMixed('core', $key) : null, array_keys($values))), static fn(?string $value): bool => $value !== null);
    foreach ($values as $key => $value) {
        is_bool($value) ? $config->setValueBool('core', $key, $value) : $config->setValueString('core', $key, $value);
    }
    sleep(4); // The web server may keep the configuration for 3 seconds.
    try {
        $gone('administrator: ' . $name, $new);
        $call('the manager is told', 'GET', $page, null, 200, static fn(array $v): bool => $v['allowed'] === false);
        $save('it cannot be turned on', ['enabled' => true], 409, $error('catalog_links_not_allowed'));
    } finally {
        foreach ($values as $key => $value) {
            if (!isset($kept[$key])) {
                $config->deleteKey('core', $key);
            } elseif (is_bool($value)) {
                $config->setValueBool('core', $key, in_array($kept[$key], ['1', 'true', 'yes'], true));
            } else {
                $config->setValueString('core', $key, $kept[$key]);
            }
        }
    }
}
$publisher = Server::get(IUserManager::class)->get($a);
$publisher->setEnabled(false);
sleep(4);
try {
    $gone('the person who published was disabled', $new);
} finally {
    $publisher->setEnabled(true);
}
sleep(4);
$t->record('and opens again', $visit($new)['code'] === 200, 'HTTP 200');

$call('revoke the link', 'DELETE', $page . '/link', null, 200, static fn(array $v): bool => $v['url'] === null && $v['enabled'] === false);
$gone('the revoked link', $new);
$last = (string)$save('a revoked page gets another link', ['enabled' => true], 200, static fn(array $v): bool => $v['url'] !== null && $v['url'] !== $new)['url'];
$call('archive the workspace', 'POST', $base . '/archive', []);
$gone('a page of an archived workspace', $last);
$gone('a link nobody made', '/apps/librefinance/catalog/' . str_repeat('A', 32));
$gone('not even a link', '/apps/librefinance/catalog/x');
$t->record('every closed door gives the same answer', count(array_unique($closed)) === 1, count(array_unique($closed)) . ' different of ' . count($closed));

// The labs of the project turn these limits off, so the declaration is what can be checked here.
foreach (['show', 'logo', 'image'] as $method) {
    $attributes = array_map(static fn(ReflectionAttribute $attribute): string => $attribute->getName(), (new ReflectionMethod(PublicCatalogController::class, $method))->getAttributes());
    $t->record('limits of ' . $method, array_diff([PublicPage::class, AnonRateLimit::class, UserRateLimit::class, BruteForceProtection::class], $attributes) === [], implode(',', $attributes));
}
$t->finish();
