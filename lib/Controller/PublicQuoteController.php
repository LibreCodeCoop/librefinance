<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use DomainException;
use OCA\LibreFinance\Domain\Quotes\QuoteService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\Template\PublicTemplateResponse;
use OCP\IL10N;
use OCP\IRequest;

/**
 * The page a customer opens from a private link: one version of one quote. The link itself is the permission; an unknown,
 * revoked or expired one gives the same page, and repeated guesses are slowed down.
 */
final class PublicQuoteController extends Controller {
    public function __construct(string $appName, IRequest $request, private QuoteService $quotes, private IL10N $l10n) {
        parent::__construct($appName, $request);
    }

    /** @return PublicTemplateResponse<Http::STATUS_OK|Http::STATUS_NOT_FOUND, array{}> */
    #[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
    #[PublicPage]
    #[NoCSRFRequired]
    #[AnonRateLimit(limit: 60, period: 300)]
    #[UserRateLimit(limit: 60, period: 300)]
    #[BruteForceProtection(action: 'librefinance_quote')]
    #[FrontpageRoute(verb: 'GET', url: '/quote/{token}')]
    public function show(string $token): PublicTemplateResponse {
        return $this->page($token);
    }

    /** The form carries the request token of the page, so another site cannot answer for the customer. @return PublicTemplateResponse<Http::STATUS_OK|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array{}> */
    #[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
    #[PublicPage]
    #[AnonRateLimit(limit: 10, period: 300)]
    #[UserRateLimit(limit: 10, period: 300)]
    #[BruteForceProtection(action: 'librefinance_quote')]
    #[FrontpageRoute(verb: 'POST', url: '/quote/{token}')]
    public function answer(string $token, string $answer = '', string $person = '', string $note = ''): PublicTemplateResponse {
        try {
            $this->quotes->publicAnswer($token, $answer, $person, $note);
        } catch (DomainException $e) {
            // A second answer at the same moment lost: the page shows the one that counted.
            return $this->page($token, $e->getMessage() !== 'quote_concurrent_change');
        }
        return $this->page($token);
    }

    private function page(string $token, bool $invalid = false): PublicTemplateResponse {
        $quote = $this->quotes->publicView($token);
        $response = new PublicTemplateResponse($this->appName, 'quote', ['quote' => $quote, 'invalid' => $invalid]);
        $response->setHeaderTitle($quote === null ? $this->l10n->t('Quote') : $quote['issuer']);
        $response->setFooterVisible(false);
        $response->addHeader('Cache-Control', 'private, no-store');
        $response->addHeader('Referrer-Policy', 'no-referrer');
        $response->addHeader('X-Robots-Tag', 'noindex, nofollow');
        if ($quote === null) {
            $response->setStatus(Http::STATUS_NOT_FOUND);
            $response->throttle(['action' => 'librefinance_quote']);
        } elseif ($invalid) {
            $response->setStatus(Http::STATUS_UNPROCESSABLE_ENTITY);
        }
        return $response;
    }
}
