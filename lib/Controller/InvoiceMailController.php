<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\Domain\Mail\InvoiceMailService;
use OCA\LibreFinance\Domain\Mail\MailSettingsService;
use OCA\LibreFinance\ResponseDefinitions;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * E-mail of sales invoices and payment reminders.
 *
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceMailSettings from ResponseDefinitions
 * @psalm-import-type LibreFinanceMailPreview from ResponseDefinitions
 * @psalm-import-type LibreFinanceMail from ResponseDefinitions
 * @psalm-import-type LibreFinanceInvoiceMails from ResponseDefinitions
 * @psalm-import-type LibreFinanceReminderHold from ResponseDefinitions
 * @psalm-import-type LibreFinanceContactReminders from ResponseDefinitions
 */
final class InvoiceMailController extends ApiController {
    public function __construct(string $appName, IRequest $request, private InvoiceMailService $mails,
        private MailSettingsService $settings) {
        parent::__construct($appName, $request);
    }

    /**
     * Message templates and reminder rules
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceMailSettings, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Rules, templates in Portuguese and English, and whether reminders are approved
     * 401: Authentication required
     * 403: Capability invoice.read denied
     * 404: Workspace not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/mail-settings')]
    public function settings(int $spaceId): JSONResponse {
        return $this->respond(fn() => $this->settings->settings($spaceId));
    }

    /**
     * Change the templates and reminder rules
     * 
     * Automatic reminders stop until a manager approves the new version.
     *
     * @param int $spaceId Workspace identifier
     * @param int $expectedVersion Version read before; 0 when nothing was saved yet
     * @param list<int> $before Days before the due date, 0 to 60, at most five; 0 is the due date
     * @param list<int> $after Days after the due date, 1 to 180, at most five
     * @param int $limitPerContact Reminders one customer may get in seven days, 1 to 20
     * @param array<string, array<string, array{subject?: string, body?: string}>> $templates By language (pt_BR, en) and kind (invoice, before, after); an empty text takes the default. Fields: {customer}, {issuer}, {number}, {due_date}, {amount}, {total}
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceMailSettings, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Saved, with reminders off
     * 401: Authentication required
     * 403: Capability workspace.configure denied
     * 404: Workspace not found
     * 409: Somebody else changed them (mail_settings_changed)
     * 422: Invalid days, limit or template
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/mail-settings')]
    public function save(int $spaceId, int $expectedVersion, array $before, array $after, int $limitPerContact, array $templates): JSONResponse {
        return $this->respond(fn() => $this->settings->save($spaceId, ['before' => $before, 'after' => $after,
            'limitPerContact' => $limitPerContact, 'templates' => $templates], $expectedVersion));
    }

    /**
     * Approve or stop automatic reminders
     * 
     * Off by default. The approval is for exactly the given version, and the reminders go out with the access of who approved.
     *
     * @param int $spaceId Workspace identifier
     * @param bool $enabled True approves, false stops
     * @param int $expectedVersion Version the manager reviewed
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceMailSettings, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: The new state
     * 401: Authentication required
     * 403: Capability workspace.configure denied
     * 404: Workspace not found
     * 409: Nothing saved yet or changed meanwhile (mail_settings_changed)
     * 422: No reminder day is set
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/mail-settings/reminders')]
    public function reminders(int $spaceId, bool $enabled, int $expectedVersion): JSONResponse {
        return $this->respond(fn() => $this->settings->setReminders($spaceId, $enabled, $expectedVersion));
    }

    /**
     * Messages about a sales invoice, newest first
     * 
     * "sent" means the e-mail server accepted the message, never that it was read. "sending" for long means nobody knows.
     *
     * @param int $spaceId Workspace identifier
     * @param int $invoiceId Sales invoice identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceInvoiceMails, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: History, registered address and holds
     * 401: Authentication required
     * 403: Capability invoice.read denied or module disabled
     * 404: Workspace or invoice not found
     * 409: The document is a purchase
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/invoices/{invoiceId}/mails')]
    public function index(int $spaceId, int $invoiceId): JSONResponse {
        return $this->respond(fn() => $this->mails->history($spaceId, $invoiceId));
    }

    /**
     * Preview a message; nothing is sent
     *
     * @param int $spaceId Workspace identifier
     * @param int $invoiceId Sales invoice identifier
     * @param string $kind invoice, before or after
     * @param string|null $language pt_BR or en; null uses the customer's or the workspace's language
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceMailPreview, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: The message and what would stop it now
     * 401: Authentication required
     * 403: Capability invoice.read denied or module disabled
     * 404: Workspace or invoice not found
     * 409: The document is a purchase
     * 422: Unknown kind or language
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/invoices/{invoiceId}/mail-preview')]
    public function preview(int $spaceId, int $invoiceId, string $kind = 'invoice', ?string $language = null): JSONResponse {
        return $this->respond(fn() => $this->mails->preview($spaceId, $invoiceId, $kind, $language));
    }

    /**
     * Send an issued invoice with its PDF to the customer
     * 
     * Only to the address registered for the customer. The same request key never sends twice.
     *
     * @param int $spaceId Workspace identifier
     * @param int $invoiceId Sales invoice identifier
     * @param string $requestKey One key per click, 12 to 64 characters of A-Z a-z 0-9 _ . : -
     * @param string|null $language pt_BR or en; null uses the customer's or the workspace's language
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceMail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: The history entry; status says sent or failed
     * 401: Authentication required
     * 403: Capability invoice.manage denied or module disabled
     * 404: Workspace or invoice not found
     * 409: Draft or cancelled, no address, no issuer, or the daily limit
     * 422: Invalid key, language or address
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/invoices/{invoiceId}/mails')]
    public function send(int $spaceId, int $invoiceId, string $requestKey, ?string $language = null): JSONResponse {
        return $this->respond(fn() => $this->mails->send($spaceId, $invoiceId, $language, $requestKey), Http::STATUS_CREATED);
    }

    /**
     * Hold or release the reminders of an invoice
     *
     * @param int $spaceId Workspace identifier
     * @param int $invoiceId Sales invoice identifier
     * @param string|null $reason paused, disputed, or null to release
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceReminderHold, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: The new state
     * 401: Authentication required
     * 403: Capability invoice.manage denied or module disabled
     * 404: Workspace or invoice not found
     * 409: The document is a purchase
     * 422: Unknown reason
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/invoices/{invoiceId}/reminder-hold')]
    public function hold(int $spaceId, int $invoiceId, ?string $reason = null): JSONResponse {
        return $this->respond(fn() => $this->mails->setHold($spaceId, $invoiceId, $reason));
    }

    /**
     * Pause or resume every reminder to a customer
     *
     * @param int $spaceId Workspace identifier
     * @param int $contactId Contact identifier
     * @param bool $paused True pauses, false resumes
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceContactReminders, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: The new state
     * 401: Authentication required
     * 403: Capability invoice.manage denied or module disabled
     * 404: Workspace or contact not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/contacts/{contactId}/reminders')]
    public function contact(int $spaceId, int $contactId, bool $paused): JSONResponse {
        return $this->respond(fn() => $this->mails->pauseContact($spaceId, $contactId, $paused));
    }

    protected function respond(callable $callback, int $successStatus = 200): JSONResponse {
        $response = parent::respond($callback, $successStatus);
        // Codes other controllers of the base class answer with 422.
        $status = match ($response->getData()['error'] ?? null) {
            'invoice_not_found' => Http::STATUS_NOT_FOUND,
            default => null,
        };
        if ($status !== null) {
            $response->setStatus($status);
        }
        return $response;
    }
}
