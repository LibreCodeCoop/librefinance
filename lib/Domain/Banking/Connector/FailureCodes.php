<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Banking\Connector;

use DomainException;
use OCA\LibreFinance\Domain\Banking\Connector\Http\HttpFailure;
use Throwable;

/**
 * Pure rules: the closed core code for a failed bank call, from the HTTP status
 * the bank answered. Only an answer from the bank proves a write did nothing, so
 * a write without one is "<capability>_..._unconfirmed", never "not sent".
 *
 *  read   429 rate_limited, 401/403 access_rejected, 404 not_found, else provider_unavailable
 *  write  429 rate_limited, 401/403 access_rejected, 400/404/406/422 rejected, else unconfirmed
 *         (409 too: with an idempotency key or our own id it means the object already exists)
 *  cancel 429 rate_limited, 401/403 access_rejected, 404 not_found, 400/406/409/422 rejected, else unconfirmed
 *
 * A DomainException already carrying one of the capability's codes passes through.
 */
final class FailureCodes {
    private function __construct() {
    }

    public static function read(string $capability, Throwable $e): string {
        $status = self::status($e);
        return self::known($capability, $e) ?? match (true) {
            $status === 429 => $capability . '_rate_limited',
            in_array($status, [401, 403], true) => $capability . '_access_rejected',
            $status === 404 => $capability . '_not_found',
            default => $capability . '_provider_unavailable',
        };
    }

    /** @param string $unconfirmed the capability's "may have been applied" code */
    public static function write(string $capability, Throwable $e, string $unconfirmed, ?string $notSent = null): string {
        $status = self::status($e);
        if ($status === null && $notSent !== null && $e->getMessage() === 'bank_request_not_sent') {
            return $notSent;
        }
        return self::known($capability, $e) ?? match (true) {
            $status === 429 => $capability . '_rate_limited',
            in_array($status, [401, 403], true) => $capability . '_access_rejected',
            in_array($status, [400, 404, 406, 422], true) => $capability . '_rejected',
            default => $unconfirmed,
        };
    }

    public static function cancel(string $capability, Throwable $e, string $unconfirmed): string {
        $status = self::status($e);
        return self::known($capability, $e) ?? match (true) {
            $status === 429 => $capability . '_rate_limited',
            in_array($status, [401, 403], true) => $capability . '_access_rejected',
            $status === 404 => $capability . '_not_found',
            in_array($status, [400, 406, 409, 422], true) => $capability . '_rejected',
            default => $unconfirmed,
        };
    }

    private static function status(Throwable $e): ?int {
        return $e instanceof HttpFailure ? $e->status : null;
    }

    private static function known(string $capability, Throwable $e): ?string {
        return $e instanceof DomainException && str_starts_with($e->getMessage(), $capability . '_')
            && preg_match('/^[a-z][a-z0-9_]{1,63}$/D', $e->getMessage()) ? $e->getMessage() : null;
    }
}
