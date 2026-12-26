<?php
namespace Nabz\Jobs;

defined( 'ABSPATH' ) || exit;

use Nabz\Events\Helpers;
use Nabz\Settings\MessageEvents;
use Nabz\Settings\Options;
use Nabz\Sms\MessageGroups;
use Nabz\Sms\SuggestedJourneys;

/**
 * Turn WordPress events into provider-agnostic SMS jobs.
 *
 * Provider IDs, titles, bodies, approval states and token slots live only on
 * the backend, which resolves message_type against its database.
 */
class Dispatcher {
    private JobManager $jobs;

    public function __construct( JobManager $jobs ) {
        $this->jobs = $jobs;
    }

    /**
     * The messenger platform this message type is routed to, or '' for SMS.
     *
     * Routing is a per-site preference and a linked line can disappear at any
     * time, so a lookup failure must degrade to SMS rather than drop the event.
     */
    private function route_for( string $message_type ): string {
        try {
            if ( \Nabz\Sms\GatewaySettings::external() ) { return ''; }
            return sanitize_key( (string) apply_filters( 'nabz_delivery_route', '', $message_type ) );
        } catch ( \Throwable $e ) {
            return '';
        }
    }

    /** SMS availability for a resolved/default payload. */
    private function sms_enabled(): bool {
        try {
            if ( \Nabz\Sms\GatewaySettings::external() ) { return true; }
            return (bool) apply_filters( 'nabz_sms_delivery_enabled', true );
        } catch ( \Throwable $e ) {
            return true;
        }
    }

    /** Explicit overrides must never degrade to another transport. */
    private function channel_available( string $channel ): bool {
        if ( \Nabz\Sms\GatewaySettings::external() ) { return $channel === 'sms' && \Nabz\Sms\GatewaySettings::ready(); }
        try {
            return (bool) apply_filters(
                'nabz_delivery_channel_available',
                $channel === 'sms',
                sanitize_key( $channel )
            );
        } catch ( \Throwable $e ) {
            return false;
        }
    }

    /**
     * @param string $message_type e.g. 'order_completed'
     * @param string $customer_number international format
     * @param array  $vars Event parameters (provider-agnostic names)
     * @param string $event_unique stable event key used for deduplication
     * @param int    $delay_seconds optional scheduling delay
     * @param bool   $queue_admin false when the producer queues a separate event for managers
     */
    public function queue( string $message_type, string $customer_number, array $vars, string $event_unique, int $delay_seconds = 0, bool $refresh_pending = false, bool $stable_event = false, ?string $channel_override = null, bool $queue_admin = true ): ?int {
        if ( ! Options::delivery_connected() ) {
            return null;
        }
        // Login/checkout OTP has a synchronous provider-managed API and must
        // never enter the generic Pattern job queue.
        if ( $message_type === 'otp_login' ) {
            return null;
        }
        $independent_admin = MessageGroups::has_admin( $message_type ) && MessageEvents::managed( $message_type );
        if ( $queue_admin && $independent_admin ) {
            $this->queue_type_admin( $message_type, $vars, $event_unique, $delay_seconds );
        }
        $manual = MessageEvents::customer_enabled( $message_type );
        $journey_generation = $manual ? '' : SuggestedJourneys::active_generation( $message_type );
        if ( ! $manual && $journey_generation === '' ) {
            return null;
        }
        $active = Options::active_message_types();
        if ( ! empty( $active ) && ! in_array( $message_type, $active, true ) ) {
            return null;
        }
        if ( trim( $customer_number ) === '' ) {
            return null;
        }
        if ( $channel_override !== null ) {
            $channel_override = sanitize_key( $channel_override );
            if ( $channel_override === '' || ! $this->channel_available( $channel_override ) ) {
                return null;
            }
        }

        if ( $queue_admin && ! $independent_admin ) {
            $this->queue_type_admin( $message_type, $vars, $event_unique, $delay_seconds );
        }

        return $this->enqueue_event(
            $message_type,
            $customer_number,
            $this->normalize_parameters( $message_type, $vars ),
            $event_unique,
            $delay_seconds,
            $refresh_pending,
            $stable_event,
            $channel_override,
            $journey_generation
        );
    }

