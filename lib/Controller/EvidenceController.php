<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use DomainException;
use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\EvidenceService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\StrictCookiesRequired;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;

/**
 * Versioned (v1) financial evidence contract. Every operation enforces the
 * workspace capability. Link and download additionally require native read
 * access to the file node. Read returns full metadata only with that access;
 * a caller with the read capability but without it receives the redacted
 * unavailable reference (200). Neither a file ID nor a share link alone
 * grants access. Revoke requires only its capability, so an authorized actor
 * can revoke a reference whose file is unavailable, deleted or unshared; it
 * reveals nothing about the file. No response carries content except the
 * explicit download route.
 *
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceFrameworkMessage from ResponseDefinitions
 * @psalm-import-type LibreFinanceEvidence from ResponseDefinitions
 * @psalm-import-type LibreFinanceEvidenceRevoked from ResponseDefinitions
 * @psalm-import-type LibreFinanceEvidenceRedacted from ResponseDefinitions
 * @psalm-import-type LibreFinanceEvidencePreviewItem from ResponseDefinitions
 * @psalm-import-type LibreFinanceEvidenceConfirmItem from ResponseDefinitions
 * @psalm-import-type LibreFinanceEvidencePreview from ResponseDefinitions
 * @psalm-import-type LibreFinanceEvidenceConfirm from ResponseDefinitions
 * @psalm-import-type LibreFinanceEvidenceList from ResponseDefinitions
 */
final class EvidenceController extends ApiController {
    public function __construct(string $appName, IRequest $request,
        private EvidenceService $evidence) {
        parent::__construct($appName, $request);
    }

