<?php
namespace Nabz\Jobs;

defined( 'ABSPATH' ) || exit;

// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.NotPrepared -- Queue tables are plugin-owned $wpdb-prefix tables; dynamic placeholder lists are bounded and prepared before execution.

use Nabz\Settings\MessageEvents;
use Nabz\Settings\Options;
use Nabz\Support\LogFormatter;
use Nabz\Support\MessageCost;
use Nabz\Support\MessageText;

/**
 * Manages the wp_nabz_jobs table: enqueue, claim (Gill-style atomic lock),
 * complete, retry/backoff, dead-letter, dedupe via event_signature.
 */
class JobManager {
    public function table(): string {
        return Schema::jobs_table();
    }

    /** Prevent overlapping native queue drains, admin heartbeats and watchdogs. */
    public function acquire_worker_lock(): bool {
        global $wpdb;
        $acquired = $wpdb->get_var( $wpdb->prepare(
            'SELECT GET_LOCK(%s, 0)',
            $this->worker_lock_name()
        ) );
        return (string) $acquired === '1';
    }

    /** Release the connection-bound worker mutex after every queue tick. */
    public function release_worker_lock(): void {
        global $wpdb;
        $wpdb->get_var( $wpdb->prepare(
            'SELECT RELEASE_LOCK(%s)',
            $this->worker_lock_name()
        ) );
    }

    private function worker_lock_name(): string {
        return 'nabz_worker_' . sha1( $this->table() );
    }

    /** One async batch, including its wait and successor reservation, per site. */
    public function acquire_runner_lock(): bool {
        global $wpdb;
        return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', 'nabz_runner_' . sha1( $this->table() ) ) ) === '1';
    }

    public function release_runner_lock(): void {
        global $wpdb;
        $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', 'nabz_runner_' . sha1( $this->table() ) ) );
    }

    /**
     * Enqueue a job. If a job with the same (job_type, event_signature) already exists,
     * the insert is silently ignored — guarantees no duplicate dispatch for the same event.
     *
     * @return int|null The job id, or null when a duplicate was skipped.
     */
    public function enqueue( string $job_type, array $payload, string $event_signature, int $delay_seconds = 0, int $max_attempts = 5 ): ?int {
        global $wpdb;
        $table = $this->table();
        $now   = current_time( 'mysql', true );
        $avail = gmdate( 'Y-m-d H:i:s', time() + max( 0, $delay_seconds ) );

        // Use INSERT IGNORE-style behavior via prepare + suppress duplicate errors.
        $sql = $wpdb->prepare(
            "INSERT IGNORE INTO {$table}
             (job_type, payload, status, attempts, max_attempts, available_at, event_signature, created_at, updated_at)
             VALUES (%s, %s, 'queued', 0, %d, %s, %s, %s, %s)",
            $job_type,
            wp_json_encode( $payload ),
            max( 1, $max_attempts ),
            $avail,
            $event_signature,
            $now,
            $now
        );
        $wpdb->query( $sql );
        if ( $wpdb->insert_id ) {
            return (int) $wpdb->insert_id;
        }
        return null;
    }

    /**
     * Insert a one-shot job or refresh its payload while it is still untouched.
     *
     * A duplicate may refresh event data, but its original transport and
     * idempotency key stay authoritative even after a provider or edition change.
     * Once a worker has claimed the row, its entire payload is immutable.
     */
    public function enqueue_or_refresh_pending( string $job_type, array $payload, string $event_signature, int $delay_seconds = 0, int $max_attempts = 5 ): ?int {
        global $wpdb;
        $table   = $this->table();
        $now     = current_time( 'mysql', true );
        $avail   = gmdate( 'Y-m-d H:i:s', time() + max( 0, $delay_seconds ) );
        $encoded = wp_json_encode( $payload );
        if ( ! is_string( $encoded ) ) {
            return null;
        }

        $sql = $wpdb->prepare(
            "INSERT IGNORE INTO {$table}
             (job_type, payload, status, attempts, max_attempts, available_at, event_signature, created_at, updated_at)
             VALUES (%s, %s, 'queued', 0, %d, %s, %s, %s, %s)",
            $job_type,
            $encoded,
            max( 1, $max_attempts ),
            $avail,
            $event_signature,
            $now,
            $now
        );
        $result = $wpdb->query( $sql );
        if ( $result === false ) {
            return null;
        }
        $id = (int) $wpdb->insert_id;
        if ( $id > 0 ) {
            return $id;
        }
        $row = $this->find_by_signature( $job_type, $event_signature );
        if ( $row ) {
            $this->refresh_pending_row( $row, $payload, $avail );
        }
        return $row ? (int) $row['id'] : null;
    }