    /**
     * Refresh an already-associated one-shot job before its first attempt.
     * The stored signature remains authoritative, so changing a phone or tracking
     * value cannot mint a second backend idempotency key.
     */
    public function refresh_pending_job( int $job_id, string $message_type, string $customer_number, array $vars ): bool {
        if ( $job_id <= 0 || trim( $customer_number ) === '' || $message_type === 'otp_login' ) {
            return false;
        }
        $job = $this->jobs->find( $job_id );
        if ( ! $job || ! in_array( (string) $job['job_type'], [ 'sms_send', 'messenger_send' ], true ) ) {
            return false;
        }
        $stored = json_decode( (string) ( $job['payload'] ?? '' ), true );
        if ( ! is_array( $stored ) || (string) ( $stored['message_type'] ?? '' ) !== $message_type ) {
            return false;
        }
        $signature = (string) ( $job['event_signature'] ?? '' );
        if ( $signature === '' ) {
            return false;
        }
        $payload = $this->event_payload(
            $message_type,
            $customer_number,
            $this->normalize_parameters( $message_type, $vars ),
            $signature
        );
        if ( $payload === null ) {
            return false;
        }
        if ( isset( $stored['journey_generation'] ) ) {
            $payload['journey_generation'] = $stored['journey_generation'];
        }
        return $this->jobs->refresh_pending_payload( $job_id, $payload );
    }

    /**
     * Queue the dedicated `{message_type}_admin` event for each configured
     * store administrator. Message construction remains entirely server-side.
     *
     * @param array<string,mixed> $vars
     */
    public function queue_type_admin( string $message_type, array $vars, string $event_unique, int $delay_seconds = 0 ): int {
        if ( ! MessageEvents::admin_enabled( $message_type ) || ! Options::delivery_connected() ) {
            return 0;
        }

        $admin_type = $message_type . '_admin';
        $active = Options::active_message_types();
        if ( MessageEvents::managed( $message_type ) && $active && ! in_array( $admin_type, $active, true ) ) {
            return 0;
        }
        $parameters = $this->normalize_parameters( $admin_type, $vars );
        $queued     = 0;
        foreach ( Options::admin_recipients() as $recipient ) {
            $phone = Helpers::normalize_phone( $recipient['phone'] );
            if ( $phone === '' ) {
                continue;
            }
            if ( $this->enqueue_event( $admin_type, $phone, $parameters, 'admin|' . $event_unique, $delay_seconds ) ) {
                $queued++;
            }
        }
        return $queued;
    }

    /**
     * Send a free-form operational notice through the backend's central
     * `admin_notice` event. The message is a value, not a locally rendered body.
     */
    public function queue_admin( string $message, string $event_unique, int $delay_seconds = 0 ): int {
        if ( ! Options::delivery_connected() || ! MessageEvents::admin_notices_enabled() ) {
            return 0;
        }
        $message = trim( $message );
        if ( $message === '' ) {
            return 0;
        }

        $queued = 0;
        foreach ( Options::admin_recipients() as $recipient ) {
            $phone = Helpers::normalize_phone( $recipient['phone'] );
            if ( $phone === '' ) {
                continue;
            }
            $name = trim( (string) $recipient['name'] );
            $parameters = $this->normalize_parameters( 'admin_notice', [
                'message' => ( $name !== '' ? $name . ' عزیز، ' : '' ) . $message,
            ] );
            if ( $this->enqueue_event( 'admin_notice', $phone, $parameters, $event_unique, $delay_seconds ) ) {
                $queued++;
            }
        }
        return $queued;
    }

