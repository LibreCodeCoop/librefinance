<?php

/*
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use DomainException;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

abstract class ApiController extends Controller {
    public function __construct(string $appName, IRequest $request) {
        parent::__construct($appName, $request);
    }

    protected function respond(callable $callback, int $successStatus = 200): JSONResponse {
        try {
            return new JSONResponse($callback(), $successStatus);
        } catch (DomainException $e) {
            $code = $e->getMessage();
            $status = match ($code) {
                'authentication_required' => 401,
                'grant_revision_required' => 428,
                'permission_denied', 'self_promotion_forbidden' => 403,
                'order_not_found', 'order_event_not_found', 'quote_not_found', 'quote_link_not_found', 'invitation_not_found', 'allocation_not_found', 'unknown_policy_key', 'environment_not_found', 'space_not_found', 'account_not_found', 'bank_account_not_found', 'payment_account_not_found', 'journal_not_found', 'group_not_found', 'user_not_found', 'membership_not_found', 'contact_not_found', 'item_not_found', 'company_not_found', 'company_logo_not_found', 'contact_logo_not_found', 'account_logo_not_found', 'payment_method_not_found', 'exchange_rate_not_found', 'custom_field_not_found', 'custom_field_entity_not_found', 'module_not_found', 'category_parent_not_found', 'category_not_found', 'portal_grant_not_found', 'portal_user_not_found', 'portal_document_not_found', 'portal_upload_not_found' => 404,
                'portal_unavailable', 'portal_files_unavailable', 'portal_document_closed', 'portal_upload_decided', 'portal_upload_withdrawn', 'portal_upload_limit' => 409,
                'order_number_conflict', 'order_not_open', 'order_concurrent_change', 'order_has_events', 'order_quantity_exceeded', 'order_event_limit',
                'quote_number_conflict', 'invoice_number_conflict', 'quote_state_conflict', 'quote_expired', 'quote_is_template', 'quote_total_changed', 'quote_concurrent_change', 'quote_converted', 'quote_link_limit', 'quote_links_disabled',
                'invitation_conflict', 'invitation_expired', 'revision_conflict', 'provision_conflict', 'workspace_limit_exceeded', 'governance_group_conflict', 'category_code_conflict', 'company_workspace_occupied', 'company_tax_id_conflict', 'custom_field_key_conflict', 'module_field_locked', 'ai_preview_changed', 'fiscal_period_closed' => 409,
                'ai_task_not_found' => 404,
                'ai_provider_unavailable' => 503,
                'policy_override_forbidden', 'module_disabled', 'governance_disabled' => 403,
                'environment_suspended' => 423,
                'environment_not_suspended', 'account_has_balance', 'account_has_children', 'account_in_use', 'category_in_use', 'account_reference_busy', 'payment_method_in_use', 'idempotency_conflict', 'account_code_conflict', 'account_create_request_consumed', 'sku_conflict', 'journal_claimed', 'journal_already_claimed', 'journal_not_available', 'invoice_overpayment', 'invoice_not_issued', 'invoice_not_paid', 'payment_unlink_unavailable', 'journal_reversed', 'journal_is_reversal', 'allocation_reversed', 'invoice_tax_allocation_required', 'obligation_closed', 'amount_exceeds_balance', 'invoice_payment_via_allocation', 'invoice_obligation_unlinked', 'concurrent_change', 'invoice_concurrent_change', 'space_archived', 'space_already_archived', 'space_not_archived', 'receipt_series_in_use', 'receipt_number_conflict', 'receipt_series_exhausted', 'accrual_start_in_use' => 409,
                default => 422,
            };
            return new JSONResponse(['error' => $code], $status);
        }
    }
}
