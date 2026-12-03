<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);
namespace OCA\LibreFinance\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use DomainException;
use OCA\LibreFinance\Domain\Invoicing\TaxService;
use OCA\LibreFinance\ResponseDefinitions;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceTaxRule from ResponseDefinitions
 * @psalm-import-type LibreFinanceTaxRuleList from ResponseDefinitions
 */
final class TaxController extends Controller {
    public function __construct(string $appName,IRequest $request,private TaxService $service) {
        parent::__construct($appName,$request);
    }
    /**
     * List the tax rules of a workspace, 50 per page
     *
     * @param int $spaceId Workspace identifier
     * @param int $afterId Cursor: only rules with a greater identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceTaxRuleList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Page of tax rules
     * 401: Authentication required
     * 403: Capability invoice.read denied or module disabled
     * 404: Workspace or module not found
     * 422: Invalid cursor
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/tax-rules')]
    public function index(int $spaceId,int $afterId=0):JSONResponse {
        return $this->respond(fn()=> $this->service->list($spaceId,$afterId));
    }
    /**
     * Record a new tax rule revision (rules are immutable once recorded)
     *
     * @param int $spaceId Workspace identifier
     * @param string $code Rule code, 2 to 40 characters (upper-cased)
     * @param string $label Rule label, 1 to 150 characters
     * @param string $country ISO 3166-1 alpha-2 country (upper-cased)
     * @param string $kind Rule kind: vat, sales, withholding or other
     * @param int $rateBps Rate in basis points, 0 to 100000
     * @param bool $inclusive Whether the tax is included in the unit price; not allowed for withholding
     * @param string $validFrom First effective date (YYYY-MM-DD)
     * @param ?string $validThrough Last effective date (YYYY-MM-DD); null means open-ended
     * @param ?string $region Optional region code (upper-cased)
     * @param string $sourceRef Source reference, 1 to 255 characters; the PHP default is empty and an omitted or empty value is rejected with 422 (kept optional in the signature so the legacy error response is preserved)
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceTaxRule, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Tax rule recorded
     * 401: Authentication required
     * 403: Capability invoices.tax.manage denied or module disabled
     * 404: Workspace or module not found
     * 409: Validity period overlaps another revision of the code, or concurrent change
     * 422: Invalid code, label, jurisdiction, kind, rate, dates or source reference
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/tax-rules')]
    public function create(int $spaceId,string $code,string $label,string $country,string $kind,
        int $rateBps,bool $inclusive,string $validFrom,?string $validThrough=null,
        ?string $region=null,string $sourceRef=''):JSONResponse {
        return $this->respond(fn()=>$this->service->create($spaceId,$code,$label,$country,
            $kind,$rateBps,$inclusive,$validFrom,$validThrough,$region,$sourceRef),201);
    }
    private function respond(callable $fn,int $status=200):JSONResponse {
        try {return new JSONResponse($fn(),$status);}
        catch(DomainException $e){
            $code=$e->getMessage();
            return new JSONResponse(['error'=>$code],match($code){
                'space_not_found','module_not_found','tax_rule_not_found'=>404,
                'permission_denied','module_disabled'=>403,
                'tax_period_overlap','tax_concurrent_change'=>409,
                'authentication_required'=>401,
                default=>422,
            });
        }
    }
}
