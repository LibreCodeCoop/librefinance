<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Catalog;

use DomainException;
use OCA\LibreFinance\Service\AccessService;
use OCA\LibreFinance\Service\LogoStore;
use OCA\LibreFinance\Service\WriteService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\Security\ISecureRandom;
use OCP\Share\IManager;

/**
 * The public catalog page of a workspace (docs/PUBLIC-CATALOG.md).
 *
 * Two sides that never mix: managers change the page through their role, and visitors, who have no role, only read
 * through visit(), visitItems() and visitImage(). A visitor's request names a link, never a workspace or an item.
 */
class PublicCatalogService {
    public const PAGE = 24;
    private const TOKEN = '/^[A-Za-z0-9]{32}$/D';

    public function __construct(private IDBConnection $db, private AccessService $access, private WriteService $write, private LogoStore $images,
        private ISecureRandom $random, private IURLGenerator $urls, private IUserManager $users, private IManager $shares) {}

    /** @return array<string,mixed> */
    public function settings(int $spaceId): array {
        $this->access->requireRole($spaceId, 'manager');
        return $this->describe($spaceId);
    }

    /** @return array<string,mixed> */
    public function save(int $spaceId, bool $enabled, string $title, string $contactKind, string $contactValue, bool $showPrices, ?int $logoCompanyId): array {
        $this->access->requireRole($spaceId, 'manager');
        $title = PublicPageRules::title($title);
        $contact = PublicPageRules::contact($contactKind, $contactValue);
        if ($logoCompanyId !== null && $this->logoCompany($spaceId, $logoCompanyId) === null) {
            throw new DomainException('company_not_found');
        }
        $uid = $this->access->uid();
        if ($enabled && !$this->allowed($spaceId, $uid)) {
            throw new DomainException('catalog_links_not_allowed');
        }
        $this->start($spaceId, $title, $uid);
        $values = ['enabled' => $enabled, 'title' => $title, 'contact_kind' => $contactKind, 'contact_value' => $contact, 'show_prices' => $showPrices,
            'logo_company_id' => $logoCompanyId, 'published_by' => $uid, 'updated_at' => time()];
        if ($enabled && $this->page($spaceId)['token'] === null) {
            $values['token'] = $this->token();
        }
        $this->write->update('lfcat_pages', $values, ['space_id' => $spaceId]);
        $this->audit($spaceId, $enabled ? 'catalog_page.saved_on' : 'catalog_page.saved_off', $spaceId);
        return $this->describe($spaceId);
    }

    /** A new link; the previous one stops at once. @return array<string,mixed> */
    public function replaceLink(int $spaceId): array {
        $this->access->requireRole($spaceId, 'manager');
        if (($this->page($spaceId)['token'] ?? null) === null) {
            throw new DomainException('catalog_link_not_found');
        }
        $this->write->update('lfcat_pages', ['token' => $this->token(), 'updated_at' => time()], ['space_id' => $spaceId]);
        $this->audit($spaceId, 'catalog_page.link_replaced', $spaceId);
        return $this->describe($spaceId);
    }

    /** No link and no page until someone turns it on again, with another link. @return array<string,mixed> */
    public function revokeLink(int $spaceId): array {
        $this->access->requireRole($spaceId, 'manager');
        if ($this->page($spaceId) !== null) {
            $this->write->update('lfcat_pages', ['token' => null, 'enabled' => false, 'updated_at' => time()], ['space_id' => $spaceId]);
            $this->audit($spaceId, 'catalog_page.link_revoked', $spaceId);
        }
        return $this->describe($spaceId);
    }