    /**
     * Link one observed file version as immutable evidence of an explicit subject
     *
     * @param int $spaceId Workspace identifier
     * @param int $fileId Nextcloud file identifier the actor can read. Resource limits on a JSON number literal, each answered with 422 invalid_evidence_reference before normalization: more than 100000 integer-part digits, more than 100000 fractional digits after trailing fractional zeros are trimmed (excess trailing zeros are trimmed first and do not count), or an exponent of magnitude above 100000
     * @param string $subjectType Consumer-defined subject type (bounded token)
     * @param string $subjectId Consumer-defined subject identifier (bounded token)
     * @param string $kind original or derivative
     * @param ?string $derivativeId For a derivative, the evidenceId (not a file ID) of an active original in the same workspace with the same subjectType and subjectId; the actor also needs native read access to that original file, otherwise the link is rejected with 404 evidence_not_found
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceEvidence|LibreFinanceEvidenceRedacted, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED, LibreFinanceFrameworkMessage|LibreFinanceError, array{}>|JSONResponse<Http::STATUS_FORBIDDEN, LibreFinanceFrameworkMessage|LibreFinanceError, array{}>|JSONResponse<Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Evidence linked; the SHA-256 and version were computed by the server. If native file access or the active state can no longer be confirmed after the commit, only the redacted core is returned (the link still exists; do not retry)
     * 401: Authentication required; for JSON clients an unauthenticated request is rejected by the Nextcloud security middleware before the action runs, with the framework's JSON `message` rather than the LibreFinanceError `error` field. An unauthenticated HTML client (Accept: text/html) is redirected to login instead
     * 403: Capability evidence.link denied
     * 404: Workspace, file or original evidence not found or not readable
     * 422: Invalid reference or file too large
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/evidence/v1/spaces/{spaceId}/evidence')]
    public function link($spaceId, $fileId, $subjectType, $subjectId,
        $kind = 'original', $derivativeId = null): JSONResponse {
        // Body parameters are deliberately untyped at the method boundary: the dispatcher
        // casts only int, bool and float, so a typed ?string would raise a TypeError for an
        // array before this body runs. Everything is validated here instead and rejected
        // with the same JSON error as other invalid input; the service is never reached.
        // The dispatcher applies settype() to the parameter named "@param int" in the PHPDoc,
        // so "7abc" or an array would already be a plausible integer here. Validate the raw
        // request value instead; the coerced parameter is never trusted. A JSON body must
        // carry a real positive integer. Only a form-encoded or query request, where every
        // value arrives as a string, may also use a canonical decimal string.
        if (($bad = $this->malformedSpace($spaceId)) !== null) {
            return $bad;
        }
        if ($this->unsupportedJsonType()) {
            return $this->failure(new DomainException('invalid_request'));
        }
        $json = $this->isJsonBody();
        $params = $this->request->getParams();
        // The framework matches the JSON media type case-sensitively, while media types are
        // case-insensitive (Application/JSON). Every JSON request is therefore decoded here,
        // from the body only, so both spellings behave alike and a query value never
        // suppresses or completes the body.
        if ($json) {
            // A JSON request takes every link field and default from its own body: the merged
            // request parameters also carry query keys, which must never fill a field the body
            // omitted. A malformed or non-object body is rejected, never completed from the query.
            $body = (string)file_get_contents('php://input');
            // Decoded once in associative mode (object mode would reject a nested member such as
            // the ignored spaceId carrying a "\u0000" property name). A JSON object is told apart
            // from the list [1] by its first non-whitespace character, so {"0":1} stays an object
            // with an undeclared member (rejected by the allowlist below) and arrays are rejected.
            $decoded = json_decode($body, true);
            if (!is_array($decoded) || ltrim($body, " \t\r\n")[0] !== '{') {
                return $this->failure(new DomainException('invalid_evidence_reference'));
            }
            // The published body is closed (additionalProperties false): an unknown member such
            // as sha256 is a validation error, never silently ignored. The route's own name
            // spaceId is the one tolerated member; it is ignored and the URL workspace wins.
            if (array_diff(array_keys($decoded),
                ['fileId', 'subjectType', 'subjectId', 'kind', 'derivativeId', 'spaceId']) !== []) {
                return $this->failure(new DomainException('invalid_request'));
            }
            $params = $decoded;
            $subjectType = $decoded['subjectType'] ?? null;
            $subjectId = $decoded['subjectId'] ?? null;
            $kind = array_key_exists('kind', $decoded) ? $decoded['kind'] : 'original';
            $derivativeId = $decoded['derivativeId'] ?? null;
        }
        $raw = $params['fileId'] ?? null;
        // JSON Schema treats 7.0 as an integer and PHP decodes it as a float: accept an
        // integral float only when the conversion is exact (no rounding, no overflow). Any
        // exactly representable value below 2**63 qualifies, so 9007199254740992 and
        // 9007199254740992.0 are treated alike. The decoded float has already lost precision
        // for 7.0000000000000001, so the original JSON literal must be an exact integral form
        // (digits, optional ".0...") that denotes the same integer.
        // The exact value comes from the raw literal by decimal arithmetic, never from the
        // rounded float: 9007199254740993.0 is the exact ID 9007199254740993, 7.0000000000000001
        // is fractional and 2**63 is out of range (all checked before any cast).
        if (is_float($raw) && ($exact = $this->literalFileId()) !== null && $exact >= 1) {
            $raw = $exact;
        }
        $valid = (is_int($raw) && $raw > 0)
            || (!$json && is_string($raw) && preg_match('/^[1-9][0-9]{0,18}$/D', $raw) === 1
                && (string)(int)$raw === $raw);
        if (!$valid) {
            return $this->failure(new DomainException('invalid_evidence_reference'));
        }
        // The dispatcher substitutes the default for an explicit JSON null: the default
        // applies only when the key is absent, so a supplied non-string kind is rejected.
        if (array_key_exists('kind', $params) && !is_string($params['kind'])) {
            return $this->failure(new DomainException('invalid_request'));
        }
        if (!$this->stringOrNull($subjectType) || !$this->stringOrNull($subjectId)
            || !is_string($kind) || !$this->stringOrNull($derivativeId)) {
            return $this->failure(new DomainException('invalid_request'));
        }
        // A missing subject is rejected by the service as an empty token.
        return $this->run(fn(): array => $this->evidence->link($spaceId, (int)$raw,
            $subjectType ?? '', $subjectId ?? '', $kind, $derivativeId), Http::STATUS_CREATED);
    }

    /**
     * Preview a bulk link of explicit file IDs without writing anything
     *
     * @param int $spaceId Workspace identifier
     * @param non-empty-list<LibreFinanceEvidencePreviewItem> $items One to 50 explicit pairs of a Nextcloud file ID and a subject; matching never uses file names
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceEvidencePreview, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED, LibreFinanceFrameworkMessage|LibreFinanceError, array{}>|JSONResponse<Http::STATUS_FORBIDDEN, LibreFinanceFrameworkMessage|LibreFinanceError, array{}>|JSONResponse<Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Each entry is ok, missing, ambiguous or unavailable, with the expected-revision token (version and SHA-256) of an ok entry and the workspace revision; no file name, path or content is ever returned
     * 401: Authentication required; for JSON clients an unauthenticated request is rejected by the Nextcloud security middleware before the action runs, with the framework's JSON `message` rather than the LibreFinanceError `error` field. An unauthenticated HTML client (Accept: text/html) is redirected to login instead
     * 403: Capability evidence.link denied
     * 404: Workspace not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/evidence/v1/spaces/{spaceId}/evidence/preview')]
    public function preview($spaceId, $items): JSONResponse {
        if (($bad = $this->malformedSpace($spaceId)) !== null) {
            return $bad;
        }
        return $this->run(fn(): array => $this->evidence->preview($spaceId, $this->bulkInput('items', $items)));
    }

    /**
     * Confirm the exact accepted links of a previewed bulk request
     *
     * @param int $spaceId Workspace identifier
     * @param string $workspaceRevision Workspace revision returned by the preview
     * @param non-empty-list<LibreFinanceEvidenceConfirmItem> $items One to 50 accepted pairs with the expected-revision token of the preview
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceEvidenceConfirm, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED, LibreFinanceFrameworkMessage|LibreFinanceError, array{}>|JSONResponse<Http::STATUS_FORBIDDEN, LibreFinanceFrameworkMessage|LibreFinanceError, array{}>|JSONResponse<Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Per-item result; each accepted pair is reported as linked or refused (for example evidence_link_failed); links committed earlier in the batch stay committed, and an exact replay returns linked without a second write only while it still passes the current preflight (a file changed since the first confirmation gives 409 evidence_stale_revision; list the saved references to learn whether a lost first response committed)
     * 401: Authentication required; for JSON clients an unauthenticated request is rejected by the Nextcloud security middleware before the action runs, with the framework's JSON `message` rather than the LibreFinanceError `error` field. An unauthenticated HTML client (Accept: text/html) is redirected to login instead
     * 403: Capability evidence.link denied
     * 404: Workspace or a file not found or not readable; nothing was linked
     * 409: Stale workspace revision or changed file version (evidence_stale_workspace, evidence_stale_revision), including a change detected before the first write; nothing was linked
     * 422: Invalid request or ambiguous selection
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/evidence/v1/spaces/{spaceId}/evidence/confirm')]
    public function confirm($spaceId, $workspaceRevision, $items): JSONResponse {
        if (($bad = $this->malformedSpace($spaceId)) !== null) {
            return $bad;
        }
        // A JSON body supplies both required fields itself: the revision is never taken from the
        // query or the merged parameters when the body omits it.
        if (!$this->isJsonBody()) {
            // JSON-only contract: refused before any revision comparison, so the code never
            // depends on the submitted revision.
            return $this->failure(new DomainException('invalid_evidence_reference'));
        }
        $decoded = $this->strictJsonBody();
        $workspaceRevision = is_array($decoded) ? ($decoded['workspaceRevision'] ?? null) : null;
        if (!is_string($workspaceRevision)) {
            return $this->failure(new DomainException('invalid_request'));
        }
        return $this->run(fn(): array => $this->evidence->confirm($spaceId, $workspaceRevision,
            $this->bulkInput('items', $items)));
    }

    /**
     * List the evidence references of one explicit subject
     *
     * @param int $spaceId Workspace identifier
     * @param string $subjectType Subject type (required, with subjectId)
     * @param string $subjectId Subject identifier (required, with subjectType)
     * @param int<1, 50>|null $limit Page size, 1 to 50 (default 50)
     * @param int|null $beforeId Cursor: the nextCursor of the previous page; the list is newest first
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceEvidenceList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED, LibreFinanceFrameworkMessage|LibreFinanceError, array{}>|JSONResponse<Http::STATUS_FORBIDDEN, LibreFinanceFrameworkMessage|LibreFinanceError, array{}>|JSONResponse<Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: One page (at most 50, newest first) of the subject's references with hasMore and nextCursor; each entry is the stored metadata only with native access to the file and an active reference (status unverified: no content is hashed here, use the single read for the exact status), otherwise the redacted core; never content
     * 401: Authentication required; for JSON clients an unauthenticated request is rejected by the Nextcloud security middleware before the action runs, with the framework's JSON `message` rather than the LibreFinanceError `error` field. An unauthenticated HTML client (Accept: text/html) is redirected to login instead
     * 403: Capability evidence.read denied
     * 404: Workspace not found
     * 422: Invalid request or missing subject
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/evidence/v1/spaces/{spaceId}/evidence')]
    public function index($spaceId, $subjectType, $subjectId, $limit = null, $beforeId = null): JSONResponse {
        if (($bad = $this->malformedSpace($spaceId)) !== null) {
            return $bad;
        }
        try {
            [$subjectType, $subjectId] = $this->subjectPair();
        } catch (DomainException $e) {
            return $this->failure($e);
        }
        // Paging parameters come from the query only, as canonical decimal integers.
        try {
            $pageSize = $this->pagingValue('limit');
            $cursor = $this->pagingValue('beforeId');
        } catch (DomainException $e) {
            return $this->failure($e);
        }
        return $this->run(fn(): array => $this->evidence->listForSubject($spaceId, $subjectType, $subjectId,
            $pageSize, $cursor));
    }

    /** A paging query value (raw query only): absent is null; otherwise a canonical positive decimal integer. */
    private function pagingValue(string $name): ?int {
        $raw = $this->queryValues([$name])[$name] ?? null;
        if ($raw === null) {
            return null;
        }
        if (preg_match('/^[1-9][0-9]{0,17}$/D', $raw) !== 1) {
            throw new DomainException('invalid_evidence_reference');
        }
        return (int)$raw;
    }

