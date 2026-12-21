<?php

/*
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\LibreFinance\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;

use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\LedgerService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceAccountList from ResponseDefinitions
 * @psalm-import-type LibreFinanceAccountCreated from ResponseDefinitions
 * @psalm-import-type LibreFinanceAccountUpdated from ResponseDefinitions
 * @psalm-import-type LibreFinanceAccountDeletionPreview from ResponseDefinitions
 * @psalm-import-type LibreFinanceAccountDeleted from ResponseDefinitions
 * @psalm-import-type LibreFinanceAccountKindChanged from ResponseDefinitions
 * @psalm-import-type LibreFinanceAccountMoved from ResponseDefinitions
 * @psalm-import-type LibreFinanceAccountTemplateList from ResponseDefinitions
 * @psalm-import-type LibreFinanceAccountTemplatePreview from ResponseDefinitions
 * @psalm-import-type LibreFinanceAccountTemplateApplied from ResponseDefinitions
 * @psalm-import-type LibreFinanceOpeningBalancePreview from ResponseDefinitions
 * @psalm-import-type LibreFinanceOpeningBalanceConfirmed from ResponseDefinitions
 */
final class AccountController extends ApiController {
    public function __construct(string $appName, IRequest $request, private LedgerService $ledger) {
        parent::__construct($appName, $request);
    }

    /**
     * List the accounts of a workspace with their balances
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceAccountList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: Accounts ordered by code
     * 401: Authentication required
     * 403: Capability accounts.read denied
     * 404: Workspace not found or not visible
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[\OCP\AppFramework\Http\Attribute\NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/accounts')]
    public function index(int $spaceId): JSONResponse {
        return $this->respond(fn() => ['accounts' => array_map(
            // The service returns the driver's raw logo_version scalar (a numeric
            // string on some drivers); type it here and preserve null.
            static function (array $account): array {
                $account['logo_version'] = ($account['logo_version'] ?? null) === null
                    ? null : (int)$account['logo_version'];
                return $account;
            },
            $this->ledger->accounts($spaceId),
        )]);
    }

    /**
     * Create an account in the workspace currency
     *
     * @param int $spaceId Workspace identifier
     * @param string $code Account code, 1 to 32 characters of A-Z, 0-9, underscore or hyphen
     * @param string $name Account name, 1 to 150 characters
     * @param string $class Account class: asset, liability, equity, revenue or expense
     * @param bool $isBank Whether this is a bank account (asset class only)
     * @param array{institutionName?: string, institutionCode?: string, branchNumber?: string, accountNumber?: string, accountType?: string, iban?: string, swiftBic?: string} $bankDetails Optional bank identifiers; only for bank accounts
     * @param string $kind Account kind: leaf (postable) or group
     * @param int|null $parentId Parent group id, or null for the root
     * @param string|null $clientRequestId Optional idempotency token (8 to 64 characters of A-Z, a-z, 0-9, underscore or hyphen). A retry with the same token and fields returns the stored account without writing again; the same token with different fields is a conflict
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceAccountCreated, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Account created, or the account stored by an earlier attempt with the same token while that account still exists
     * 401: Authentication required
     * 403: Capability accounts.manage denied
     * 404: Workspace not found or not visible
     * 409: Parent account is referenced or busy, the token was used with different fields, or the token's account was deleted afterwards (account_create_request_consumed; the token cannot recreate it, use a new token)
     * 422: Invalid code, name, class, bank details, parent or token
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[\OCP\AppFramework\Http\Attribute\NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/accounts')]
    public function create(int $spaceId, string $code, string $name, string $class, bool $isBank = false, array $bankDetails = [], string $kind = 'leaf', ?int $parentId = null, ?string $clientRequestId = null): JSONResponse {
        // The typed contract above is what the OpenAPI extractor reads; the raw
        // value is validated strictly because framework casting would coerce 1.9 or "2abc".
        $raw = $this->request->getParams()['parentId'] ?? null;
        return $this->respond(fn() => $this->ledger->createAccount($spaceId, $code, $name, $class, $isBank, true, $bankDetails, $kind, self::parentId($raw), $clientRequestId), 201);
    }

    /** Untyped parameters avoid framework coercion of 1.9 or "2abc" into a valid id. */
    private static function parentId(mixed $value): ?int {
        // Reject duplicate members first: PHP keeps the last value, so a trailing
        // null could otherwise silently move an account to the root.
        $body = file_get_contents('php://input');
        if (is_string($body) && self::countTopLevelMembers($body, 'parentId') > 1) {
            throw new \DomainException('invalid_parent');
        }
        // One range for every integer encoding: the JavaScript safe-integer range, so
        // `9007199254740992` and `9007199254740992.0` are treated identically. No such
        // identifier is ever allocated; both are reported as invalid_parent.
        if ($value === null) {
            return null;
        }
        if (is_int($value)) {
            if (abs($value) > 9007199254740991) {
                throw new \DomainException('invalid_parent');
            }
            return $value;
        }
        // JSON `7.0` is a schema-valid integer but decodes as a float. Accept only
        // whole, exactly representable values; never round fractions or numeric strings.
        if (is_float($value) && is_finite($value) && floor($value) === $value && abs($value) <= 9007199254740991.0) {
            // 1.0000000000000001 decodes to 1.0; verify the original literal.
            $body = file_get_contents('php://input');
            $token = is_string($body) ? self::topLevelNumberToken($body, 'parentId') : null;
            if ($token !== null && self::isIntegralToken($token)) {
                return (int)$value;
            }
        }
        throw new \DomainException('invalid_parent');
    }