    /** @return array<string,mixed> */
    public function publish(int $spaceId, int $itemId, bool $published): array {
        $this->access->requireRole($spaceId, 'manager');
        $item = $this->requireItem($spaceId, $itemId);
        if ($published && !(bool)$item['active']) {
            throw new DomainException('catalog_item_inactive');
        }
        if ($published) {
            $added = $this->db->insertIgnoreConflict('lfcat_items', ['item_id' => $itemId, 'space_id' => $spaceId,
                'public_ref' => $this->random->generate(16, ISecureRandom::CHAR_ALPHANUMERIC), 'published_by' => $this->access->uid(), 'published_at' => time()]);
        } else {
            $q = $this->db->getQueryBuilder();
            $added = $q->delete('lfcat_items')->where($q->expr()->eq('item_id', $q->createNamedParameter($itemId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))->executeStatement();
        }
        if ($added > 0) {
            $this->audit($spaceId, $published ? 'item.published' : 'item.unpublished', $itemId, 'item');
        }
        return $this->describe($spaceId);
    }

    /** @return array{itemId:int,logoVersion:?int} */
    public function saveImage(int $spaceId, int $itemId, string $imageBase64): array {
        $this->access->requireRole($spaceId, 'manager');
        $this->requireItem($spaceId, $itemId);
        $version = $this->images->save(LogoStore::ITEM, $spaceId, $itemId, $imageBase64);
        $this->write->update('lf_items', ['logo_version' => $version], ['id' => $itemId, 'space_id' => $spaceId]);
        $this->audit($spaceId, 'item.logo_updated', $itemId, 'item');
        return ['itemId' => $itemId, 'logoVersion' => $version];
    }

    /** @return array{itemId:int,logoVersion:?int} */
    public function removeImage(int $spaceId, int $itemId): array {
        $this->access->requireRole($spaceId, 'manager');
        $this->requireItem($spaceId, $itemId);
        $this->write->update('lf_items', ['logo_version' => null], ['id' => $itemId, 'space_id' => $spaceId]);
        $this->images->delete(LogoStore::ITEM, $spaceId, $itemId);
        $this->audit($spaceId, 'item.logo_removed', $itemId, 'item');
        return ['itemId' => $itemId, 'logoVersion' => null];
    }

    /** @return array{content:string,mime:string} */
    public function image(int $spaceId, int $itemId): array {
        $this->access->requireFinancialCapability($spaceId, 'items.read');
        if ($this->requireItem($spaceId, $itemId)['logo_version'] === null) {
            throw new DomainException('item_logo_not_found');
        }
        return $this->images->read(LogoStore::ITEM, $spaceId, $itemId);
    }

    /** The page as a visitor would see it, for a manager, before it is turned on. @return array<string,mixed> */
    public function preview(int $spaceId, string $search, string $kind, int $number): array {
        $this->access->requireRole($spaceId, 'manager');
        $page = $this->page($spaceId) ?? throw new DomainException('catalog_page_not_found');
        return $this->content($page, $search, $kind, $number);
    }

    /** What a visitor with this link sees; null for any link that does not open a page now. @return ?array<string,mixed> */
    public function visit(string $token, string $search, string $kind, int $number): ?array {
        $page = $this->open($token);
        return $page === null ? null : $this->content($page, $search, $kind, $number);
    }

    /** The image of a published item, or the logo when no item is named. @return ?array{content:string,mime:string} */
    public function visitImage(string $token, ?string $ref): ?array {
        $page = $this->open($token);
        if ($page === null) {
            return null;
        }
        $spaceId = (int)$page['space_id'];
        try {
            if ($ref === null) {
                $companyId = $this->logoCompany($spaceId, (int)$page['logo_company_id']);
                $image = $companyId === null ? null : $this->images->read(LogoStore::COMPANY, $spaceId, $companyId);
            } else {
                $q = $this->published($spaceId)->select('i.id');
                $q->andWhere($q->expr()->eq('c.public_ref', $q->createNamedParameter($ref)))->andWhere($q->expr()->isNotNull('i.logo_version'));
                $id = $q->executeQuery()->fetchOne();
                $image = $id === false ? null : $this->images->read(LogoStore::ITEM, $spaceId, (int)$id);
            }
            return $image === null ? null : ['content' => PublicImage::redraw($image['content'], $image['mime']), 'mime' => $image['mime']];
        } catch (DomainException) {
            return null;
        }
    }

    /**
     * The page this link opens now: turned on, in a workspace in use, and allowed by the administrator for the
     * person who published it. Every other link gets the same null.
     *
     * @return ?array<string,mixed>
     */
    private function open(string $token): ?array {
        if (preg_match(self::TOKEN, $token) !== 1) {
            return null;
        }
        $q = $this->db->getQueryBuilder();
        $q->select('p.*')->from('lfcat_pages', 'p')->innerJoin('p', 'lf_spaces', 's', $q->expr()->eq('s.id', 'p.space_id'))
            ->where($q->expr()->eq('p.token', $q->createNamedParameter($token)))
            ->andWhere($q->expr()->eq('p.enabled', $q->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)))
            ->andWhere($q->expr()->eq('s.archived', $q->createNamedParameter(false, IQueryBuilder::PARAM_BOOL)));
        $page = $q->executeQuery()->fetchAssociative();
        // Some databases compare text without case.
        return $page !== false && hash_equals((string)$page['token'], $token) && $this->allowed((int)$page['space_id'], (string)$page['published_by']) ? $page : null;
    }