    /**
     * Read the bounded metadata and explicit status of one evidence reference
     *
     * @param int $spaceId Workspace identifier
     * @param string $evidenceId Evidence identifier
     * @param string|null $subjectType Optional expected subject type (requires subjectId)
     * @param string|null $subjectId Optional expected subject identifier (requires subjectType)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceEvidence|LibreFinanceEvidenceRedacted, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED, LibreFinanceFrameworkMessage|LibreFinanceError, array{}>|JSONResponse<Http::STATUS_FORBIDDEN, LibreFinanceFrameworkMessage|LibreFinanceError, array{}>|JSONResponse<Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Metadata and status available or unavailable; never file content. File ID, version, hash and subject are omitted unless the actor also has native access to the file and the reference is active
     * 401: Authentication required; for JSON clients an unauthenticated request is rejected by the Nextcloud security middleware before the action runs, with the framework's JSON `message` rather than the LibreFinanceError `error` field. An unauthenticated HTML client (Accept: text/html) is redirected to login instead
     * 403: Capability evidence.read denied
     * 404: Workspace or evidence not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/evidence/v1/spaces/{spaceId}/evidence/{evidenceId}')]
    public function read($spaceId, $evidenceId, $subjectType = null, $subjectId = null): JSONResponse {
        if (($bad = $this->malformedSpace($spaceId)) !== null) {
            return $bad;
        }
        // Subject filters are validated only from the query by subjectPair(): the merged
        // arguments may carry body values that must not reject a valid query pair.
        if (!is_string($evidenceId)) {
            return $this->failure(new DomainException('invalid_request'));
        }
        if (($bad = $this->evidenceMismatch($evidenceId)) !== null) {
            return $bad;
        }
        try {
            [$subjectType, $subjectId] = $this->subjectPair();
        } catch (DomainException $e) {
            return $this->failure($e);
        }
        return $this->run(fn(): array => $this->evidence->read($spaceId, $evidenceId,
            $subjectType, $subjectId));
    }

    /**
     * Revoke an evidence reference; it stays recorded and reads as unavailable
     *
     * @param int $spaceId Workspace identifier
     * @param string $evidenceId Evidence identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceEvidenceRevoked, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED, LibreFinanceFrameworkMessage|LibreFinanceError, array{}>|JSONResponse<Http::STATUS_FORBIDDEN, LibreFinanceFrameworkMessage|LibreFinanceError, array{}>|JSONResponse<Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Evidence revoked (idempotent); only the reference ID, state and status are returned
     * 401: Authentication required; for JSON clients an unauthenticated request is rejected by the Nextcloud security middleware before the action runs, with the framework's JSON `message` rather than the LibreFinanceError `error` field. An unauthenticated HTML client (Accept: text/html) is redirected to login instead
     * 403: Capability evidence.revoke denied
     * 404: Workspace or evidence not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/evidence/v1/spaces/{spaceId}/evidence/{evidenceId}/revoke')]
    public function revoke($spaceId, $evidenceId): JSONResponse {
        if (($bad = $this->malformedSpace($spaceId)) !== null) {
            return $bad;
        }
        if (!is_string($evidenceId)) {
            return $this->failure(new DomainException('invalid_request'));
        }
        if (($bad = $this->evidenceMismatch($evidenceId)) !== null) {
            return $bad;
        }
        return $this->run(fn(): array => $this->evidence->revoke($spaceId, $evidenceId));
    }

    /**
     * Download the original bytes after re-verifying the exact SHA-256 (once the framework checks pass, the action refuses a HEAD request with 405 and Allow: GET; HEAD transfers no bytes and never writes a download audit record)
     *
     * @param int $spaceId Workspace identifier
     * @param string $evidenceId Evidence identifier
     * @param string|null $subjectType Optional expected subject type (requires subjectId)
     * @param string|null $subjectId Optional expected subject identifier (requires subjectType)
     * @return DataDownloadResponse<Http::STATUS_OK, 'application/octet-stream', array{Cache-Control: string, Content-Disposition: string, X-Content-Type-Options: string}>|JSONResponse<Http::STATUS_UNAUTHORIZED, LibreFinanceFrameworkMessage|LibreFinanceError, array{}>|JSONResponse<Http::STATUS_FORBIDDEN, LibreFinanceFrameworkMessage|LibreFinanceError, array{}>|JSONResponse<Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Original bytes (Cache-Control private, no-store; X-Content-Type-Options nosniff)
     * 401: Authentication required; for JSON clients an unauthenticated request is rejected by the Nextcloud security middleware before the action runs, with the framework's JSON `message` rather than the LibreFinanceError `error` field. An unauthenticated browser (Accept: text/html) opening the download URL is redirected to login instead
     * 403: Capability evidence.read denied
     * 404: Workspace or evidence not found
     * 409: Evidence unavailable (changed, deleted, revoked, unshared or hash mismatch)
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[NoCSRFRequired]
    #[StrictCookiesRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/evidence/v1/spaces/{spaceId}/evidence/{evidenceId}/download')]
    public function download($spaceId, $evidenceId, $subjectType = null, $subjectId = null): Response {
        // The router also dispatches HEAD to a GET route. HEAD transfers no bytes, so it is refused
        // first (before any route-value check) and never reaches the service, so no download that
        // never happened is audited.
        if (strtoupper((string)$this->request->getMethod()) === 'HEAD') {
            $response = new JSONResponse(['error' => 'method_not_allowed'], Http::STATUS_METHOD_NOT_ALLOWED);
            $response->addHeader('Allow', 'GET');
            return $response;
        }
        if (($bad = $this->malformedSpace($spaceId)) !== null) {
            return $bad;
        }
        if (!is_string($evidenceId)) {
            return $this->failure(new DomainException('invalid_request'));
        }
        if (($bad = $this->evidenceMismatch($evidenceId)) !== null) {
            return $bad;
        }
        try {
            [$subjectType, $subjectId] = $this->subjectPair();
            $result = $this->evidence->download($spaceId, $evidenceId, $subjectType, $subjectId);
            $response = new DataDownloadResponse($result['content'], $result['name'],
                'application/octet-stream');
            $response->addHeader('Cache-Control', 'private, no-store');
            $response->addHeader('X-Content-Type-Options', 'nosniff');
            // DownloadResponse already set Content-Disposition: attachment (declared in the contract).
            return $response;
        } catch (DomainException $e) {
            return $this->failure($e);
        }
    }

    /**
     * Distinguish omitted subject parameters (null) from supplied ones, including an
     * explicitly empty value, which the service rejects with invalid_evidence_reference.
     *
     * @return array{0:?string,1:?string}
     */
    private function subjectPair(): array {
        $found = $this->queryValues(['subjectType', 'subjectId']);
        return [$found['subjectType'] ?? null, $found['subjectId'] ?? null];
    }