    /** Strict counterpart id from the raw request: framework int casting would coerce 9.5 or "9abc" into 9. */
    private function rawCounterpartAccountId(): int {
        $value = $this->request->getParams()['counterpartAccountId'] ?? null;
        $body = file_get_contents('php://input');
        if (is_string($body) && self::countTopLevelMembers($body, 'counterpartAccountId') > 1) {
            throw new \DomainException('invalid_counterpart');
        }
        if (is_int($value) && abs($value) <= 9007199254740991) {
            return $value;
        }
        if (is_float($value) && is_finite($value) && floor($value) === $value && abs($value) <= 9007199254740991.0) {
            $token = is_string($body) ? self::topLevelNumberToken($body, 'counterpartAccountId') : null;
            if ($token !== null && self::isIntegralToken($token)) {
                return (int)$value;
            }
        }
        throw new \DomainException('invalid_counterpart');
    }

    /** Count top-level object members with the given key, whatever their value type. */
    private static function countTopLevelMembers(string $json, string $member): int {
        $len = strlen($json);
        $depth = 0;
        $count = 0;
        for ($i = 0; $i < $len; $i++) {
            $c = $json[$i];
            if ($c === '"') {
                $start = $i + 1;
                for ($i++; $i < $len && $json[$i] !== '"'; $i++) {
                    if ($json[$i] === '\\') {
                        $i++;
                    }
                }
                if ($depth !== 1 || $i >= $len) {
                    continue;
                }
                $j = $i + 1;
                while ($j < $len && ctype_space($json[$j])) {
                    $j++;
                }
                if (($json[$j] ?? '') === ':' && json_decode('"' . substr($json, $start, $i - $start) . '"') === $member) {
                    $count++;
                }
            } elseif ($c === '{' || $c === '[') {
                $depth++;
            } elseif ($c === '}' || $c === ']') {
                $depth--;
            }
        }
        return $count;
    }

    /** Return the literal number token of a top-level member, or null if not found unambiguously. */
    private static function topLevelNumberToken(string $json, string $member): ?string {
        $len = strlen($json);
        $depth = 0;
        $found = null;
        for ($i = 0; $i < $len; $i++) {
            $c = $json[$i];
            if ($c === '"') {
                $start = $i + 1;
                for ($i++; $i < $len && $json[$i] !== '"'; $i++) {
                    if ($json[$i] === '\\') {
                        $i++;
                    }
                }
                if ($depth !== 1 || $i >= $len) {
                    continue;
                }
                $key = json_decode('"' . substr($json, $start, $i - $start) . '"');
                $j = $i + 1;
                while ($j < $len && ctype_space($json[$j])) {
                    $j++;
                }
                if ($key !== $member || ($json[$j] ?? '') !== ':') {
                    continue;
                }
                $j++;
                while ($j < $len && ctype_space($json[$j])) {
                    $j++;
                }
                if (!preg_match('/\G-?[0-9]+(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?/', $json, $m, 0, $j)) {
                    return null;
                }
                if ($found !== null) {
                    return null; // duplicate member: ambiguous
                }
                $found = $m[0];
                $i = $j + strlen($m[0]) - 1;
            } elseif ($c === '{' || $c === '[') {
                $depth++;
            } elseif ($c === '}' || $c === ']') {
                $depth--;
            }
        }
        return $found;
    }