    /**
     * The administrator's rules for public links, as they apply to the person who publishes. A page has no password
     * and no end date, so it is not available where links must have one. Nor in a hosted environment, whose access
     * can be suspended by rules this page does not know.
     */
    private function allowed(int $spaceId, string $uid): bool {
        $user = $this->users->get($uid);
        if ($user === null || !$user->isEnabled() || !$this->shares->shareApiEnabled() || !$this->shares->shareApiAllowLinks($user)
            || $this->shares->shareApiLinkEnforcePassword(false) || $this->shares->shareApiLinkDefaultExpireDateEnforced()) {
            return false;
        }
        $q = $this->db->getQueryBuilder();
        $q->select('space_id')->from('lf_environment_spaces')->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        return $q->executeQuery()->fetchOne() === false;
    }

    /**
     * @param array<string,mixed> $page
     * @return array<string,mixed>
     */
    private function content(array $page, string $search, string $kind, int $number): array {
        $spaceId = (int)$page['space_id'];
        $search = PublicPageRules::search($search);
        $kind = in_array($kind, ['product', 'service'], true) ? $kind : '';
        $number = max(1, min($number, 1000));
        $q = $this->published($spaceId);
        $q->select('c.public_ref', 'i.id', 'i.name', 'i.kind', 'i.description', 'i.unit_label', 'i.sale_price_minor', 'i.currency', 'i.logo_version')
            ->orderBy('i.name', 'ASC')->addOrderBy('i.id', 'ASC')->setFirstResult(($number - 1) * self::PAGE)->setMaxResults(self::PAGE + 1);
        if ($kind !== '') {
            $q->andWhere($q->expr()->eq('i.kind', $q->createNamedParameter($kind)));
        }
        if ($search !== '') {
            // Only the texts a visitor reads: a search that matched a hidden field would reveal it.
            $like = $q->createNamedParameter('%' . $this->db->escapeLikeParameter($search) . '%');
            $q->andWhere($q->expr()->orX($q->expr()->iLike('i.name', $like), $q->expr()->iLike('i.description', $like)));
        }
        $rows = $q->executeQuery()->fetchAllAssociative();
        $items = [];
        foreach (array_slice($rows, 0, self::PAGE) as $row) {
            $items[(int)$row['id']] = PublicPageRules::item($row, (bool)$page['show_prices']);
        }
        return ['title' => (string)$page['title'], 'contact' => $page['contact_value'] === null ? null
                : ['label' => (string)$page['contact_value'], 'link' => PublicPageRules::contactLink((string)$page['contact_kind'], (string)$page['contact_value'])],
            'logoCompanyId' => $this->logoCompany($spaceId, (int)$page['logo_company_id']), 'items' => $items, 'search' => $search, 'kind' => $kind,
            'number' => $number, 'more' => count($rows) > self::PAGE];
    }

