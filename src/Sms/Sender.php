<?php
namespace Nabz\Sms;

defined( 'ABSPATH' ) || exit;

use Nabz\Api\Client;
use Nabz\Settings\Options;
use Nabz\Support\Logger;

class Sender {
    private Client $client;

    public function __construct( Client $client ) {
        $this->client = $client;
    }

    /**
     * Worker calls this for each job. Today only the 'sms_send' type exists.
     * Returns the normalized backend response produced by Client::send_event().
     */
    public function dispatch( string $job_type, array $payload ): array {
        if ( $job_type !== 'sms_send' ) {
            $extension_response = apply_filters( 'nabz_dispatch_extension_job', null, $job_type, $payload );
            if ( is_array( $extension_response ) ) {
                return $extension_response;
            }
            return [ 'ok' => false, 'status' => 0, 'body' => null, 'error' => 'unknown_job_type' ];
        }
        $message_type   = (string) ( $payload['message_type'] ?? '' );
        $customer       = (string) ( $payload['customer_number'] ?? '' );
        $parameters     = isset( $payload['parameters'] ) && is_array( $payload['parameters'] ) ? $payload['parameters'] : [];
        $channel        = isset( $payload['channel'] ) ? (string) $payload['channel'] : 'sms';
        $idempotency_key = isset( $payload['idempotency_key'] ) ? (string) $payload['idempotency_key'] : '';
        if ( ! isset( $payload['parameters'] ) || ! is_array( $payload['parameters'] ) ) {
            return [ 'ok' => false, 'status' => 422, 'body' => null, 'error' => 'ساختار قدیمی صف پیامک قابل ارسال نیست.' ];
        }
        if ( $message_type === 'otp_login' ) {
            return [
                'ok'     => false,
                'status' => 410,
                'body'   => null,
                'error'  => 'کد تأیید فقط از مسیر اختصاصی OTP ارسال می‌شود.',
            ];
        }

        // Re-apply the live WordPress title at dispatch time too. This fixes
        // already-queued jobs that captured an older backend/domain value and
        // guarantees every customer/admin event uses the store's display name.
        $parameters['site_name'] = Options::site_display_name();

        // ── DEV / technical-test mode ────────────────────────────────────────
        // When NABZ_DEV is on we never text real customers. If a test number is
        // configured we DO a real send to that number (so the whole pipeline can
        // be exercised, marked «تست فنی»); otherwise we only simulate + log.
        $is_dev = defined( 'NABZ_DEV' ) && NABZ_DEV;
        if ( $is_dev ) {
            $test_to = defined( 'NABZ_DEV_TEST_NUMBER' ) && NABZ_DEV_TEST_NUMBER !== ''
                ? (string) NABZ_DEV_TEST_NUMBER
                : (string) Options::get( 'dev_test_number', '' );
            if ( $test_to === '' ) {
                // No test number → simulate only (never send to the real customer).
                Logger::info( 'dev_sms', '[تست فنی] ارسال شبیه‌سازی شد (شماره تست تنظیم نشده) — ' . $message_type . ' → ' . $customer, [
                    'parameter_keys' => array_keys( $parameters ),
                ] );
                return [ 'ok' => true, 'status' => 200, 'body' => [ 'dev' => true, 'simulated' => true ], 'error' => '' ];
            }
            // Redirect the real send to the test number.
            $customer = $test_to;
        }

        $resp = $this->client->send_event(
            $message_type,
            $customer,
            $parameters,
            $channel,
            $idempotency_key
        );

        // Full send logging: every attempt — success or failure — is mirrored to
        // the WP log so the admin panel can show the end-to-end picture next to
        // the backend's own message_logs. NOTE: the backend returns HTTP 200 even
        // when the provider rejected the message (the real outcome is in
        // body.status: sent|failed|pending), so success means HTTP-ok AND a
        // non-failed provider status — not HTTP-ok alone.
        $backend_status = is_array( $resp['body'] ?? null ) && isset( $resp['body']['status'] )
            ? (string) $resp['body']['status'] : '';
        $definitive_failures = [ 'failed', 'failed_final' ];
        $sent_ok = $resp['ok'] && ! in_array( $backend_status, $definitive_failures, true );
        if ( $resp['ok'] && in_array( $backend_status, $definitive_failures, true ) ) {
            // The v1 API intentionally returns HTTP 200 with the provider result
            // in `body.status`. Convert a definitive rejection into a local 4xx
            // outcome so Worker dead-letters it instead of reporting success.
            $resp['ok']     = false;
            $resp['status'] = 422;
            $resp['error']  = 'سرویس‌دهنده ارسال پیامک را رد کرد.';
        } elseif ( $resp['ok'] && $backend_status === 'reconciliation' ) {
            // Outcome is unknown, so keep the same idempotent job retryable.
            $resp['ok']     = false;
            $resp['status'] = 503;
            $resp['error']  = 'وضعیت ارسال هنوز قطعی نشده است.';
            $sent_ok        = false;
        }
        $dev_tag = $is_dev ? '[تست فنی] ' : '';
        $log_ctx = [
            'message_type'    => $message_type,
            'customer_number' => $customer,
            'channel'         => $channel,
            'http_status'     => (int) ( $resp['status'] ?? 0 ),
            'send_status'     => $backend_status,
            'technical_test'  => $is_dev,
            'backend'         => is_array( $resp['body'] ?? null ) ? $resp['body'] : null,
            'parameter_keys'  => array_keys( $parameters ),
        ];
        if ( $sent_ok ) {
            Logger::info( 'sms_sent', $dev_tag . 'ارسال موفق: ' . $message_type . ' → ' . $customer, $log_ctx );
        } else {
            $log_ctx['error'] = (string) ( $resp['error'] ?? '' );
            Logger::error( 'sms_failed', $dev_tag . 'ارسال ناموفق: ' . $message_type . ' → ' . $customer, $log_ctx );
        }

        // Both contracts return the post-send balance, under their own key: the
        // legacy backend a message count, nabz.business a rial wallet.
        if ( $resp['ok'] && isset( $resp['body']['sms_credit_balance'] ) ) {
            Options::set( 'sms_credit_balance', (int) $resp['body']['sms_credit_balance'] );
            return $resp;
        }
        if ( $resp['ok'] && isset( $resp['body']['wallet_balance_irr'] ) ) {
            Options::set( 'wallet_balance_irr', (int) $resp['body']['wallet_balance_irr'] );
            return $resp;
        }

        // Self-heal from license state surfaced by the send endpoint.
        $status = (int) ( $resp['status'] ?? 0 );
        $error  = (string) ( $resp['error'] ?? '' );
        // Message resolution remains a backend concern. Only a 404 explicitly
        // naming the license/domain invalidates this installation's credentials.
        $is_license_404 = $status === 404
            && ( stripos( $error, 'license' ) !== false || stripos( $error, 'domain' ) !== false );
        if ( $is_license_404 ) {
            // license/domain not found → revoked. Remove it from this site.
            $this->client->invalidate_license( $error ?: 'license/domain not found' );
        } elseif ( $status === 403 && stripos( $error, 'inactive' ) !== false ) {
            // License exists but is switched off on the backend. Deactivate locally
            // (gate → inert) but keep the key so it can be re-activated.
            Options::set( 'license_active', false );
        }
        return $resp;
    }

}