    /**
     * Values of the named parameters read from the raw query string only: the merged request
     * parameters also carry a JSON or form body, which must not supply or override a GET filter
     * or paging value. The names are extracted directly instead of with parse_str(), which
     * silently drops parameters beyond max_input_vars: a truncated query must never make
     * supplied values look omitted. The last occurrence wins, as in PHP; a bracketed name
     * (an array) is invalid.
     *
     * @param list<string> $names
     * @return array<string,string>
     */
    private function queryValues(array $names): array {
        $found = [];
        foreach (explode('&', (string)($this->request->server['QUERY_STRING'] ?? '')) as $part) {
            if ($part === '') {
                continue;
            }
            $eq = strpos($part, '=');
            $key = urldecode($eq === false ? $part : substr($part, 0, $eq));
            $value = $eq === false ? '' : urldecode(substr($part, $eq + 1));
            foreach ($names as $name) {
                if ($key === $name) {
                    $found[$name] = $value;
                } elseif (str_starts_with($key, $name . '[')) {
                    throw new DomainException('invalid_request');
                }
            }
        }
        return $found;
    }

    /**
     * The body media type is transport metadata, not an API parameter; it is read in a
     * private method so it is not advertised as a documented request header.
     */
    private function isJsonBody(): bool {
        return preg_match('#^application/(?:[a-z0-9!\#$&^_.+-]+\+)?json$#iD', $this->mediaType()) === 1;
    }