    /** Integral literal: no non-zero fraction digit and exactly whole after the exponent. */
    private static function isIntegralToken(string $token): bool {
        if (!preg_match('/^(-?)([0-9]+)(?:\.([0-9]+))?(?:[eE]([+-]?[0-9]+))?$/', $token, $m)) {
            return false;
        }
        $digits = $m[2] . ($m[3] ?? '');
        $significant = ltrim($digits, '0');
        if ($significant === '') {
            return true;
        }
        $exp = isset($m[4]) && $m[4] !== '' ? (int)$m[4] : 0;
        // A nonzero safe integer cannot need a shift beyond the significand
        // length plus its maximum 16 whole digits. Bound before adding.
        $limit = strlen($digits) + 16;
        if ($exp < -$limit || $exp > $limit) {
            return false;
        }
        $point = strlen($m[2]) + $exp; // digits before the decimal point
        $lead = strlen($digits) - strlen($significant);
        $digits = $significant;
        $point -= $lead;
        if ($point < strlen($digits)) {
            // Digits right of the point must all be zero.
            $frac = $point <= 0 ? $digits : substr($digits, $point);
            if (trim($frac, '0') !== '') {
                return false;
            }
        }
        // Magnitude is bounded by the caller's safe-integer check.
        return true;
    }

