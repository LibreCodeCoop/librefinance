<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;

use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\McpService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\RequestHeader;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IURLGenerator;
use OCP\IRequest;

/**
 * @psalm-import-type LibreFinanceMcpMessage from ResponseDefinitions
 */
final class McpController extends Controller {
    public function __construct(string $appName, IRequest $request,
        private McpService $service,
        private IURLGenerator $urls) {
        parent::__construct($appName, $request);
    }

    /**
     * Authenticated read-only JSON-RPC/MCP entry point
     *
     * No public/shared-token route, no CSRF opt-out, no tool mutation and no external HTTP dependencies.
     *
     * The JSON-RPC request message (jsonrpc, id, method, params) is read from
     * the request parameters, so it is not a declared PHP parameter. The
     * mcp-protocol-version header must equal 2025-06-18. The request is
     * limited to 32768 bytes; these requirements are enforced by this controller.
     *
     * @return JSONResponse<Http::STATUS_OK|Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_REQUEST_ENTITY_TOO_LARGE, LibreFinanceMcpMessage, array{}>|Response<Http::STATUS_ACCEPTED, array{}>
     *
     * 200: JSON-RPC result, or a JSON-RPC error other than method-not-found
     * 202: Notification accepted, empty body
     * 400: Unsupported protocol version or invalid request
     * 403: Origin not permitted
     * 404: JSON-RPC method not found
     * 413: Request too large
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[RequestHeader(name: 'origin', description: 'When supplied, must identify the same origin as the Nextcloud instance')]
    #[RequestHeader(name: 'mcp-protocol-version', description: 'Required MCP protocol version: 2025-06-18')]
    #[RequestHeader(name: 'content-length', description: 'When supplied, must not exceed 32768 bytes')]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/mcp')]
    public function handle(): Response {
        // This is not a browser CORS API. Never accept an unrelated Origin.
        $origin = $this->request->getHeader('origin');
        if (is_string($origin) && $origin !== '') {
            $expected = parse_url($this->urls->getAbsoluteURL('/'));
            $received = parse_url($origin);
            $normalized = static fn(array $p): string =>
                strtolower(($p['scheme'] ?? '') . '://' . ($p['host'] ?? '') . ':'
                    . ($p['port'] ?? (strtolower($p['scheme'] ?? '') === 'https' ? 443 : 80)));
            if (!is_array($received) || !is_array($expected)
                || $normalized($received) !== $normalized($expected)) {
                return new JSONResponse(['jsonrpc' => '2.0', 'id' => null,
                    'error' => ['code' => -32000, 'message' => 'Origin not permitted']], 403);
            }
        }
        $version = $this->request->getHeader('mcp-protocol-version');
        if ($version !== McpService::PROTOCOL) {
            return new JSONResponse(['jsonrpc' => '2.0', 'id' => null,
                'error' => ['code' => -32600, 'message' => 'Unsupported protocol version']], 400);
        }
        // OCP IRequest exposes decoded parameters; getContent() is a
        // protected Nextcloud implementation detail, not a public API.
        $size = $this->request->getHeader('content-length');
        if (($size !== '' && ctype_digit($size) && (int)$size > 32768)) {
            return new JSONResponse(['jsonrpc' => '2.0', 'id' => null,
                'error' => ['code' => -32600, 'message' => 'Request too large']], 413);
        }
        $decoded = $this->request->getParams();
        $message = array_intersect_key($decoded,
            array_flip(['jsonrpc', 'id', 'method', 'params']));
        if ($message === [] || strlen(json_encode($message, JSON_THROW_ON_ERROR)) > 32768) {
            return new JSONResponse(['jsonrpc' => '2.0', 'id' => null,
                'error' => ['code' => -32600, 'message' => 'Invalid Request']], 400);
        }
        if (($message['method'] ?? null) === 'notifications/initialized') {
            $response = new Response();
            $response->setStatus(202);
            return $response;
        }
        $result = $this->service->dispatch($message);
        $status = ($result['error']['code'] ?? null) === -32601 ? 404 : 200;
        return new JSONResponse($result, $status);
    }
}