    /** Media type without parameters (RFC 6838 restricted-name characters are accepted in subtypes). */
    private function mediaType(): string {
        return trim(explode(';', (string)$this->request->getHeader('Content-Type'), 2)[0]);
    }

    /**
     * A JSON-like subtype that is not a supported JSON media type is rejected, never read as
     * a form or query request: a query link must not override or replace a JSON body.
     */
    private function unsupportedJsonType(): bool {
        return !$this->isJsonBody() && stripos($this->mediaType(), 'json') !== false;
    }

    /**
     * The dispatcher settype()s "@param int", so "7abc" would arrive as 7. Only a canonical
     * positive decimal in the raw route value names a workspace; anything else is treated
     * exactly like an unknown workspace, before any service call.
     */
    private function malformedSpace(mixed &$spaceId): ?JSONResponse {
        // The merged argument is ignored (it is untyped at the action boundary so a body
        // member such as {"spaceId":null} cannot raise a TypeError before this check); the
        // workspace is derived only from the route value and handed back as an integer.
        $route = $this->request->urlParams ?? null;
        $raw = is_array($route) ? ($route['spaceId'] ?? null) : null;
        if (is_int($raw)) {
            $raw = (string)$raw;
        }
        if (is_string($raw) && preg_match('/^[1-9][0-9]{0,18}$/D', $raw) === 1
            && (string)(int)$raw === $raw && (int)$raw <= 2147483647) {
            $spaceId = (int)$raw;
            return null;
        }
        return $this->failure(new DomainException('space_not_found'));
    }

