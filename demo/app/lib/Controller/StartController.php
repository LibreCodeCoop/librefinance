<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceDemo\Controller;

use OCA\LibreFinanceDemo\AppInfo\Application;
use OCA\LibreFinanceDemo\Service\VisitorService;
use OCP\App\IAppManager;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\Attribute\UseSession;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;
use Throwable;

final class StartController extends Controller {
    public function __construct(
        IRequest $request,
        private VisitorService $visitors,
        private IAppManager $apps,
        private IURLGenerator $urls,
        private IUserSession $session,
        private LoggerInterface $logger,
    ) {
        parent::__construct(Application::APP_ID, $request);
    }

    #[PublicPage]
    #[NoCSRFRequired]
    #[FrontpageRoute(verb: 'GET', url: '/')]
    public function index(): TemplateResponse {
        return $this->page($this->visitors->isFull() ? 'full' : '');
    }

    /** The proxy sends visitors here only while this answers 200. */
    #[PublicPage]
    #[NoCSRFRequired]
    #[FrontpageRoute(verb: 'GET', url: '/ready')]
    public function ready(): DataResponse {
        return new DataResponse([], $this->visitors->isOpen() ? Http::STATUS_OK : Http::STATUS_SERVICE_UNAVAILABLE);
    }

    #[PublicPage]
    #[NoAdminRequired]
    #[UseSession]
    #[AnonRateLimit(limit: 5, period: 3600)]
    #[FrontpageRoute(verb: 'POST', url: '/start')]
    public function start(): TemplateResponse|RedirectResponse {
        if (!$this->session->isLoggedIn()) {
            if ($this->visitors->isFull()) {
                return $this->page('full', Http::STATUS_SERVICE_UNAVAILABLE);
            }
            try {
                $this->visitors->start($this->request);
            } catch (Throwable $e) {
                $this->logger->error('The demo could not start a visit', ['exception' => $e]);
                return $this->page('failed', Http::STATUS_INTERNAL_SERVER_ERROR);
            }
        }
        return new RedirectResponse($this->urls->linkToRoute('librefinance.page.index'));
    }

    private function page(string $problem, int $status = Http::STATUS_OK): TemplateResponse {
        return new TemplateResponse(Application::APP_ID, 'start', ['problem' => $problem,
            'version' => $this->apps->getAppVersion('librefinance'),
            'action' => $this->urls->linkToRoute('librefinance_demo.start.start'),
        ], TemplateResponse::RENDER_AS_GUEST, $status);
    }
}
