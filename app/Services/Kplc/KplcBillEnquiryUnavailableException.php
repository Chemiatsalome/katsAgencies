<?php

namespace App\Services\Kplc;

use RuntimeException;

/**
 * Thrown by a KplcBillEnquiryProvider when a bill genuinely cannot be
 * retrieved right now — no configured integration, the provider rejected
 * the account, a network/timeout failure, or an ambiguous response. Never
 * caught and reinterpreted as "balance is zero" — see
 * UtilityKplcBillRetrievalService, which always records this as
 * status=unavailable/failed and leaves the last successful retrieval (if
 * any) exactly as it was.
 */
class KplcBillEnquiryUnavailableException extends RuntimeException {}