    /**
     * The evidence ID of the URL is the only one that counts: a body member of the same
     * name is merged over the route value by the dispatcher, so a differing value is rejected.
     */
    private function evidenceMismatch(string $evidenceId): ?JSONResponse {
        $route = $this->request->urlParams ?? null;
        $raw = is_array($route) ? ($route['evidenceId'] ?? null) : null;
        if (is_string($raw) && hash_equals($raw, $evidenceId)) {
            return null;
        }
        return $this->failure(new DomainException('invalid_request'));
    }

    /**
     * Lossless check of the raw JSON number for fileId by exact decimal arithmetic on its
     * digits: the literal (including an exponent form such as 123e0 or 1.23e2) must denote
     * an exact integer in 1..2**63-1, which is returned; a fractional literal that float
     * decoding merely rounded (7.0000000000000001) or an out-of-range one yields null.
     */
    private function literalFileId(): ?int {
        $body = file_get_contents('php://input');
        return is_string($body) ? $this->parseFileIdLiteral($body) : null;
    }

    /** Pure parser behind literalFileId(): the exact fileId of a raw JSON body, or null. */
    private function parseFileIdLiteral(string $body): ?int {
        $m = $this->topLevelNumberLiteral($body, 'fileId');
        return $m === null ? null : $this->exactIntegerFromParts($m);
    }

    /**
     * Exact integer denoted by the parts of a JSON number literal
     * (sign, integer digits, fraction digits, exponent), or null.
     *
     * @param array<int,string> $m
     */
    private function exactIntegerFromParts(array $m): ?int {
        // Trailing fractional zeros do not change the value, so they are normalized away
        // before the size bounds apply (7.000000000000000000000 is exactly 7).
        $fraction = rtrim($m[3] ?? '', '0');
        // The raw exponent is only guarded against absurd magnitudes here; the effective
        // scale is bounded below, after the coefficient is normalized (7000000000000000000000e-21
        // is exactly 7 and 1e-21 is not an integer, whatever the written exponent).
        // The written lengths are only a coarse resource guard (the request body is already
        // size-bounded); the digit and scale limits apply to the normalized coefficient below,
        // so 7 followed by 101 zeros with e-101 is exactly 7 like any other spelling of it.
        // Only a generous resource guard applies to the written form; the meaningful bounds
        // (significant digits, effective scale, 2**63-1) apply after normalization below.
        if ($m[1] !== '' || strlen($m[2]) > 100000 || strlen($fraction) > 100000
            || abs((int)($m[4] ?? 0)) > 100000) {
            return null;
        }
        // Trailing coefficient zeros move into the exponent (700000000000000000000e-20 is
        // exactly 7), so only the significant digits are bounded.
        $digits = $m[2] . $fraction;
        $shift = (int)($m[4] ?? 0) - strlen($fraction);
        $significant = rtrim($digits, '0');
        $shift += strlen($digits) - strlen($significant);
        $digits = $significant;
        if (strlen(ltrim($digits, '0')) > 20) {
            return null;
        }
        // Effective (normalized) scale bound before expanding: a positive shift can only
        // yield a value of at most 16 digits, a negative one is verified below.
        if ($shift > 20 || $shift < -120) {
            return null;
        }
        if ($shift >= 0) {
            $digits .= str_repeat('0', $shift);
        } else {
            // Digits dropped by a negative scale must all be zero, otherwise the value is fractional.
            if (substr($digits, $shift) !== str_repeat('0', -$shift)) {
                return null;
            }
            $digits = substr($digits, 0, $shift);
        }
        $digits = ltrim($digits, '0');
        // Exact decimal range check against the runtime's PHP_INT_MAX (2**63-1 on 64-bit) before
        // any integer cast, so nothing saturates on any runtime.
        $max = (string)PHP_INT_MAX;
        if ($digits === '' || strlen($digits) > strlen($max)
            || (strlen($digits) === strlen($max) && strcmp($digits, $max) > 0)) {
            return null;
        }
        return (int)$digits;
    }

