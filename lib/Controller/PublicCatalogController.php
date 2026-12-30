<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use DomainException;
use OCA\LibreFinance\Domain\Catalog\PublicCatalogService;
use OCA\LibreFinance\Domain\Catalog\PublicPageRules;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\NotFoundResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Http\Template\PublicTemplateResponse;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;

/**
 * The public catalog page. It is HTML made on the server: a visitor gets no script of the app and no data beyond
 * what is written on the page. Every link that opens nothing gets the same answer.
 */
#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
final class PublicCatalogController extends Controller {
    private const THROTTLE = 'librefinance_catalog';

    public function __construct(string $appName, IRequest $request, private PublicCatalogService $catalog, private IURLGenerator $urls, private IL10N $l) {
        parent::__construct($appName, $request);
    }

    #[PublicPage]
    #[NoCSRFRequired]
    #[AnonRateLimit(limit: 60, period: 60)]
    #[UserRateLimit(limit: 60, period: 60)]
    #[BruteForceProtection(action: self::THROTTLE)]
    #[FrontpageRoute(verb: 'GET', url: '/catalog/{token}')]
    public function show(string $token, string $q = '', string $kind = '', int $page = 1): Response {
        $content = $this->catalog->visit($token, $q, $kind, $page);
        if ($content === null) {
            return $this->unknown();
        }
        $image = fn(?string $ref): string => $ref === null ? $this->urls->linkToRoute('librefinance.publiccatalog.logo', ['token' => $token])
            : $this->urls->linkToRoute('librefinance.publiccatalog.image', ['token' => $token, 'ref' => $ref]);
        return $this->page($content, $this->urls->linkToRoute('librefinance.publiccatalog.show', ['token' => $token]),
            $content['logoCompanyId'] === null ? null : $image(null), static fn(int $id, array $item): string => $image($item['ref']), false);
    }

    #[PublicPage]
    #[NoCSRFRequired]
    #[AnonRateLimit(limit: 300, period: 60)]
    #[UserRateLimit(limit: 300, period: 60)]
    #[BruteForceProtection(action: self::THROTTLE)]
    #[FrontpageRoute(verb: 'GET', url: '/catalog/{token}/logo')]
    public function logo(string $token): Response {
        return $this->picture($this->catalog->visitImage($token, null));
    }

    #[PublicPage]
    #[NoCSRFRequired]
    #[AnonRateLimit(limit: 300, period: 60)]
    #[UserRateLimit(limit: 300, period: 60)]
    #[BruteForceProtection(action: self::THROTTLE)]
    #[FrontpageRoute(verb: 'GET', url: '/catalog/{token}/images/{ref}')]
    public function image(string $token, string $ref): Response {
        return $this->picture($this->catalog->visitImage($token, $ref));
    }

    /** The page as it would be, for a manager of the workspace, even while it is turned off. */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    #[FrontpageRoute(verb: 'GET', url: '/spaces/{spaceId}/catalog-preview')]
    public function preview(int $spaceId, string $q = '', string $kind = '', int $page = 1): Response {
        try {
            $content = $this->catalog->preview($spaceId, $q, $kind, $page);
        } catch (DomainException) {
            return new NotFoundResponse();
        }
        $api = $this->urls->linkToRoute('librefinance.page.index') . 'api/spaces/' . $spaceId;
        return $this->page($content, $this->urls->linkToRoute('librefinance.publiccatalog.preview', ['spaceId' => $spaceId]),
            $content['logoCompanyId'] === null ? null : $api . '/companies/' . $content['logoCompanyId'] . '/logo',
            static fn(int $id, array $item): string => $api . '/items/' . $id . '/logo', true);
    }

    /**
     * @param array<string,mixed> $content
     * @param callable(int,array<string,mixed>):string $image
     */
    private function page(array $content, string $address, ?string $logo, callable $image, bool $preview): Response {
        $items = [];
        foreach ($content['items'] as $id => $item) {
            // The internal identifier ends here: the page only gets the address of the image.
            $items[] = ['name' => $item['name'], 'kind' => $item['kind'], 'description' => $item['description'], 'unit' => $item['unit'],
                'price' => $item['priceMinor'] === null ? null : PublicPageRules::price($item['priceMinor'], $item['currency'], $this->l->getLocaleCode()),
                'image' => $item['hasImage'] ? $image($id, $item) : null];
        }
        $response = new PublicTemplateResponse($this->appName, 'catalog', ['items' => $items, 'logo' => $logo, 'address' => $address, 'preview' => $preview]
            + array_diff_key($content, ['logoCompanyId' => 1]));
        $response->setHeaderTitle($content['title']);
        $response->setFooterVisible(false);
        return $response;
    }

    /** @param ?array{content:string,mime:string} $image */
    private function picture(?array $image): Response {
        // No cache: an image has to disappear with its item.
        return $image === null ? $this->unknown() : new DataDisplayResponse($image['content'], Http::STATUS_OK,
            ['Content-Type' => $image['mime'], 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function unknown(): Response {
        $response = new NotFoundResponse();
        $response->throttle();
        return $response;
    }
}