    public function find( int $id ): ?array {
        global $wpdb;
        if ( $id <= 0 ) {
            return null;
        }
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$this->table()} WHERE id=%d LIMIT 1",
            $id
        ), ARRAY_A );
        return is_array( $row ) ? $row : null;
    }

    public function find_by_signature( string $job_type, string $event_signature ): ?array {
        global $wpdb;
        if ( $job_type === '' || $event_signature === '' ) {
            return null;
        }
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$this->table()} WHERE job_type=%s AND event_signature=%s LIMIT 1",
            $job_type,
            $event_signature
        ), ARRAY_A );
        return is_array( $row ) ? $row : null;
    }

    /** Find the authoritative shipment job even when older rows used the phone in their signature. */
    public function find_sms_by_order( string $message_type, int $order_id ): ?array {
        global $wpdb;
        if ( $message_type === '' || $order_id <= 0 ) {
            return null;
        }
        $message_like = '%' . $wpdb->esc_like( '"message_type":"' . $message_type . '"' ) . '%';
        $order_like   = '%' . $wpdb->esc_like( '"order_id":"' . (string) $order_id . '"' ) . '%';
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$this->table()}
             WHERE job_type='sms_send' AND payload LIKE %s AND payload LIKE %s
             ORDER BY id ASC LIMIT 50",
            $message_like,
            $order_like
        ), ARRAY_A );
        if ( ! is_array( $rows ) ) {
            return null;
        }

        $best = null;
        $best_score = PHP_INT_MAX;
        foreach ( $rows as $row ) {
            $payload = json_decode( (string) ( $row['payload'] ?? '' ), true );
            $parameters = is_array( $payload ) && is_array( $payload['parameters'] ?? null )
                ? $payload['parameters']
                : [];
            if (
                (string) ( $payload['message_type'] ?? '' ) !== $message_type
                || (int) ( $parameters['order_id'] ?? 0 ) !== $order_id
            ) {
                continue;
            }
            $status = (string) ( $row['status'] ?? '' );
            $attempted = ! empty( $row['first_attempted_at'] ) || (int) ( $row['attempts'] ?? 0 ) > 0;
            $score = $status === 'completed' ? 0
                : ( $status === 'running' ? 1
                    : ( $attempted || $status === 'dead' ? 2 : 3 ) );
            if ( $score < $best_score ) {
                $best       = $row;
                $best_score = $score;
            }
        }
        return is_array( $best ) ? $best : null;
    }

    /** Replace a queued job by id only before its first worker claim. */
    public function refresh_pending_payload( int $id, array $payload ): bool {
        $row = $this->find( $id );
        return $row ? $this->refresh_pending_row( $row, $payload ) : false;
    }

    /** Refresh event data without allowing a settings change to reroute a saved send. */
    private function refresh_pending_row( array $row, array $payload, ?string $available_at = null ): bool {
        global $wpdb;
        $original = (string) ( $row['payload'] ?? '' );
        $stored = json_decode( $original, true );
        if ( ! is_array( $stored ) ) {
            return false;
        }
        if ( in_array( (string) ( $row['job_type'] ?? '' ), [ 'sms_send', 'messenger_send' ], true ) ) {
            $payload['sms_provider'] = $stored['sms_provider'] ?? 'nabz';
            $payload['channel'] = $stored['channel'] ?? 'sms';
            foreach ( [ 'platform', 'idempotency_key' ] as $key ) {
                if ( array_key_exists( $key, $stored ) ) {
                    $payload[ $key ] = $stored[ $key ];
                } else {
                    unset( $payload[ $key ] );
                }
            }
            if ( ! empty( $stored['platform'] ) ) {
                $payload['chat_id'] = $payload['customer_number'] ?? ( $stored['chat_id'] ?? '' );
            } elseif ( array_key_exists( 'chat_id', $stored ) ) {
                $payload['chat_id'] = $stored['chat_id'];
            } else {
                unset( $payload['chat_id'] );
            }
        }
        $encoded = wp_json_encode( $payload );
        if ( ! is_string( $encoded ) ) {
            return false;
        }
        $availability_sql = $available_at === null ? '' : ', available_at=LEAST(available_at, %s)';
        $arguments = [ $encoded, current_time( 'mysql', true ) ];
        if ( $available_at !== null ) {
            $arguments[] = $available_at;
        }
        $arguments[] = (int) $row['id'];
        $arguments[] = $original;
        // Compare the exact payload read above so a concurrent refresh cannot
        // overwrite newer data or revive a different transport. Claim guards
        // remain in the same atomic update as the payload replacement.
        $affected = $wpdb->query( $wpdb->prepare(
            "UPDATE {$this->table()}
             SET payload=%s, updated_at=%s{$availability_sql}
             WHERE id=%d AND status='queued' AND attempts=0
               AND lock_key IS NULL AND first_attempted_at IS NULL
               AND BINARY payload=%s",
            ...$arguments
        ) );
        return $affected === 1;
    }

    /** Requeue a genuinely failed one-shot job without changing its payload/key. */
    public function retry_dead( int $id ): bool {
        global $wpdb;
        if ( $id <= 0 ) {
            return false;
        }
        $affected = $wpdb->query( $wpdb->prepare(
            "UPDATE {$this->table()}
             SET status='queued', attempts=0, lock_key=NULL, locked_at=NULL,
                 last_error=NULL, available_at=%s, updated_at=%s
             WHERE id=%d AND status='dead'",
            current_time( 'mysql', true ),
            current_time( 'mysql', true ),
            $id
        ) );
        return $affected === 1;
    }

    /** Backfill the immutable marker for jobs that were attempted before the column existed. */
    public function backfill_first_attempted_at(): int {
        global $wpdb;
        return (int) $wpdb->query(
            "UPDATE {$this->table()}
             SET first_attempted_at=COALESCE(locked_at, updated_at, created_at)
             WHERE first_attempted_at IS NULL
               AND (attempts > 0 OR status IN ('running','completed','dead') OR last_error IS NOT NULL)"
        );
    }

    /** Reset jobs that look stuck (running for more than the watchdog window). */
    public function recover_stuck( int $stale_after_seconds = 30 * MINUTE_IN_SECONDS ): void {
        global $wpdb;
        $table  = $this->table();
        $cutoff = gmdate( 'Y-m-d H:i:s', time() - $stale_after_seconds );
        $wpdb->query( $wpdb->prepare(
            "UPDATE {$table}
             SET status='queued', lock_key=NULL, locked_at=NULL,
                 last_error=CONCAT('stuck reset at ', UTC_TIMESTAMP())
             WHERE status='running' AND locked_at IS NOT NULL AND locked_at < %s",
            $cutoff
        ) );
    }

    /** Serialize coalescing so concurrent requests cannot insert duplicate maintenance. */
    public function enqueue_maintenance( string $type, int $delay = 0, bool $include_running = false, bool $expedite = true ): ?int {
        global $wpdb;
        if ( strpos( $type, 'maintenance_' ) !== 0 ) {
            return null;
        }
        $lock = 'nabz_schedule_' . sha1( $this->table() . $type );
        if ( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ) !== '1' ) {
            return null;
        }
        try {
            $states = $include_running ? "'queued','running'" : "'queued'";
            $row = $wpdb->get_row( $wpdb->prepare(
                "SELECT id, status FROM {$this->table()} WHERE job_type=%s AND status IN ({$states}) ORDER BY id ASC LIMIT 1",
                $type
            ), ARRAY_A );
            if ( $row ) {
                if ( $expedite && $row['status'] === 'queued' ) {
                    $updated = $wpdb->query( $wpdb->prepare(
                        "UPDATE {$this->table()} SET available_at=LEAST(available_at, %s) WHERE id=%d AND status='queued'",
                        gmdate( 'Y-m-d H:i:s', time() + max( 0, $delay ) ), (int) $row['id']
                    ) );
                    if ( $updated === false ) {
                        return null;
                    }
                }
                return (int) $row['id'];
            }
            return $this->enqueue( $type, [], sha1( wp_generate_uuid4() ), $delay, 2147483647 );
        } finally {
            $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
        }
    }

    /** Next eligible task, including recovery of an interrupted worker. */
    public function next_available_at( array $maintenance_types, bool $delivery ): ?int {
        global $wpdb;
        $where = $this->type_condition( $maintenance_types, $delivery );
        $value = $wpdb->get_var(
            "SELECT MIN(CASE WHEN status='running' THEN DATE_ADD(locked_at, INTERVAL 30 MINUTE) ELSE available_at END)
             FROM {$this->table()} WHERE status IN ('queued','running') AND ({$where})"
        );
        return $value ? (int) strtotime( $value . ' UTC' ) : null;
    }

    /** An explicit type list isolates local maintenance from the delivery worker. */
    private function type_condition( array $types, bool $delivery ): string {
        global $wpdb;
        $conditions = [];
        if ( $delivery ) {
            $conditions[] = $wpdb->prepare( 'job_type NOT LIKE %s', $wpdb->esc_like( 'maintenance_' ) . '%' );
        }
        if ( $types ) {
            $placeholders = implode( ',', array_fill( 0, count( $types ), '%s' ) );
            $conditions[] = $wpdb->prepare( "job_type IN ({$placeholders})", array_values( $types ) );
        }
        return $conditions ? implode( ' OR ', $conditions ) : '1=0';
    }

    /**
     * Atomically claim the next runnable job. Returns the row array or null if none.
     * The atomic UPDATE is the Gill-style lock: a competing worker that issues the
     * same UPDATE between the SELECT and our UPDATE will get affected_rows==0.
     */
    public function claim_next( ?array $types = null ): ?array {
        global $wpdb;
        $table = $this->table();
        $now   = current_time( 'mysql', true );

        $where = $this->type_condition( $types ?? [], $types === null );

        // Find a candidate.
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$table}
             WHERE status='queued' AND available_at <= %s AND lock_key IS NULL AND ({$where})
             ORDER BY available_at ASC, id ASC
             LIMIT 1",
            $now
        ), ARRAY_A );
        if ( ! $row ) {
            return null;
        }
        // Serialize a maintenance claim with coalescing. Otherwise a purchase
        // can observe a queued row just as the worker starts its snapshot,
        // then incorrectly attach itself to work that is already running.
        $schedule_lock = strpos( (string) $row['job_type'], 'maintenance_' ) === 0
            ? 'nabz_schedule_' . sha1( $this->table() . $row['job_type'] )
            : '';
        if ( $schedule_lock !== '' && (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $schedule_lock ) ) !== '1' ) {
            return null;
        }
        try {
            $lock = wp_generate_uuid4();
            $affected = $wpdb->query( $wpdb->prepare(
                "UPDATE {$table}
                 SET status='running', lock_key=%s, locked_at=%s,
                     first_attempted_at=COALESCE(first_attempted_at, %s),
                     attempts=attempts+1, updated_at=%s
                 WHERE id=%d AND lock_key IS NULL AND status='queued'",
                $lock,
                $now,
                $now,
                $now,
                (int) $row['id']
            ) );
            if ( $affected !== 1 ) {
                return null; // another worker won the race
            }
            $row['lock_key']  = $lock;
            $row['locked_at'] = $now;
            $row['first_attempted_at'] = ! empty( $row['first_attempted_at'] )
                ? $row['first_attempted_at']
                : $now;
            $row['attempts']  = (int) $row['attempts'] + 1;
            $row['status']    = 'running';
            return $row;
        } finally {
            if ( $schedule_lock !== '' ) {
                $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $schedule_lock ) );
            }
        }
    }

    /** Add historical text without changing job status, timestamps or send identity. */
    public function record_message_text( int $id, array $entry ): bool {
        return $this->record_message_details( $id, $entry );
    }

    /** Record text and settled cost from the matching send log. */
    public function record_message_details( int $id, array $entry ): bool {
        global $wpdb;
        $key     = (string) ( $entry['idempotency_key'] ?? '' );
        $message = $entry['message'] ?? '';
        $source  = $entry['source'] ?? '';
        $cost    = $key !== '' ? MessageCost::billed_irr( $entry ) : null;
        $has_text = is_string( $message ) && trim( $message ) !== '' && in_array( $source, [ 'delivery', 'preview' ], true );
        if ( ! $has_text && $cost === null ) {
            return false;
        }

        $row = $this->find( $id );
        $payload = $row ? json_decode( (string) $row['payload'], true ) : null;
        if ( ! is_array( $payload ) || (string) ( $payload['idempotency_key'] ?? '' ) !== $key ) {
            return false;
        }

        $previous = $payload;
        $delivery = is_array( $payload['delivery'] ?? null ) ? $payload['delivery'] : [];
        if ( $has_text && $source === 'delivery' ) {
            $delivery['message'] = $message;
        } elseif ( $has_text && MessageText::resolve( $payload )['source'] !== 'delivery' ) {
            $payload['message_preview'] = [ 'message' => $message ];
        }
        if ( $cost !== null ) {
            $delivery['status'] = $entry['status'];
            $delivery['billed_amount_irr'] = $cost;
        }
        if ( $delivery ) {
            $payload['delivery'] = $delivery;
        }
        if ( $payload === $previous ) {
            return false;
        }

        $encoded = wp_json_encode( $payload );
        if ( ! is_string( $encoded ) ) {
            return false;
        }
        // Compare the original payload so a concurrent worker keeps its delivery update.
        return $wpdb->update( $this->table(), [ 'payload' => $encoded ],
            [ 'id' => $id, 'payload' => $row['payload'] ], [ '%s' ], [ '%d', '%s' ]
        ) === 1;
    }

    /** Persist the authoritative backend outcome before completing the job. */
    public function complete( int $id, array $result = [] ): void {
        global $wpdb;
        $updates = [
            'status'     => 'completed',
            'lock_key'   => null,
            'updated_at' => current_time( 'mysql', true ),
        ];
        $formats = [ '%s', '%s', '%s' ];

        if ( $result ) {
            $row     = $this->find( $id );
            $payload = $row ? json_decode( (string) ( $row['payload'] ?? '' ), true ) : null;
            if ( is_array( $payload ) ) {
                $delivery = [];
                foreach ( [ 'message', 'status', 'provider_message_id' ] as $key ) {
                    if ( isset( $result[ $key ] ) && is_scalar( $result[ $key ] ) ) {
                        $delivery[ $key ] = (string) $result[ $key ];
                    }
                }
                foreach ( [ 'message_id', 'parts', 'billed_amount_irr' ] as $key ) {
                    if ( isset( $result[ $key ] ) && is_numeric( $result[ $key ] ) ) {
                        $delivery[ $key ] = (int) $result[ $key ];
                    }
                }
                if ( ! empty( $result['simulated'] ) ) {
                    $delivery['simulated'] = true;
                }
                if ( $delivery ) {
                    $payload['delivery'] = $delivery;
                    $encoded = wp_json_encode( $payload );
                    if ( is_string( $encoded ) ) {
                        $updates['payload'] = $encoded;
                        $formats[]          = '%s';
                    }
                }
            }
        }

        $wpdb->update(
            $this->table(),
            $updates,
            [ 'id' => $id ],
            $formats,
            [ '%d' ]
        );
    }

    /**
     * Mark a job as failed-this-attempt: schedule a retry if attempts < max, else dead.
     */
    public function fail( int $id, string $error, int $delay_seconds, int $attempts, int $max_attempts ): void {
        global $wpdb;
        $error = LogFormatter::error( $error );
        $next_status = $attempts >= $max_attempts ? 'dead' : 'queued';
        $available_at = gmdate( 'Y-m-d H:i:s', time() + max( 1, $delay_seconds ) );
        $wpdb->update(
            $this->table(),
            [
                'status'       => $next_status,
                'lock_key'     => null,
                'last_error'   => mb_substr( $error, 0, 1000 ),
                'available_at' => $available_at,
                'updated_at'   => current_time( 'mysql', true ),
            ],
            [ 'id' => $id ],
            [ '%s', '%s', '%s', '%s', '%s' ],
            [ '%d' ]
        );
    }

    /** Requeue a transient policy/breaker delay without consuming an attempt. */
    public function reschedule_without_attempt( int $id, string $lock_key, string $error, int $delay_seconds ): void {
        global $wpdb;
        if ( $lock_key === '' ) {
            return;
        }
        $wpdb->query( $wpdb->prepare(
            "UPDATE {$this->table()}
             SET status='queued', attempts=GREATEST(0, attempts-1),
                 lock_key=NULL, locked_at=NULL, last_error=%s,
                 available_at=%s, updated_at=UTC_TIMESTAMP()
             WHERE id=%d AND status='running' AND lock_key=%s",
            mb_substr( LogFormatter::error( $error ), 0, 1000 ),
            gmdate( 'Y-m-d H:i:s', time() + max( 1, $delay_seconds ) ),
            $id,
            $lock_key
        ) );
    }

    /** Delay untouched jobs from the same campaign, for example until wallet top-up. */
    public function delay_queued_campaign( string $campaign_key, string $error, int $delay_seconds ): int {
        global $wpdb;
        if ( preg_match( '/^[a-f0-9]{40}$/', $campaign_key ) !== 1 ) {
            return 0;
        }
        $needle = '%"campaign_key":"' . $wpdb->esc_like( $campaign_key ) . '"%';
        return (int) $wpdb->query( $wpdb->prepare(
            "UPDATE {$this->table()}
             SET last_error=%s, available_at=%s, updated_at=UTC_TIMESTAMP()
             WHERE job_type='sms_send' AND status='queued' AND lock_key IS NULL
               AND payload LIKE %s",
            mb_substr( LogFormatter::error( $error ), 0, 1000 ),
            gmdate( 'Y-m-d H:i:s', time() + max( 1, $delay_seconds ) ),
            $needle
        ) );
    }

    /** Most-recent locked_at among completed/running rows; used to enforce min-gap rate limit. */
    public function last_run_unix(): int {
        global $wpdb;
        $where = $this->type_condition( [], true );
        $row = $wpdb->get_var( "SELECT MAX(locked_at) FROM {$this->table()} WHERE locked_at IS NOT NULL AND ({$where})" );
        return $row ? strtotime( $row . ' UTC' ) : 0;
    }

    public function counts_by_status(): array {
        global $wpdb;
        $rows = $wpdb->get_results( "SELECT status, COUNT(*) AS c FROM {$this->table()} GROUP BY status", ARRAY_A );
        $out = [];
        foreach ( (array) $rows as $r ) {
            $out[ $r['status'] ] = (int) $r['c'];
        }
        return $out;
    }

    /**
     * Preserve but retire queued jobs created by pre-v7 send contracts. Their
     * payloads contain a locally rendered body instead of event parameters;
     * sending them through the centralized contract could produce a blank SMS.
     */
    public function retire_legacy_sms_jobs(): int {
        global $wpdb;
        $table = $this->table();
        return (int) $wpdb->query(
            "UPDATE {$table}
             SET status='dead', lock_key=NULL, locked_at=NULL,
                 last_error='retired: legacy rendered SMS payload',
                 updated_at=UTC_TIMESTAMP()
             WHERE job_type='sms_send'
               AND status IN ('queued','running')
               AND payload NOT LIKE '%\"parameters\"%'"
        );
    }

    /** Retire unsent jobs so a new account cannot pay for the previous account’s queue. */
    public function retire_for_disconnected_account( string $reason ): int {
        global $wpdb;
        $table = $this->table();
        $error = 'لغو شد: اتصال حساب نبض قطع شد. ' . LogFormatter::error( $reason );
        $preserve = [];
        $arguments = [ mb_substr( $error, 0, 1000 ) ];
        foreach ( \Nabz\Sms\GatewaySettings::providers() as $provider => $label ) {
            $preserve[] = 'payload NOT LIKE %s';
            $arguments[] = '%' . $wpdb->esc_like( '"sms_provider":"' . $provider . '"' ) . '%';
        }
        $central_sms = implode( ' AND ', $preserve );
        return (int) $wpdb->query( $wpdb->prepare(
            "UPDATE {$table}
             SET status='dead', lock_key=NULL, locked_at=NULL,
                 last_error=%s, updated_at=UTC_TIMESTAMP()
             WHERE job_type IN ('sms_send','messenger_send') AND status IN ('queued','running')
               AND (job_type <> 'sms_send' OR ({$central_sms}))",
            ...$arguments
        ) );
    }

    /**
     * Requeue recent sends rejected by the consent rule removed in 1.1.0.
     * The narrow two-day window repairs upgrades without reviving stale campaigns.
     *
     * @return int|\WP_Error
     */
    public function retry_retired_consent_failures( int $max_age_days = 2 ) {
        global $wpdb;
        $table  = $this->table();
        $cutoff = gmdate( 'Y-m-d H:i:s', time() - max( 1, $max_age_days ) * DAY_IN_SECONDS );
        $code   = '%' . $wpdb->esc_like( 'marketing_consent_required' ) . '%';
        $text   = '%' . $wpdb->esc_like( 'رضایت صریح مشتری' ) . '%';
        $active = Options::active_message_types();
        $last_id = 0;
        $total   = 0;
        do {
            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT id, payload, attempts, event_signature, last_error, created_at, updated_at FROM {$table}
                 WHERE job_type='sms_send' AND status='dead' AND id > %d AND created_at >= %s
                   AND (last_error LIKE %s OR last_error LIKE %s)
                 ORDER BY id ASC LIMIT 500",
                $last_id,
                $cutoff,
                $code,
                $text
            ), ARRAY_A );
            if ( $wpdb->last_error !== '' || ! is_array( $rows ) ) {
                return new \WP_Error(
                    'nabz_consent_recovery_select_failed',
                    $wpdb->last_error ?: 'Could not read retired consent failures.'
                );
            }
            foreach ( $rows as $row ) {
                $last_id = max( $last_id, (int) $row['id'] );
                $payload = json_decode( (string) $row['payload'], true );
                $type    = is_array( $payload ) ? (string) ( $payload['message_type'] ?? '' ) : '';
                if (
                    $type === ''
                    || $type === 'otp_login'
                    || ! MessageEvents::customer_enabled( $type )
                    || ( ! empty( $active ) && ! in_array( $type, $active, true ) )
                ) {
                    continue;
                }
                $event_current = $this->retired_consent_event_is_current(
                    $type,
                    $payload,
                    $cutoff,
                    (string) $row['event_signature']
                );
                if ( is_wp_error( $event_current ) ) {
                    return $event_current;
                }
                if ( $event_current ) {
                    $affected = $wpdb->query( $wpdb->prepare(
                        "UPDATE {$table}
                         SET status='queued', attempts=0, lock_key=NULL, locked_at=NULL,
                             last_error=NULL, available_at=UTC_TIMESTAMP(), updated_at=UTC_TIMESTAMP()
                         WHERE id=%d AND job_type='sms_send' AND status='dead'
                           AND attempts=%d AND created_at=%s AND updated_at=%s AND last_error=%s
                           AND (last_error LIKE %s OR last_error LIKE %s)",
                        (int) $row['id'],
                        (int) $row['attempts'],
                        (string) $row['created_at'],
                        (string) $row['updated_at'],
                        (string) $row['last_error'],
                        $code,
                        $text
                    ) );
                    if ( $affected === false ) {
                        return new \WP_Error(
                            'nabz_consent_recovery_update_failed',
                            $wpdb->last_error ?: 'Could not requeue a retired consent failure.'
                        );
                    }
                    $total += (int) $affected;
                }
            }
        } while ( count( $rows ) === 500 );

        return $total;
    }

    /**
     * Do not revive one-shot messages whose underlying business event expired.
     * Only abandoned-cart failures are auto-recovered because the original cart
     * can be checked directly. Other marketing events may have expired or changed
     * since their first attempt and are left in the log for manual inspection.
     *
     * @param array<string,mixed> $payload
     * @return bool|\WP_Error
     */
    private function retired_consent_event_is_current( string $type, array $payload, string $cutoff, string $event_signature ) {
        if ( $type !== 'abandoned_cart' ) {
            return false;
        }

        if ( ! $this->table_exists( Schema::carts_table() ) ) {
            return false;
        }

        $parameters = isset( $payload['parameters'] ) && is_array( $payload['parameters'] )
            ? $payload['parameters']
            : [];
        $cart_url = (string) ( $parameters['cart_url'] ?? '' );
        global $wpdb;
        $cart_id = preg_match( '~/nbz-cart/restore/([0-9]+)/~', $cart_url, $match )
            ? (int) $match[1]
            : 0;
        $inactive_cutoff = gmdate(
            'Y-m-d H:i:s',
            time() - max( 0, (int) Options::get( 'abandoned_cart_delay_min', 7 * 60 ) ) * MINUTE_IN_SECONDS
        );
        if ( $cart_id > 0 ) {
            $carts = $wpdb->get_results( $wpdb->prepare(
                'SELECT id, cart_hash, phone FROM ' . Schema::carts_table()
                . ' WHERE id=%d AND updated_at >= %s AND updated_at <= %s LIMIT 1',
                $cart_id,
                $cutoff,
                $inactive_cutoff
            ), ARRAY_A );
        } else {
            $user_id = (int) ( $parameters['user_id'] ?? 0 );
            $mobile  = trim( (string) ( $parameters['mobile'] ?? $payload['customer_number'] ?? '' ) );
            if ( $user_id > 0 ) {
                $carts = $wpdb->get_results( $wpdb->prepare(
                    'SELECT id, cart_hash, phone FROM ' . Schema::carts_table()
                    . ' WHERE customer_id=%d AND updated_at >= %s AND updated_at <= %s ORDER BY id DESC LIMIT 20',
                    $user_id,
                    $cutoff,
                    $inactive_cutoff
                ), ARRAY_A );
            } elseif ( $mobile !== '' ) {
                $carts = $wpdb->get_results( $wpdb->prepare(
                    'SELECT id, cart_hash, phone FROM ' . Schema::carts_table()
                    . ' WHERE phone=%s AND updated_at >= %s AND updated_at <= %s ORDER BY id DESC LIMIT 20',
                    $mobile,
                    $cutoff,
                    $inactive_cutoff
                ), ARRAY_A );
            } else {
                return false;
            }
        }
        if ( $wpdb->last_error !== '' ) {
            return new \WP_Error(
                'nabz_consent_recovery_cart_check_failed',
                $wpdb->last_error
            );
        }
        $customer_number = (string) ( $payload['customer_number'] ?? '' );
        foreach ( (array) $carts as $cart ) {
            $candidate = sha1(
                'abandoned_cart|cart:' . (string) $cart['cart_hash'] . '|' . $customer_number
            );
            if ( $event_signature !== '' && hash_equals( $event_signature, $candidate ) ) {
                return true;
            }
        }
        return false;
    }

    /** Status counts scoped to a single job type (e.g. 'sms_send'). */
    public function counts_by_status_for_type( string $job_type ): array {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT status, COUNT(*) AS c FROM {$this->table()} WHERE job_type=%s GROUP BY status",
            $job_type
        ), ARRAY_A );
        $out = [];
        foreach ( (array) $rows as $r ) {
            $out[ $r['status'] ] = (int) $r['c'];
        }
        return $out;
    }

    /**
     * Most-recent jobs of a type, optionally filtered by one or more statuses. Newest first.
     *
     * @param string[] $statuses Empty array = any status.
     * @return array<int,array<string,mixed>>
     */
    public function recent_jobs( string $job_type, array $statuses = [], int $limit = 100, int $offset = 0 ): array {
        global $wpdb;
        $table    = $this->table();
        $limit    = max( 1, min( 500, $limit ) );
        $offset   = max( 0, $offset );
        $statuses = array_values( array_intersect(
            array_map( 'sanitize_key', $statuses ),
            [ 'queued', 'running', 'completed', 'failed', 'dead' ]
        ) );
        if ( count( $statuses ) >= 2 ) {
            $sql = $wpdb->prepare(
                "SELECT * FROM {$table} WHERE job_type=%s AND status IN (%s,%s) ORDER BY id DESC LIMIT %d OFFSET %d",
                $job_type,
                $statuses[0],
                $statuses[1],
                $limit,
                $offset
            );
        } elseif ( count( $statuses ) === 1 ) {
            $sql = $wpdb->prepare(
                "SELECT * FROM {$table} WHERE job_type=%s AND status=%s ORDER BY id DESC LIMIT %d OFFSET %d",
                $job_type,
                $statuses[0],
                $limit,
                $offset
            );
        } else {
            $sql = $wpdb->prepare(
                "SELECT * FROM {$table} WHERE job_type=%s ORDER BY id DESC LIMIT %d OFFSET %d",
                $job_type,
                $limit,
                $offset
            );
        }
        return (array) $wpdb->get_results( $sql, ARRAY_A );
    }

    /** Customer SMS created by this installation, including historical queue payloads. */
    public function customer_sms_jobs( array $types, int $limit, int $before = 0, bool $sent_only = false ): ?array {
        global $wpdb;
        $table = $this->table();
        $type = "CASE WHEN JSON_VALID(payload) THEN JSON_UNQUOTE(JSON_EXTRACT(payload, '$.message_type')) END";
        $where = "job_type = 'sms_send' AND {$type} <> '' AND {$type} <> %s AND {$type} NOT LIKE %s";
        $params = [ 'admin_notice', '%' . $wpdb->esc_like( '_admin' ) ];
        if ( $types ) {
            $placeholders = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
            $where .= " AND {$type} IN ({$placeholders})";
            $params = array_merge( $params, $types );
        }
        if ( $before > 0 ) {
            $where .= ' AND id < %d';
            $params[] = $before;
        }
        $order = 'id DESC';
        if ( $sent_only ) {
            $simulated = "CASE WHEN JSON_VALID(payload) THEN JSON_UNQUOTE(JSON_EXTRACT(payload, '$.delivery.simulated')) END";
            $delivery = "CASE WHEN JSON_VALID(payload) THEN JSON_UNQUOTE(JSON_EXTRACT(payload, '$.delivery.status')) END";
            $where .= " AND status = 'completed' AND COALESCE({$simulated}, '') NOT IN ('true', '1')
                AND {$delivery} IN ('sent', 'delivered')";
            $order = 'updated_at DESC, id DESC';
        }
        $params[] = max( 1, min( 100, $limit ) );
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT id, status, attempts, max_attempts, payload, last_error, available_at, updated_at, created_at
             FROM {$table} WHERE {$where} ORDER BY {$order} LIMIT %d",
            $params
        ), ARRAY_A );
        return $wpdb->last_error === '' ? $rows : null;
    }

    private function table_exists( string $table ): bool {
        global $wpdb;
        return $wpdb->get_var(
            $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) )
        ) === $table;
    }
}