    /**
     * JSON-aware scan of the top-level object: member names are decoded (so "fileId"
     * equals "fileId"), nested values are skipped by structure, and like json_decode the
     * last duplicate member wins. Returns the number literal parts of that member, or null
     * when it is absent, not a number or the body is not a well-formed-looking object.
     *
     * @return ?array<int,string>
     */
    private function topLevelNumberLiteral(string $body, string $name): ?array {
        $len = strlen($body);
        $i = 0;
        $ws = static function () use ($body, $len, &$i): void {
            while ($i < $len && strpos(" \t\r\n", $body[$i]) !== false) {
                $i++;
            }
        };
        $string = static function () use ($body, $len, &$i): ?string {
            if (($body[$i] ?? '') !== '"') {
                return null;
            }
            $start = $i++;
            while ($i < $len && $body[$i] !== '"') {
                $i += $body[$i] === '\\' ? 2 : 1;
            }
            if ($i >= $len) {
                return null;
            }
            $i++;
            $decoded = json_decode(substr($body, $start, $i - $start));
            return is_string($decoded) ? $decoded : null;
        };
        $ws();
        if (($body[$i] ?? '') !== '{') {
            return null;
        }
        $i++;
        $found = null;
        while (true) {
            $ws();
            if (($body[$i] ?? '') === '}') {
                return $found;
            }
            $key = $string();
            if ($key === null) {
                return null;
            }
            $ws();
            if (($body[$i] ?? '') !== ':') {
                return null;
            }
            $i++;
            $ws();
            $isTarget = $key === $name;
            if ($isTarget) {
                $found = null;
            }
            $c = $body[$i] ?? '';
            if ($c === '"') {
                if ($string() === null && $i >= $len) {
                    return null;
                }
            } elseif ($c === '{' || $c === '[') {
                $depth = 0;
                while ($i < $len) {
                    $ch = $body[$i];
                    if ($ch === '"') {
                        $string();
                        continue;
                    }
                    if ($ch === '{' || $ch === '[') {
                        $depth++;
                    } elseif ($ch === '}' || $ch === ']') {
                        $depth--;
                    }
                    $i++;
                    if ($depth === 0) {
                        break;
                    }
                }
            } elseif (preg_match('/-?[0-9]+(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?/A', $body, $n, 0, $i) === 1) {
                $i += strlen($n[0]);
                if ($isTarget
                    && preg_match('/^(-?)([0-9]+)(?:\.([0-9]+))?(?:[eE]([+-]?[0-9]+))?$/D', $n[0], $parts) === 1) {
                    $found = $parts;
                }
            } else {
                // true / false / null literals
                if (preg_match('/(?:true|false|null)/A', $body, $n, 0, $i) !== 1) {
                    return null;
                }
                $i += strlen($n[0]);
            }
            $ws();
            $d = $body[$i] ?? '';
            if ($d === ',') {
                $i++;
                continue;
            }
            if ($d === '}') {
                return $found;
            }
            return null;
        }
    }