    /**
     * Change an account between postable leaf and group
     *
     * @param int $spaceId Workspace identifier
     * @param int $accountId Account identifier
     * @param string $kind Account kind: leaf (postable) or group
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceAccountKindChanged, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Account kind changed
     * 401: Authentication required
     * 403: Capability accounts.manage denied
     * 404: Workspace or account not found in this workspace
     * 409: Account is referenced, busy or still has children
     * 422: Invalid kind or bank account conversion
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[\OCP\AppFramework\Http\Attribute\NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/accounts/{accountId}/kind')]
    public function setKind(int $spaceId, int $accountId, string $kind): JSONResponse {
        return $this->respond(fn() => $this->ledger->setAccountKind($spaceId, $accountId, $kind));
    }

    /**
     * Move an account under a group or to the root
     *
     * @param int $spaceId Workspace identifier
     * @param int $accountId Account identifier
     * @param int|null $parentId Required; an explicit null moves the account to the root. The generated schema marks this nullable field optional (extractor limitation), but omitting it is rejected with 422 invalid_parent.
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceAccountMoved, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Account moved
     * 401: Authentication required
     * 403: Capability accounts.manage denied
     * 404: Workspace or account not found in this workspace
     * 409: Account is referenced or busy
     * 422: Invalid parent, cycle, class mismatch or depth
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[\OCP\AppFramework\Http\Attribute\NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/accounts/{accountId}/parent')]
    public function move(int $spaceId, int $accountId, ?int $parentId): JSONResponse {
        // The field is required; only an explicit JSON null moves to the root.
        $params = $this->request->getParams();
        $provided = array_key_exists('parentId', $params);
        $raw = $params['parentId'] ?? null;
        return $this->respond(fn() => $this->ledger->moveAccount($spaceId, $accountId, self::parentId($raw), $provided));
    }

    /**
     * List the account templates: built-in starters and those of enabled apps
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceAccountTemplateList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: Available templates
     * 401: Authentication required
     * 403: Capability accounts.read denied
     * 404: Workspace not found or not visible
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[\OCP\AppFramework\Http\Attribute\NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/account-templates')]
    public function templates(int $spaceId): JSONResponse {
        return $this->respond(fn() => ['templates' => $this->ledger->accountTemplates($spaceId)]);
    }

    /**
     * Preview what applying a template would create; nothing is written
     *
     * @param int $spaceId Workspace identifier
     * @param string $templateId Template identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceAccountTemplatePreview, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Template preview with the digest to confirm
     * 401: Authentication required
     * 403: Capability accounts.manage denied
     * 404: Workspace not found or not visible
     * 422: Unknown template, code conflict, invalid parent, or a mapping whose scheme is not installed or rejects the code
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[\OCP\AppFramework\Http\Attribute\NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/account-templates/{templateId}/preview')]
    public function previewTemplate(int $spaceId, string $templateId): JSONResponse {
        return $this->respond(fn() => $this->ledger->previewAccountTemplate($spaceId, $templateId));
    }

    /**
     * Apply a previewed template after explicit confirmation
     *
     * @param int $spaceId Workspace identifier
     * @param string $templateId Template identifier
     * @param string $previewHash Digest returned by the preview
     * @param true $confirmed Required to be true; only the JSON literal true confirms (any other value is rejected).
     * @return JSONResponse<Http::STATUS_OK|Http::STATUS_CREATED, LibreFinanceAccountTemplateApplied, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Template applied and accounts were created
     * 200: Confirmed no-op; every account already existed
     * 401: Authentication required
     * 403: Capability accounts.manage denied
     * 404: Workspace not found or not visible
     * 409: Concurrent change, retry
     * 422: Unknown template, stale preview (the same previewHash is stale while the accounts it created exist; if they and their groups are later deleted and the covered state matches the preview again, the old hash is accepted again and creates them again, so request a new preview after any uncertain result and check its create list), template code conflict, or confirmation missing or invalid
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[\OCP\AppFramework\Http\Attribute\NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/account-templates/{templateId}/apply')]
    public function applyTemplate(int $spaceId, string $templateId, string $previewHash, ?bool $confirmed): JSONResponse {
        // The typed contract (required, no default) is what the OpenAPI extractor reads;
        // an absent field reaches here as null and is rejected below. The framework would
        // coerce "false"/"0"/"abc" to a bool, so the raw request value decides.
        // Only the JSON literal true confirms.
        $raw = $this->request->getParams()['confirmed'] ?? false;
        // PHP keeps only the last duplicate member; conflicting confirmations never confirm.
        $body = file_get_contents('php://input');
        if (is_string($body) && self::countTopLevelMembers($body, 'confirmed') > 1) {
            $raw = false;
        }
        $result = null;
        $response = $this->respond(function () use ($spaceId, $templateId, $previewHash, $raw, &$result) {
            return $result = $this->ledger->applyAccountTemplate($spaceId, $templateId, $previewHash, $raw === true);
        });
        // 201 only when resources were created; a confirmed replay stays 200.
        if (is_array($result) && ($result['created'] ?? []) !== []) {
            $response->setStatus(Http::STATUS_CREATED);
        }
        return $response;
    }

    /**
     * Preview proposed opening balances; nothing is written
     *
     * @param int $spaceId Workspace identifier
     * @param string $date Cut-off date (YYYY-MM-DD) of the opening journal
     * @param int $counterpartAccountId Equity account that balances the opening journal
     * @param list<array{accountId: int, amountMinor?: int}> $balances Proposed natural balances in minor units per asset, liability or equity account (1 to 200 entries); a missing amount stays unresolved and negative amounts are abnormal balances
     * @param array<string, string|int|float|bool|null> $customFields Journal custom field values keyed by field identifier; required when the workspace has an active required journal field, and bound to the preview hash
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceOpeningBalancePreview, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Proposed amounts, balancing counterpart, unresolved entries and the hash to confirm
     * 401: Authentication required
     * 403: Capability ledger.post or accounts.read denied
     * 404: Workspace or account not found in this workspace
     * 409: The cut-off date is in a closed fiscal period
     * 422: Invalid date, amounts, accounts or counterpart (invalid_counterpart for a fractional or non-integer id), or an account already has posted history
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[\OCP\AppFramework\Http\Attribute\NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/opening-balances/preview')]
    public function previewOpeningBalances(int $spaceId, string $date, int $counterpartAccountId, array $balances, array $customFields = []): JSONResponse {
        return $this->respond(fn() => $this->ledger->previewOpeningBalances($spaceId, $date, $this->rawCounterpartAccountId(), $balances, $customFields));
    }

    /**
     * Confirm previewed opening balances as one balanced journal
     *
     * @param int $spaceId Workspace identifier
     * @param string $date Cut-off date (YYYY-MM-DD) of the opening journal
     * @param int $counterpartAccountId Equity account that balances the opening journal
     * @param list<array{accountId: int, amountMinor?: int}> $balances Exactly the previewed balances
     * @param string $previewHash Hash returned by the preview
     * @param true $confirmed Required to be true; only the JSON literal true confirms.
     * @param array<string, string|int|float|bool|null> $customFields Exactly the previewed journal custom field values
     * @return JSONResponse<Http::STATUS_OK|Http::STATUS_CREATED, LibreFinanceOpeningBalanceConfirmed, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Opening journal posted
     * 200: Replay of the identical confirmed opening journal; nothing new was written
     * 401: Authentication required
     * 403: Capability ledger.post or accounts.read denied
     * 404: Workspace or account not found in this workspace
     * 409: Closed fiscal period or concurrent account use
     * 422: Stale or changed preview, unresolved entries, existing posted history, or confirmation missing or invalid
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[\OCP\AppFramework\Http\Attribute\NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/opening-balances/confirm')]
    public function confirmOpeningBalances(int $spaceId, string $date, int $counterpartAccountId, array $balances, string $previewHash, ?bool $confirmed, array $customFields = []): JSONResponse {
        $raw = $this->request->getParams()['confirmed'] ?? false;
        $body = file_get_contents('php://input');
        if (is_string($body) && self::countTopLevelMembers($body, 'confirmed') > 1) {
            $raw = false;
        }
        $result = null;
        $response = $this->respond(function () use ($spaceId, $date, $balances, $previewHash, $raw, $customFields, &$result) {
            return $result = $this->ledger->confirmOpeningBalances($spaceId, $date, $this->rawCounterpartAccountId(), $balances, $previewHash, $raw === true, $customFields);
        });
        if (is_array($result) && ($result['replayed'] ?? true) === false) {
            $response->setStatus(Http::STATUS_CREATED);
        }
        return $response;
    }

    /**
     * Edit account metadata; class, currency and history are never rewritten
     *
     * @param int $spaceId Workspace identifier
     * @param int $accountId Account identifier
     * @param string|null $name Account name, 1 to 150 characters; omission preserves the current name
     * @param bool|null $active Omitted or null preserves the current status; true reactivates and false deactivates (needs a zero balance)
     * @param array{institutionName?: string, institutionCode?: string, branchNumber?: string, accountNumber?: string, accountType?: string, iban?: string, swiftBic?: string} $bankDetails Optional bank identifiers; only for bank accounts
     * @param string|null $kind Optional leaf or group; applied atomically with the other fields
     * @param int|null $parentId Optional parent group; omission keeps the parent and an explicit null moves to the root. Applied atomically with the other fields
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceAccountUpdated, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Account updated
     * 401: Authentication required
     * 403: Capability accounts.manage denied
     * 404: Workspace or account not found in this workspace
     * 409: Account has a balance or is being referenced concurrently
     * 422: Invalid name or bank details
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[\OCP\AppFramework\Http\Attribute\NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/accounts/{accountId}')]
    public function update(int $spaceId, int $accountId, ?int $parentId, ?string $name = null, ?bool $active = null, array $bankDetails = [], ?string $kind = null): JSONResponse {
        // `$parentId` deliberately has no PHP default, so the native schema publishes no
        // `default: null` that a client could apply to a name-only edit; the dispatcher
        // still passes null when the field is absent and `$provided` below tells them apart.
        // An omitted or null `active` preserves the locked row's status (the contract
        // publishes no default); an explicit boolean is a status change.
        // `parentId` omitted keeps the parent; an explicit null moves to the root.
        // The raw token is validated exactly like the standalone move endpoint.
        $params = $this->request->getParams();
        $provided = array_key_exists('parentId', $params);
        return $this->respond(function () use ($spaceId, $accountId, $name, $active, $bankDetails, $kind, $params, $provided) {
            $parent = $provided ? self::parentId($params['parentId'] ?? null) : null;
            // The dispatcher casts `active` to bool, so [] or "abc" would look like an
            // explicit deactivation; the raw value must be absent, null or a real bool.
            $rawActive = $params['active'] ?? null;
            if ($rawActive !== null && !is_bool($rawActive)) {
                throw new \DomainException('invalid_account');
            }
            $active = $rawActive;
            return $this->ledger->updateAccount($spaceId, $accountId, $name, $active, $bankDetails, $kind, $parent, $provided);
        });
    }

    /**
     * Preview whether an account can be physically deleted (not an authorization)
     *
     * @param int $spaceId Workspace identifier
     * @param int $accountId Account identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceAccountDeletionPreview, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: Deletion blockers, empty when the account is unused
     * 401: Authentication required
     * 403: Capability accounts.manage denied
     * 404: Workspace or account not found in this workspace
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[\OCP\AppFramework\Http\Attribute\NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/accounts/{accountId}/deletion')]
    public function deletionPreview(int $spaceId, int $accountId): JSONResponse {
        return $this->respond(fn() => $this->ledger->accountDeletionPreview($spaceId, $accountId));
    }

    /**
     * Physically delete an entirely unused account
     *
     * @param int $spaceId Workspace identifier
     * @param int $accountId Account identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceAccountDeleted, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT, LibreFinanceError, array{}>
     *
     * 200: Account deleted
     * 401: Authentication required
     * 403: Capability accounts.manage denied
     * 404: Workspace or account not found in this workspace
     * 409: Account is referenced by other records or is being used concurrently
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[\OCP\AppFramework\Http\Attribute\NoAdminRequired]
    #[FrontpageRoute(verb: 'DELETE', url: '/api/spaces/{spaceId}/accounts/{accountId}')]
    public function delete(int $spaceId, int $accountId): JSONResponse {
        return $this->respond(fn() => $this->ledger->deleteAccount($spaceId, $accountId));
    }
}