    /**
     * Keep only scalar event values and add the store identity. Raw actionable URLs are intentionally kept;
     * the backend shortens only the URL parameters required by its chosen body.
     *
     * @param array<string,mixed> $vars
     * @return array<string,string>
     */
    private function normalize_parameters( string $message_type, array $vars ): array {
        $parameters = [];
        foreach ( $vars as $key => $value ) {
            if ( ! is_string( $key ) || ! is_scalar( $value ) ) {
                continue;
            }
            $parameters[ $key ] = is_bool( $value ) ? ( $value ? '1' : '0' ) : (string) $value;
        }

        $parameters['site_name'] = Options::site_display_name();

        return $parameters;
    }

    public static function event_signature( string $message_type, string $event_unique, string $customer_number, bool $stable_event = false, ?string $channel_override = null ): string {
        $identity = $stable_event ? $event_unique : $event_unique . '|' . $customer_number;
        $source   = $message_type . '|' . $identity;
        if ( $channel_override !== null ) {
            $source .= '|channel:' . sanitize_key( $channel_override );
        }
        return sha1( $source );
    }

    /** @param array<string,string> $parameters */
    private function event_payload( string $message_type, string $customer_number, array $parameters, string $signature, ?string $channel_override = null ): ?array {
        $payload = [
            'message_type'    => $message_type,
            'customer_number' => $customer_number,
            'parameters'      => $parameters,
            'channel'         => 'sms',
            'sms_provider'    => \Nabz\Sms\GatewaySettings::provider(),
            // Version the local tracking contract at enqueue time. Previously
            // attempted jobs must keep their original backend fingerprint.
            'analytics_tracking' => 1,
            // Transport metadata only; the backend never uses this for message
            // selection. Keeping it stable makes worker retries non-billable.
            'idempotency_key' => substr( hash( 'sha256', 'nabz|' . $signature ), 0, 32 ),
        ];
        if ( $channel_override !== null ) {
            $channel_override = sanitize_key( $channel_override );
            if ( $channel_override === '' || ! $this->channel_available( $channel_override ) ) {
                return null;
            }
            $platform = $channel_override === 'sms' ? '' : $channel_override;
        } else {
            $platform = $this->route_for( $message_type );
            if ( $platform === '' && ! $this->sms_enabled() ) {
                return null;
            }
        }
        if ( $platform !== '' ) {
            // Routed to a messenger. The signature — and therefore the backend
            // idempotency key — is unchanged, so switching a message type over
            // to a messenger can never bill the same event twice.
            $payload['channel']  = $platform;
            $payload['platform'] = $platform;
            $payload['chat_id']  = $customer_number;
        }
        return $payload;
    }

    /** Which queue a payload belongs in: the messenger one, or plain SMS. */
    private static function job_type_for( array $payload ): string {
        return ! empty( $payload['platform'] ) ? 'messenger_send' : 'sms_send';
    }

    /** @param array<string,string> $parameters */
    private function enqueue_event( string $message_type, string $customer_number, array $parameters, string $event_unique, int $delay_seconds, bool $refresh_pending = false, bool $stable_event = false, ?string $channel_override = null, string $journey_generation = '' ): ?int {
        $signature = self::event_signature( $message_type, $event_unique, $customer_number, $stable_event, $channel_override );
        $payload   = $this->event_payload( $message_type, $customer_number, $parameters, $signature, $channel_override );
        if ( $payload === null ) {
            return null;
        }
        if ( $journey_generation !== '' ) {
            $payload['journey_generation'] = $journey_generation;
        }
        $job_type = self::job_type_for( $payload );
        if ( $refresh_pending ) {
            return $this->jobs->enqueue_or_refresh_pending(
                $job_type,
                $payload,
                $signature,
                $delay_seconds,
                (int) Options::get( 'job_max_attempts', 5 )
            );
        }
        return $this->jobs->enqueue(
            $job_type,
            $payload,
            $signature,
            $delay_seconds,
            (int) Options::get( 'job_max_attempts', 5 )
        );
    }
}