    /** Active items someone published in this workspace. */
    private function published(int $spaceId): IQueryBuilder {
        $q = $this->db->getQueryBuilder();
        $q->from('lfcat_items', 'c')->innerJoin('c', 'lf_items', 'i', $q->expr()->andX($q->expr()->eq('i.id', 'c.item_id'), $q->expr()->eq('i.space_id', 'c.space_id')))
            ->where($q->expr()->eq('c.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('i.active', $q->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)));
        return $q;
    }

    /** @return array<string,mixed> */
    private function describe(int $spaceId): array {
        $page = $this->page($spaceId);
        $token = $page['token'] ?? null;
        $q = $this->db->getQueryBuilder();
        $q->select('i.id', 'i.name', 'i.kind', 'i.active', 'i.sale_price_minor', 'i.logo_version')->from('lfcat_items', 'c')
            ->innerJoin('c', 'lf_items', 'i', $q->expr()->andX($q->expr()->eq('i.id', 'c.item_id'), $q->expr()->eq('i.space_id', 'c.space_id')))
            ->where($q->expr()->eq('c.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))->orderBy('i.name', 'ASC')->addOrderBy('i.id', 'ASC');
        return ['saved' => $page !== null, 'enabled' => (bool)($page['enabled'] ?? false),
            'url' => $token === null ? null : $this->urls->linkToRouteAbsolute('librefinance.publiccatalog.show', ['token' => $token]),
            'title' => (string)($page['title'] ?? ''), 'contactKind' => (string)($page['contact_kind'] ?? 'none'), 'contactValue' => (string)($page['contact_value'] ?? ''),
            'showPrices' => (bool)($page['show_prices'] ?? false), 'logoCompanyId' => ($page['logo_company_id'] ?? null) === null ? null : (int)$page['logo_company_id'],
            'allowed' => $this->allowed($spaceId, (string)($page !== null && (bool)$page['enabled'] ? $page['published_by'] : $this->access->uid())),
            'items' => array_map(static fn(array $row): array => ['id' => (int)$row['id'], 'name' => (string)$row['name'], 'kind' => (string)$row['kind'],
                'active' => (bool)$row['active'], 'hasSalePrice' => $row['sale_price_minor'] !== null,
                'logoVersion' => $row['logo_version'] === null ? null : (int)$row['logo_version']], $q->executeQuery()->fetchAllAssociative())];
    }

    /** @return ?array<string,mixed> */
    private function page(int $spaceId): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfcat_pages')->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $page = $q->executeQuery()->fetchAssociative();
        return $page === false ? null : $page;
    }

    private function start(int $spaceId, string $title, string $uid): void {
        $this->db->insertIgnoreConflict('lfcat_pages', ['space_id' => $spaceId, 'enabled' => 0, 'title' => $title, 'contact_kind' => 'none', 'show_prices' => 0,
            'published_by' => $uid, 'updated_at' => time()]);
    }

    /** The company whose logo the page shows: of this workspace, in use and with a logo. */
    private function logoCompany(int $spaceId, int $companyId): ?int {
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('lf_companies')->where($q->expr()->eq('id', $q->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('active', $q->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)))->andWhere($q->expr()->isNotNull('logo_version'));
        $id = $q->executeQuery()->fetchOne();
        return $id === false ? null : (int)$id;
    }

    /** @return array<string,mixed> */
    private function requireItem(int $spaceId, int $itemId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('active', 'logo_version')->from('lf_items')->where($q->expr()->eq('id', $q->createNamedParameter($itemId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $item = $q->executeQuery()->fetchAssociative();
        return $item === false ? throw new DomainException('item_not_found') : $item;
    }

    private function token(): string {
        return $this->random->generate(32, ISecureRandom::CHAR_ALPHANUMERIC);
    }

    private function audit(int $spaceId, string $action, int $id, string $entity = 'space'): void {
        $this->write->insert('lf_audit', ['space_id' => $spaceId, 'actor_uid' => $this->access->uid(), 'action' => $action, 'entity' => $entity,
            'entity_id' => $id, 'occurred_at' => time()]);
    }
}
