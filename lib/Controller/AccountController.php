<?php

/*
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\LibreFinance\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;

use OCA\LibreFinance\Service\LedgerService;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

final class AccountController extends ApiController {
    public function __construct(string $appName, IRequest $request, private LedgerService $ledger) {
        parent::__construct($appName, $request);
    }

    /**
     * @NoAdminRequired
     */
    #[\OCP\AppFramework\Http\Attribute\NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/accounts')]
    public function index(int $spaceId): JSONResponse {
        return $this->respond(fn() => ['accounts' => $this->ledger->accounts($spaceId)]);
    }

    /**
     * @NoAdminRequired
     */
    #[\OCP\AppFramework\Http\Attribute\NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/accounts')]
    public function create(int $spaceId, string $code, string $name, string $class, bool $isBank = false, array $bankDetails = [], string $kind = 'leaf', mixed $parentId = null): JSONResponse {
        return $this->respond(fn() => $this->ledger->createAccount($spaceId, $code, $name, $class, $isBank, true, $bankDetails, $kind, self::parentId($parentId)), 201);
    }

    /** Untyped parameters avoid framework coercion of 1.9 or "2abc" into a valid id. */
    private static function parentId(mixed $value): ?int {
        if ($value === null || is_int($value)) {
            return $value;
        }
        throw new \DomainException('invalid_parent');
    }

    #[\OCP\AppFramework\Http\Attribute\NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/accounts/{accountId}/kind')]
    public function setKind(int $spaceId, int $accountId, string $kind): JSONResponse {
        return $this->respond(fn() => $this->ledger->setAccountKind($spaceId, $accountId, $kind));
    }

    #[\OCP\AppFramework\Http\Attribute\NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/accounts/{accountId}/parent')]
    public function move(int $spaceId, int $accountId, mixed $parentId = null): JSONResponse {
        return $this->respond(fn() => $this->ledger->moveAccount($spaceId, $accountId, self::parentId($parentId)));
    }

    #[\OCP\AppFramework\Http\Attribute\NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/account-templates')]
    public function templates(int $spaceId): JSONResponse {
        return $this->respond(fn() => ['templates' => $this->ledger->accountTemplates($spaceId)]);
    }

    #[\OCP\AppFramework\Http\Attribute\NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/account-templates/{templateId}/preview')]
    public function previewTemplate(int $spaceId, string $templateId): JSONResponse {
        return $this->respond(fn() => $this->ledger->previewAccountTemplate($spaceId, $templateId));
    }

    #[\OCP\AppFramework\Http\Attribute\NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/account-templates/{templateId}/apply')]
    public function applyTemplate(int $spaceId, string $templateId, string $previewHash, mixed $confirmed = false): JSONResponse {
        // Untyped on purpose: the framework would coerce "false"/"0"/"abc" to a bool
        // before validation. Only the JSON literal true confirms.
        return $this->respond(fn() => $this->ledger->applyAccountTemplate($spaceId, $templateId, $previewHash, $confirmed === true));
    }

    #[\OCP\AppFramework\Http\Attribute\NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/accounts/{accountId}')]
    public function update(int $spaceId, int $accountId, string $name, bool $active = true, array $bankDetails = []): JSONResponse {
        return $this->respond(fn() => $this->ledger->updateAccount($spaceId, $accountId, $name, $active, $bankDetails));
    }

    #[\OCP\AppFramework\Http\Attribute\NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/accounts/{accountId}/deletion')]
    public function deletionPreview(int $spaceId, int $accountId): JSONResponse {
        return $this->respond(fn() => $this->ledger->accountDeletionPreview($spaceId, $accountId));
    }

    #[\OCP\AppFramework\Http\Attribute\NoAdminRequired]
    #[FrontpageRoute(verb: 'DELETE', url: '/api/spaces/{spaceId}/accounts/{accountId}')]
    public function delete(int $spaceId, int $accountId): JSONResponse {
        return $this->respond(fn() => $this->ledger->deleteAccount($spaceId, $accountId));
    }
}