    /**
     * Bulk members of a JSON body: a nested fileId written as an exact integral literal
     * (7.0, 7e0) is the integer it denotes, by the same lossless policy as the single link.
     * Any other non-integer literal (7.5, 7.00000000000000001, 1e400, 0.0) becomes -1, which
     * the service rejects with 422 invalid_evidence_reference; a float is never cast.
     */
    private function normalizeBulkFileIds(string $body): string {
        $len = strlen($body);
        $out = '';
        $i = 0;
        $lastKey = null;
        while ($i < $len) {
            $c = $body[$i];
            if ($c === '"') {
                $start = $i++;
                while ($i < $len && $body[$i] !== '"') {
                    $i += $body[$i] === '\\' ? 2 : 1;
                }
                $i = min($i + 1, $len);
                $token = substr($body, $start, $i - $start);
                $out .= $token;
                $j = $i;
                while ($j < $len && strpos(" \t\r\n", $body[$j]) !== false) {
                    $j++;
                }
                if (($body[$j] ?? '') === ':') {
                    $decoded = json_decode($token);
                    $lastKey = is_string($decoded) ? $decoded : null;
                }
                continue;
            }
            if (($c === '-' || ctype_digit($c))
                && preg_match('/-?[0-9]+(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?/A', $body, $n, 0, $i) === 1) {
                $literal = $n[0];
                $i += strlen($literal);
                if ($lastKey === 'fileId' && strpbrk($literal, '.eE') !== false) {
                    $exact = preg_match('/^(-?)([0-9]+)(?:\.([0-9]+))?(?:[eE]([+-]?[0-9]+))?$/D', $literal, $parts) === 1
                        ? $this->exactIntegerFromParts($parts) : null;
                    $out .= (string)($exact ?? -1);
                } else {
                    $out .= $literal;
                }
                continue;
            }
            $out .= $c;
            $i++;
        }
        return $out;
    }

    /** The original request body decoded as strict JSON, or null when it is not valid JSON. */
    private function strictJsonBody(): mixed {
        return json_decode((string)file_get_contents('php://input'), true);
    }

    /** A bulk member read from the raw JSON body (so exact integral fileId literals work). */
    private function bulkInput(string $name, mixed $fallback): mixed {
        // JSON-only contract: form or query input cannot carry an exact integer fileId.
        if (!$this->isJsonBody()) {
            return null;
        }
        $original = (string)file_get_contents('php://input');
        // One validity decision for preview and confirm: the original text must be strict JSON
        // before the rewriter maps exact integral floats (07.0 is never made valid by rewriting).
        if ($this->strictJsonBody() === null) {
            return null;
        }
        $raw = $this->normalizeBulkFileIds($original);
        $decoded = json_decode($raw, true);
        // A JSON body is authoritative: a missing member is never filled from the query string.
        if (!is_array($decoded) || !array_key_exists($name, $decoded)) {
            return null;
        }
        // The contract is a JSON array: an object member (which associative decoding would turn
        // into a PHP list) is refused as an invalid reference list.
        $strict = json_decode($raw, false);
        if ($strict === null) {
            // Object-mode decoding is part of the same validity decision (e.g. a "\u0000k" key
            // fails here but not associatively), so the shape check can never be skipped.
            return null;
        }
        if (is_object($strict) && isset($strict->$name) && !is_array($strict->$name)) {
            return 'invalid';
        }
        return $decoded[$name];
    }

    private function stringOrNull(mixed $value): bool {
        return $value === null || is_string($value);
    }

    private function run(callable $callback, int $status = Http::STATUS_OK): JSONResponse {
        try {
            return new JSONResponse($callback(), $status);
        } catch (DomainException $e) {
            return $this->failure($e);
        }
    }

    /** Safe, generic error codes only; file existence never leaks through the status. */
    private function failure(DomainException $e): JSONResponse {
        $code = $e->getMessage();
        $status = match ($code) {
            'authentication_required' => Http::STATUS_UNAUTHORIZED,
            'permission_denied' => Http::STATUS_FORBIDDEN,
            'space_not_found', 'evidence_not_found', 'file_not_found' => Http::STATUS_NOT_FOUND,
            'evidence_unavailable', 'evidence_stale_revision',
            'evidence_stale_workspace' => Http::STATUS_CONFLICT,
            default => Http::STATUS_UNPROCESSABLE_ENTITY,
        };
        if ($status === Http::STATUS_UNPROCESSABLE_ENTITY
            && !in_array($code, ['invalid_evidence_reference', 'invalid_evidence_hash',
                'invalid_evidence_kind', 'evidence_too_large', 'evidence_ambiguous_selection'], true)) {
            $code = 'invalid_request';
        }
        return new JSONResponse(['error' => $code], $status);
    }
}
