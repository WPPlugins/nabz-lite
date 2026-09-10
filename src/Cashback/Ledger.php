<?php
namespace Nabz\Cashback;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- This repository is the transactional boundary for plugin-owned tables; identifiers are fixed from Schema and all values are prepared.

/**
 * Transactional cashback ledger.
 *
 * Public amounts are integer Iranian rials. Mutations are serialized by the
 * customer's account row, use immutable event keys for idempotency and allocate
 * debits against the soonest-expiring grant first. A negative raw account
 * balance is permitted only after revoking cashback which was already spent;
 * later credits settle that debt before becoming spendable grants.
 */
final class Ledger {
    public const TYPE_CREDIT  = 'credit';
    public const TYPE_DEBIT   = 'debit';
    public const TYPE_RESTORE = 'restore';
    public const TYPE_REVOKE  = 'revoke';
    public const TYPE_EXPIRE  = 'expire';

    /** @var \wpdb */
    private $db;

    /** @param \wpdb|null $database Primarily injectable for focused tests. */
    public function __construct( $database = null ) {
        if ( $database === null ) {
            global $wpdb;
            $database = $wpdb;
        }
        $this->db = $database;
    }

    /**
     * Add a new expiring (or non-expiring) credit grant.
     *
     * @return array<string,mixed>|\WP_Error
     */
    public function credit( int $user_id, int $amount_irr, string $event_key, ?string $expires_at = null, array $metadata = [] ) {
        $error = $this->validate_mutation( $user_id, $amount_irr, $event_key );
        if ( $error ) {
            return $error;
        }
        $event_key = $this->normalize_event_key( $event_key );
        $expires_at = $this->normalize_datetime( $expires_at );
        if ( $expires_at instanceof \WP_Error ) {
            return $expires_at;
        }
        if ( $expires_at !== null && $expires_at <= $this->now() ) {
            return new \WP_Error( 'nabz_cashback_invalid_expiry', __( 'Cashback expiry must be in the future.', 'nabz-lite' ) );
        }

        try {
            $this->begin();
            $balance = $this->lock_account( $user_id );
            $existing = $this->find_transaction_locked( $user_id, $event_key );
            if ( $existing ) {
                if ( ! $this->same_idempotent_mutation( $existing, self::TYPE_CREDIT, $amount_irr ) ) {
                    $this->rollback();
                    return $this->idempotency_conflict();
                }
                $result = $this->transaction_result_locked( $existing, true );
                $this->commit();
                return $result;
            }

            $balance = $this->expire_all_locked( $user_id, $this->now(), $balance );
            $spendable_part = $amount_irr;
            if ( $balance < 0 ) {
                $spendable_part = max( 0, $amount_irr - min( $amount_irr, abs( $balance ) ) );
            }

            $transaction_id = $this->insert_transaction_locked(
                $user_id,
                self::TYPE_CREDIT,
                $amount_irr,
                $event_key,
                $metadata
            );
            $grant_id = $this->insert_grant_locked(
                $user_id,
                $transaction_id,
                $amount_irr,
                $spendable_part,
                $expires_at
            );
            $new_balance = $balance + $amount_irr;
            $this->set_balance_locked( $user_id, $new_balance );

            $this->commit();
            return [
                'transaction_id' => $transaction_id,
                'grant_id'       => $grant_id,
                'user_id'        => $user_id,
                'type'           => self::TYPE_CREDIT,
                'amount_irr'     => $amount_irr,
                'balance_irr'    => max( 0, $new_balance ),
                'raw_balance_irr'=> $new_balance,
                'expires_at'     => $expires_at,
                'created'        => true,
                'idempotent'     => false,
            ];
        } catch ( \Throwable $error ) {
            $this->rollback();
            return $this->database_error( $error );
        }
    }

    /**
     * Spend an exact amount. The operation fails atomically when funds are low.
     *
     * @return array<string,mixed>|\WP_Error
     */
    public function debit( int $user_id, int $amount_irr, string $event_key, array $metadata = [] ) {
        $error = $this->validate_mutation( $user_id, $amount_irr, $event_key );
        if ( $error ) {
            return $error;
        }
        $event_key = $this->normalize_event_key( $event_key );

        try {
            $this->begin();
            $balance = $this->lock_account( $user_id );
            $existing = $this->find_transaction_locked( $user_id, $event_key );
            if ( $existing ) {
                if ( ! $this->same_idempotent_mutation( $existing, self::TYPE_DEBIT, -$amount_irr ) ) {
                    $this->rollback();
                    return $this->idempotency_conflict();
                }
                $result = $this->transaction_result_locked( $existing, true );
                $this->commit();
                return $result;
            }

            $balance = $this->expire_all_locked( $user_id, $this->now(), $balance );
            if ( $balance < $amount_irr ) {
                $this->rollback();
                return new \WP_Error(
                    'nabz_cashback_insufficient_balance',
                    __( 'Cashback balance is not enough for this purchase.', 'nabz-lite' ),
                    [ 'available_irr' => max( 0, $balance ), 'requested_irr' => $amount_irr ]
                );
            }

            $transaction_id = $this->insert_transaction_locked(
                $user_id,
                self::TYPE_DEBIT,
                -$amount_irr,
                $event_key,
                $metadata
            );
            $allocations = $this->consume_grants_locked( $user_id, $amount_irr, $transaction_id );
            if ( array_sum( $allocations ) !== $amount_irr ) {
                throw new \RuntimeException( 'Cashback account and grant balances are inconsistent.' );
            }
            $new_balance = $balance - $amount_irr;
            $this->set_balance_locked( $user_id, $new_balance );

            $this->commit();
            return [
                'transaction_id' => $transaction_id,
                'grant_id'       => null,
                'user_id'        => $user_id,
                'type'           => self::TYPE_DEBIT,
                'amount_irr'     => -$amount_irr,
                'balance_irr'    => max( 0, $new_balance ),
                'raw_balance_irr'=> $new_balance,
                'allocations'    => $allocations,
                'created'        => true,
                'idempotent'     => false,
            ];
        } catch ( \Throwable $error ) {
            $this->rollback();
            return $this->database_error( $error );
        }
    }

    /**
     * Restore all or part of an earlier debit as a new grant.
     *
     * The source debit's allocations are marked as restored, preventing two
     * refunds from returning the same spent amount. A new grant is intentional:
     * the caller can provide a fair new expiry even if the original grant expired
     * while the order was pending.
     *
     * @return array<string,mixed>|\WP_Error
     */
    public function restore(
        int $user_id,
        string $debit_event_key,
        int $amount_irr,
        string $event_key,
        ?string $expires_at = null,
        array $metadata = []
    ) {
        $error = $this->validate_mutation( $user_id, $amount_irr, $event_key );
        if ( $error ) {
            return $error;
        }
        $debit_event_key = $this->normalize_event_key( $debit_event_key );
        if ( $debit_event_key === '' ) {
            return new \WP_Error( 'nabz_cashback_invalid_source', __( 'The source cashback transaction is missing.', 'nabz-lite' ) );
        }
        $event_key = $this->normalize_event_key( $event_key );
        $expires_at = $this->normalize_datetime( $expires_at );
        if ( $expires_at instanceof \WP_Error ) {
            return $expires_at;
        }
        if ( $expires_at !== null && $expires_at <= $this->now() ) {
            return new \WP_Error( 'nabz_cashback_invalid_expiry', __( 'Cashback expiry must be in the future.', 'nabz-lite' ) );
        }

        try {
            $this->begin();
            $balance = $this->lock_account( $user_id );
            $existing = $this->find_transaction_locked( $user_id, $event_key );
            if ( $existing ) {
                if ( ! $this->same_idempotent_mutation( $existing, self::TYPE_RESTORE, $amount_irr ) ) {
                    $this->rollback();
                    return $this->idempotency_conflict();
                }
                $result = $this->transaction_result_locked( $existing, true );
                $this->commit();
                return $result;
            }

            $source = $this->find_transaction_locked( $user_id, $debit_event_key );
            if ( ! $source || $source['transaction_type'] !== self::TYPE_DEBIT ) {
                $this->rollback();
                return new \WP_Error( 'nabz_cashback_invalid_source', __( 'The cashback debit to restore was not found.', 'nabz-lite' ) );
            }

            $allocations = $this->allocation_rows_locked( (int) $source['id'] );
            $restorable = 0;
            foreach ( $allocations as $allocation ) {
                $restorable += max( 0, (int) $allocation['amount_irr'] - (int) $allocation['restored_irr'] );
            }
            if ( $restorable < $amount_irr ) {
                $this->rollback();
                return new \WP_Error(
                    'nabz_cashback_restore_exceeds_debit',
                    __( 'The requested cashback restoration is larger than the unrestored debit.', 'nabz-lite' ),
                    [ 'restorable_irr' => $restorable, 'requested_irr' => $amount_irr ]
                );
            }

            $remaining_to_mark = $amount_irr;
            foreach ( $allocations as $allocation ) {
                if ( $remaining_to_mark <= 0 ) {
                    break;
                }
                $open = max( 0, (int) $allocation['amount_irr'] - (int) $allocation['restored_irr'] );
                $part = min( $open, $remaining_to_mark );
                if ( $part <= 0 ) {
                    continue;
                }
                $this->checked_query( $this->db->prepare(
                    'UPDATE ' . Schema::allocations_table() . ' SET restored_irr = restored_irr + %d WHERE id = %d',
                    $part,
                    (int) $allocation['id']
                ) );
                $remaining_to_mark -= $part;
            }

            $balance = $this->expire_all_locked( $user_id, $this->now(), $balance );
            $spendable_part = $amount_irr;
            if ( $balance < 0 ) {
                $spendable_part = max( 0, $amount_irr - min( $amount_irr, abs( $balance ) ) );
            }
            $metadata['source_transaction_id'] = (int) $source['id'];
            $transaction_id = $this->insert_transaction_locked(
                $user_id,
                self::TYPE_RESTORE,
                $amount_irr,
                $event_key,
                $metadata
            );
            $grant_id = $this->insert_grant_locked(
                $user_id,
                $transaction_id,
                $amount_irr,
                $spendable_part,
                $expires_at
            );
            $new_balance = $balance + $amount_irr;
            $this->set_balance_locked( $user_id, $new_balance );

            $this->commit();
            return [
                'transaction_id' => $transaction_id,
                'grant_id'       => $grant_id,
                'user_id'        => $user_id,
                'type'           => self::TYPE_RESTORE,
                'amount_irr'     => $amount_irr,
                'balance_irr'    => max( 0, $new_balance ),
                'raw_balance_irr'=> $new_balance,
                'expires_at'     => $expires_at,
                'created'        => true,
                'idempotent'     => false,
            ];
        } catch ( \Throwable $error ) {
            $this->rollback();
            return $this->database_error( $error );
        }
    }

    /**
     * Revoke part of a credit, normally after an order refund.
     *
     * Unspent value is consumed from the source grant first, then FIFO from
     * other grants. Already-spent value may create a negative raw balance which
     * future credits automatically settle. Value that had already expired is
     * only marked revoked and is not charged twice.
     *
     * @return array<string,mixed>|\WP_Error
     */
    public function revoke(
        int $user_id,
        string $credit_event_key,
        int $amount_irr,
        string $event_key,
        array $metadata = []
    ) {
        $error = $this->validate_mutation( $user_id, $amount_irr, $event_key );
        if ( $error ) {
            return $error;
        }
        $credit_event_key = $this->normalize_event_key( $credit_event_key );
        if ( $credit_event_key === '' ) {
            return new \WP_Error( 'nabz_cashback_invalid_source', __( 'The source cashback credit is missing.', 'nabz-lite' ) );
        }
        $event_key = $this->normalize_event_key( $event_key );

        try {
            $this->begin();
            $balance = $this->lock_account( $user_id );
            $existing = $this->find_transaction_locked( $user_id, $event_key );
            if ( $existing ) {
                $stored_metadata = json_decode( (string) ( $existing['metadata'] ?? '' ), true );
                $stored_revoke = is_array( $stored_metadata ) && isset( $stored_metadata['revoked_amount_irr'] )
                    ? (int) $stored_metadata['revoked_amount_irr']
                    : abs( (int) $existing['amount_irr'] );
                if ( $existing['transaction_type'] !== self::TYPE_REVOKE || $stored_revoke !== $amount_irr ) {
                    $this->rollback();
                    return $this->idempotency_conflict();
                }
                $result = $this->transaction_result_locked( $existing, true );
                $this->commit();
                return $result;
            }

            $source = $this->find_transaction_locked( $user_id, $credit_event_key );
            if ( ! $source || ! in_array( $source['transaction_type'], [ self::TYPE_CREDIT, self::TYPE_RESTORE ], true ) ) {
                $this->rollback();
                return new \WP_Error( 'nabz_cashback_invalid_source', __( 'The cashback credit to revoke was not found.', 'nabz-lite' ) );
            }
            $grant = $this->db->get_row(
                $this->db->prepare(
                    'SELECT * FROM ' . Schema::grants_table() . ' WHERE credit_transaction_id = %d AND user_id = %d FOR UPDATE',
                    (int) $source['id'],
                    $user_id
                ),
                ARRAY_A
            );
            if ( ! is_array( $grant ) ) {
                throw new \RuntimeException( 'Cashback source grant is missing.' );
            }
            $revocable = max( 0, (int) $grant['amount_irr'] - (int) $grant['revoked_irr'] );
            if ( $revocable < $amount_irr ) {
                $this->rollback();
                return new \WP_Error(
                    'nabz_cashback_revoke_exceeds_credit',
                    __( 'The requested cashback reversal is larger than the remaining credited amount.', 'nabz-lite' ),
                    [ 'revocable_irr' => $revocable, 'requested_irr' => $amount_irr ]
                );
            }

            $balance = $this->expire_all_locked( $user_id, $this->now(), $balance );
            $expired_total = (int) $this->db->get_var( $this->db->prepare(
                'SELECT COALESCE(SUM(a.amount_irr), 0) FROM ' . Schema::allocations_table() . ' a INNER JOIN ' . Schema::transactions_table() . ' t ON t.id = a.transaction_id WHERE a.grant_id = %d AND t.transaction_type = %s',
                (int) $grant['id'],
                self::TYPE_EXPIRE
            ) );
            $expired_already_voided = min( $expired_total, (int) $grant['expired_revoke_irr'] );
            $voided_expired = min( $amount_irr, max( 0, $expired_total - $expired_already_voided ) );
            $balance_debit = $amount_irr - $voided_expired;

            $metadata['source_transaction_id'] = (int) $source['id'];
            $metadata['revoked_amount_irr']     = $amount_irr;
            $metadata['voided_expired_irr']     = $voided_expired;
            $transaction_id = $this->insert_transaction_locked(
                $user_id,
                self::TYPE_REVOKE,
                -$balance_debit,
                $event_key,
                $metadata
            );

            $spendable = min( $balance_debit, max( 0, $balance ) );
            $allocations = $spendable > 0
                ? $this->consume_grants_locked( $user_id, $spendable, $transaction_id, (int) $grant['id'] )
                : [];
            if ( array_sum( $allocations ) !== $spendable ) {
                throw new \RuntimeException( 'Cashback account and grant balances are inconsistent.' );
            }

            $new_revoked         = (int) $grant['revoked_irr'] + $amount_irr;
            $new_expired_revoked = (int) $grant['expired_revoke_irr'] + $voided_expired;
            $current_grant = $this->db->get_row( $this->db->prepare(
                'SELECT remaining_irr, status FROM ' . Schema::grants_table() . ' WHERE id = %d FOR UPDATE',
                (int) $grant['id']
            ), ARRAY_A );
            $current_remaining = (int) ( $current_grant['remaining_irr'] ?? 0 );
            $status = $new_revoked >= (int) $grant['amount_irr']
                ? 'revoked'
                : ( $current_remaining > 0 ? 'active' : (string) ( $current_grant['status'] ?? $grant['status'] ) );
            $this->checked_query( $this->db->prepare(
                'UPDATE ' . Schema::grants_table() . ' SET revoked_irr = %d, expired_revoke_irr = %d, status = %s, updated_at = %s WHERE id = %d',
                $new_revoked,
                $new_expired_revoked,
                $status,
                $this->now(),
                (int) $grant['id']
            ) );

            $new_balance = $balance - $balance_debit;
            $this->set_balance_locked( $user_id, $new_balance );
            $this->commit();
            return [
                'transaction_id'  => $transaction_id,
                'grant_id'        => null,
                'user_id'         => $user_id,
                'type'            => self::TYPE_REVOKE,
                'amount_irr'      => -$balance_debit,
                'revoked_irr'     => $amount_irr,
                'voided_expired_irr' => $voided_expired,
                'balance_irr'     => max( 0, $new_balance ),
                'raw_balance_irr' => $new_balance,
                'allocations'     => $allocations,
                'created'         => true,
                'idempotent'      => false,
            ];
        } catch ( \Throwable $error ) {
            $this->rollback();
            return $this->database_error( $error );
        }
    }

    /**
     * Expire a customer's due grants in a bounded transaction.
     *
     * @return array<string,mixed>|\WP_Error
     */
    public function expire_due( int $user_id, ?string $as_of = null, int $limit = 100 ) {
        if ( $user_id <= 0 ) {
            return new \WP_Error( 'nabz_cashback_invalid_user', __( 'A registered customer is required for cashback.', 'nabz-lite' ) );
        }
        $as_of = $this->normalize_datetime( $as_of ) ?: $this->now();
        if ( $as_of instanceof \WP_Error ) {
            return $as_of;
        }
        $limit = max( 1, min( 1000, $limit ) );

        try {
            $this->begin();
            $balance = $this->lock_account( $user_id );
            $expired = $this->expire_locked( $user_id, $as_of, $limit, $balance );
            $new_balance = $this->raw_balance_locked( $user_id );
            $this->commit();
            return [
                'user_id'        => $user_id,
                'expired_irr'    => (int) $expired['amount_irr'],
                'transaction_ids'=> $expired['transaction_ids'],
                'scanned'        => (int) $expired['scanned'],
                'balance_irr'    => max( 0, $new_balance ),
                'raw_balance_irr'=> $new_balance,
                'has_more'       => (int) $expired['scanned'] >= $limit,
            ];
        } catch ( \Throwable $error ) {
            $this->rollback();
            return $this->database_error( $error );
        }
    }

    /**
     * Expire due grants across customers, bounded by number of grants.
     *
     * @return array<string,mixed>|\WP_Error
     */
    public function expire_all_due( ?string $as_of = null, int $limit = 100 ) {
        $as_of = $this->normalize_datetime( $as_of ) ?: $this->now();
        if ( $as_of instanceof \WP_Error ) {
            return $as_of;
        }
        $limit = max( 1, min( 1000, $limit ) );
        $user_ids = $this->db->get_col( $this->db->prepare(
            'SELECT user_id, MIN(expires_at) AS next_expiry FROM ' . Schema::grants_table() . " WHERE status = 'active' AND remaining_irr > 0 AND expires_at IS NOT NULL AND expires_at <= %s GROUP BY user_id ORDER BY next_expiry ASC LIMIT %d",
            $as_of,
            $limit
        ) );
        if ( ! is_array( $user_ids ) ) {
            return new \WP_Error( 'nabz_cashback_db_error', __( 'Could not scan expiring cashback grants.', 'nabz-lite' ) );
        }

        $total = 0;
        $transactions = [];
        $scanned = 0;
        $remaining = $limit;
        foreach ( $user_ids as $user_id ) {
            if ( $remaining <= 0 ) {
                break;
            }
            $result = $this->expire_due( (int) $user_id, $as_of, $remaining );
            if ( $result instanceof \WP_Error ) {
                return $result;
            }
            $total += (int) $result['expired_irr'];
            $transactions = array_merge( $transactions, $result['transaction_ids'] );
            $scanned += (int) $result['scanned'];
            $remaining -= (int) $result['scanned'];
        }
        return [
            'expired_irr'     => $total,
            'transaction_ids' => $transactions,
            'processed'       => $scanned,
            'has_more'        => $scanned >= $limit,
        ];
    }

    /** Spendable balance; due grants are expired first by default. */
    public function balance( int $user_id, bool $expire_due = true ): int {
        if ( $user_id <= 0 ) {
            return 0;
        }
        if ( $expire_due ) {
            for ( $batch = 0; $batch < 100; $batch++ ) {
                $expired = $this->expire_due( $user_id, null, 1000 );
                if ( $expired instanceof \WP_Error || empty( $expired['has_more'] ) ) {
                    break;
                }
            }
        }
        $balance = $this->db->get_var( $this->db->prepare(
            'SELECT balance_irr FROM ' . Schema::accounts_table() . ' WHERE user_id = %d',
            $user_id
        ) );
        return max( 0, (int) $balance );
    }

    /** Signed account balance, including any debt created by a reversal. */
    public function raw_balance( int $user_id, bool $expire_due = true ): int {
        if ( $expire_due ) {
            $this->balance( $user_id, true );
        }
        return (int) $this->db->get_var( $this->db->prepare(
            'SELECT balance_irr FROM ' . Schema::accounts_table() . ' WHERE user_id = %d',
            $user_id
        ) );
    }

    /** @return array<string,mixed>|null */
    public function transaction_by_event( int $user_id, string $event_key ): ?array {
        if ( $user_id <= 0 || trim( $event_key ) === '' ) {
            return null;
        }
        $row = $this->db->get_row( $this->db->prepare(
            'SELECT t.*, g.id AS grant_id, g.expires_at AS grant_expires_at FROM ' . Schema::transactions_table() . ' t LEFT JOIN ' . Schema::grants_table() . ' g ON g.credit_transaction_id = t.id WHERE t.user_id = %d AND t.event_key = %s LIMIT 1',
            $user_id,
            $this->normalize_event_key( $event_key )
        ), ARRAY_A );
        return is_array( $row ) ? $this->hydrate_transaction( $row ) : null;
    }

    /**
     * Authoritative state of a credit/restore source, independent of order meta.
     *
     * @return array<string,mixed>|null
     */
    public function credit_state_by_event( int $user_id, string $event_key ): ?array {
        $transaction = $this->transaction_by_event( $user_id, $event_key );
        if ( ! $transaction || ! in_array( $transaction['type'], [ self::TYPE_CREDIT, self::TYPE_RESTORE ], true ) ) {
            return null;
        }
        $grant_id = (int) ( $transaction['grant_id'] ?? 0 );
        if ( $grant_id <= 0 ) {
            return null;
        }
        $grant = $this->db->get_row( $this->db->prepare(
            'SELECT amount_irr, remaining_irr, revoked_irr, expires_at, status FROM ' . Schema::grants_table() . ' WHERE id = %d LIMIT 1',
            $grant_id
        ), ARRAY_A );
        if ( ! is_array( $grant ) ) {
            return null;
        }
        return [
            'transaction_id' => (int) $transaction['id'],
            'grant_id'       => $grant_id,
            'event_key'      => (string) $transaction['event_key'],
            'credited_irr'   => max( 0, (int) $grant['amount_irr'] ),
            'remaining_irr'  => max( 0, (int) $grant['remaining_irr'] ),
            'revoked_irr'    => max( 0, (int) $grant['revoked_irr'] ),
            'expires_at'     => empty( $grant['expires_at'] ) ? null : (string) $grant['expires_at'],
            'status'         => (string) $grant['status'],
            'metadata'       => (array) ( $transaction['metadata'] ?? [] ),
        ];
    }

    /**
     * Find the newest deterministic earning grant for an order.
     *
     * @return array<string,mixed>|null
     */
    public function latest_order_credit_state( int $user_id, int $order_id ): ?array {
        if ( $user_id <= 0 || $order_id <= 0 ) {
            return null;
        }
        $prefix = 'cashback:earn:order:' . $order_id;
        $event_key = $this->db->get_var( $this->db->prepare(
            'SELECT event_key FROM ' . Schema::transactions_table() . ' WHERE user_id = %d AND order_id = %d AND transaction_type = %s AND event_key LIKE %s ORDER BY id DESC LIMIT 1',
            $user_id,
            $order_id,
            self::TYPE_CREDIT,
            $this->db->esc_like( $prefix ) . '%'
        ) );
        if ( ! is_string( $event_key ) || $event_key === '' ) {
            return null;
        }
        $state = $this->credit_state_by_event( $user_id, $event_key );
        if ( ! $state ) {
            return null;
        }
        $state['generation'] = preg_match( '/:g(\d+)$/', $event_key, $matches )
            ? max( 0, (int) $matches[1] )
            : 0;
        return $state;
    }

    /**
     * Authoritative restoration state of a debit source.
     *
     * @return array<string,mixed>|null
     */
    public function debit_state_by_event( int $user_id, string $event_key ): ?array {
        $transaction = $this->transaction_by_event( $user_id, $event_key );
        if ( ! $transaction || $transaction['type'] !== self::TYPE_DEBIT ) {
            return null;
        }
        $totals = $this->db->get_row( $this->db->prepare(
            'SELECT COALESCE(SUM(amount_irr), 0) AS allocated_irr, COALESCE(SUM(restored_irr), 0) AS restored_irr FROM ' . Schema::allocations_table() . ' WHERE transaction_id = %d',
            (int) $transaction['id']
        ), ARRAY_A );
        $spent    = abs( (int) $transaction['amount_irr'] );
        $restored = min( $spent, max( 0, (int) ( $totals['restored_irr'] ?? 0 ) ) );
        return [
            'transaction_id' => (int) $transaction['id'],
            'event_key'      => (string) $transaction['event_key'],
            'spent_irr'      => $spent,
            'allocated_irr'  => max( 0, (int) ( $totals['allocated_irr'] ?? 0 ) ),
            'restored_irr'   => $restored,
            'remaining_irr'  => max( 0, $spent - $restored ),
            'metadata'       => (array) ( $transaction['metadata'] ?? [] ),
        ];
    }

    /**
     * Find the newest deterministic wallet reservation for an order.
     *
     * @return array<string,mixed>|null
     */
    public function latest_order_spend_state( int $user_id, int $order_id ): ?array {
        if ( $user_id <= 0 || $order_id <= 0 ) {
            return null;
        }
        $prefix = 'cashback:spend:order:' . $order_id . ':g';
        $event_key = $this->db->get_var( $this->db->prepare(
            'SELECT event_key FROM ' . Schema::transactions_table() . ' WHERE user_id = %d AND order_id = %d AND transaction_type = %s AND event_key LIKE %s ORDER BY id DESC LIMIT 1',
            $user_id,
            $order_id,
            self::TYPE_DEBIT,
            $this->db->esc_like( $prefix ) . '%'
        ) );
        if ( ! is_string( $event_key ) || $event_key === '' ) {
            return null;
        }
        $state = $this->debit_state_by_event( $user_id, $event_key );
        if ( ! $state ) {
            return null;
        }
        $state['generation'] = preg_match( '/:g(\d+)$/', $event_key, $matches )
            ? max( 0, (int) $matches[1] )
            : 0;
        return $state;
    }

    /** @return array<int,array<string,mixed>> */
    public function transactions( int $user_id, int $limit = 20, int $offset = 0 ): array {
        if ( $user_id <= 0 ) {
            return [];
        }
        $limit  = max( 1, min( 100, $limit ) );
        $offset = max( 0, $offset );
        $rows = $this->db->get_results( $this->db->prepare(
            'SELECT t.*, g.id AS grant_id, g.expires_at AS grant_expires_at FROM ' . Schema::transactions_table() . ' t LEFT JOIN ' . Schema::grants_table() . ' g ON g.credit_transaction_id = t.id WHERE t.user_id = %d ORDER BY t.id DESC LIMIT %d OFFSET %d',
            $user_id,
            $limit,
            $offset
        ), ARRAY_A );
        if ( ! is_array( $rows ) ) {
            return [];
        }
        return array_map( [ $this, 'hydrate_transaction' ], $rows );
    }

    /**
     * Return the first future expiry and the total expiring at that instant.
     *
     * @return array{amount_irr:int,expires_at:string,grant_count:int}|null
     */
    public function next_expiry( int $user_id, bool $expire_due = true ): ?array {
        if ( $user_id <= 0 ) {
            return null;
        }
        if ( $expire_due ) {
            $this->balance( $user_id, true );
        }
        $date = $this->db->get_var( $this->db->prepare(
            'SELECT MIN(expires_at) FROM ' . Schema::grants_table() . " WHERE user_id = %d AND status = 'active' AND remaining_irr > 0 AND expires_at IS NOT NULL AND expires_at > %s",
            $user_id,
            $this->now()
        ) );
        if ( ! is_string( $date ) || $date === '' ) {
            return null;
        }
        $row = $this->db->get_row( $this->db->prepare(
            'SELECT COALESCE(SUM(remaining_irr), 0) AS amount_irr, COUNT(*) AS grant_count FROM ' . Schema::grants_table() . " WHERE user_id = %d AND status = 'active' AND remaining_irr > 0 AND expires_at = %s",
            $user_id,
            $date
        ), ARRAY_A );
        return [
            'amount_irr'  => (int) ( $row['amount_irr'] ?? 0 ),
            'expires_at'  => $date,
            'grant_count' => (int) ( $row['grant_count'] ?? 0 ),
        ];
    }

    /**
     * Find active grants nearing expiry which have not had a reminder claimed.
     *
     * This is deliberately a read operation. The Pro listener should publish or
     * enqueue its message first and call mark_expiry_notices() only after that
     * operation succeeds, so a transient messaging failure remains retryable.
     *
     * @return array<int,array<string,mixed>>
     */
    public function expiring_grants( int $within_days, int $limit = 100 ): array {
        $within_days = max( 1, min( 365, $within_days ) );
        $limit       = max( 1, min( 500, $limit ) );
        $now         = $this->now();
        $until       = gmdate( 'Y-m-d H:i:s', time() + $within_days * DAY_IN_SECONDS );
        $rows = $this->db->get_results( $this->db->prepare(
            'SELECT g.id, g.user_id, g.credit_transaction_id, g.amount_irr, g.remaining_irr, g.expires_at, g.created_at, a.balance_irr FROM ' . Schema::grants_table() . ' g INNER JOIN ' . Schema::accounts_table() . " a ON a.user_id = g.user_id WHERE g.status = 'active' AND g.remaining_irr > 0 AND g.expires_at IS NOT NULL AND g.expires_at > %s AND g.expires_at <= %s AND g.expiry_notice_sent_at IS NULL ORDER BY g.expires_at ASC, g.id ASC LIMIT %d",
            $now,
            $until,
            $limit
        ), ARRAY_A );
        if ( ! is_array( $rows ) ) {
            return [];
        }
        return array_map( static function ( array $row ): array {
            return [
                'grant_id'              => (int) $row['id'],
                'user_id'               => (int) $row['user_id'],
                'credit_transaction_id' => (int) $row['credit_transaction_id'],
                'amount_irr'             => (int) $row['amount_irr'],
                'remaining_irr'          => (int) $row['remaining_irr'],
                'balance_irr'            => max( 0, (int) $row['balance_irr'] ),
                'expires_at'             => (string) $row['expires_at'],
                'created_at'             => (string) $row['created_at'],
            ];
        }, $rows );
    }

    /**
     * Atomically claim an expiry reminder after a listener enqueued it.
     *
     * Returning false when no Pro listener is installed prevents the free core
     * from consuming reminder state that a later Pro activation should receive.
     */
    public function mark_expiry_notices( array $grant_ids ): bool {
        $grant_ids = array_values( array_unique( array_filter(
            array_map( 'intval', $grant_ids ),
            static fn ( int $grant_id ): bool => $grant_id > 0
        ) ) );
        sort( $grant_ids, SORT_NUMERIC );
        if ( ! $grant_ids ) {
            return false;
        }
        if ( function_exists( 'has_action' ) && ! has_action( 'nabz_cashback_expiring' ) ) {
            return false;
        }
        try {
            $this->begin();
            $placeholders = implode( ',', array_fill( 0, count( $grant_ids ), '%d' ) );
            $rows = $this->db->get_results( $this->db->prepare(
                'SELECT id, status, remaining_irr, expiry_notice_sent_at FROM ' . Schema::grants_table() . " WHERE id IN ({$placeholders}) ORDER BY id ASC FOR UPDATE",
                ...$grant_ids
            ), ARRAY_A );
            if ( ! is_array( $rows ) || count( $rows ) !== count( $grant_ids ) ) {
                $this->rollback();
                return false;
            }

            $already_marked = 0;
            foreach ( $rows as $row ) {
                if ( ! empty( $row['expiry_notice_sent_at'] ) ) {
                    $already_marked++;
                    continue;
                }
                if ( (string) $row['status'] !== 'active' || (int) $row['remaining_irr'] <= 0 ) {
                    $this->rollback();
                    return false;
                }
            }
            if ( $already_marked === count( $rows ) ) {
                $this->rollback();
                return false;
            }
            // A partially marked set must not be completed under a queue job
            // whose payload describes a different grant group.
            if ( $already_marked > 0 ) {
                $this->rollback();
                return false;
            }

            $now = $this->now();
            $updated = $this->checked_query( $this->db->prepare(
                'UPDATE ' . Schema::grants_table() . " SET expiry_notice_sent_at = %s, updated_at = %s WHERE id IN ({$placeholders}) AND status = 'active' AND remaining_irr > 0 AND expiry_notice_sent_at IS NULL",
                $now,
                $now,
                ...$grant_ids
            ) );
            if ( $updated !== count( $grant_ids ) ) {
                throw new \RuntimeException( 'Cashback expiry reminder claim was not atomic.' );
            }
            $this->commit();
            return true;
        } catch ( \Throwable $error ) {
            $this->rollback();
            return false;
        }
    }

    /** Backward-compatible one-grant adapter. */
    public function mark_expiry_notice( int $grant_id ): bool {
        return $this->mark_expiry_notices( [ $grant_id ] );
    }

    /** Permanently erase one customer's local cashback records. */
    public function erase_user( int $user_id ) {
        if ( $user_id <= 0 ) {
            return false;
        }
        try {
            $this->begin();
            $this->lock_account( $user_id );
            $transaction_ids = $this->db->get_col( $this->db->prepare(
                'SELECT id FROM ' . Schema::transactions_table() . ' WHERE user_id = %d FOR UPDATE',
                $user_id
            ) );
            $grant_ids = $this->db->get_col( $this->db->prepare(
                'SELECT id FROM ' . Schema::grants_table() . ' WHERE user_id = %d FOR UPDATE',
                $user_id
            ) );
            $ids = array_values( array_unique( array_merge( array_map( 'intval', (array) $transaction_ids ), array_map( 'intval', (array) $grant_ids ) ) ) );
            if ( $transaction_ids ) {
                $placeholders = implode( ',', array_fill( 0, count( $transaction_ids ), '%d' ) );
                $this->checked_query( $this->db->prepare(
                    'DELETE FROM ' . Schema::allocations_table() . " WHERE transaction_id IN ({$placeholders})",
                    ...array_map( 'intval', $transaction_ids )
                ) );
            }
            if ( $grant_ids ) {
                $placeholders = implode( ',', array_fill( 0, count( $grant_ids ), '%d' ) );
                $this->checked_query( $this->db->prepare(
                    'DELETE FROM ' . Schema::allocations_table() . " WHERE grant_id IN ({$placeholders})",
                    ...array_map( 'intval', $grant_ids )
                ) );
            }
            $this->checked_query( $this->db->prepare( 'DELETE FROM ' . Schema::grants_table() . ' WHERE user_id = %d', $user_id ) );
            $this->checked_query( $this->db->prepare( 'DELETE FROM ' . Schema::transactions_table() . ' WHERE user_id = %d', $user_id ) );
            $this->checked_query( $this->db->prepare( 'DELETE FROM ' . Schema::accounts_table() . ' WHERE user_id = %d', $user_id ) );
            $this->commit();
            return ! empty( $ids ) || $transaction_ids !== [] || $grant_ids !== [];
        } catch ( \Throwable $error ) {
            $this->rollback();
            return $this->database_error( $error );
        }
    }

    /** @return \WP_Error|null */
    private function validate_mutation( int $user_id, int $amount_irr, string $event_key ) {
        if ( $user_id <= 0 ) {
            return new \WP_Error( 'nabz_cashback_invalid_user', __( 'A registered customer is required for cashback.', 'nabz-lite' ) );
        }
        if ( $amount_irr <= 0 ) {
            return new \WP_Error( 'nabz_cashback_invalid_amount', __( 'Cashback amount must be greater than zero.', 'nabz-lite' ) );
        }
        if ( $this->normalize_event_key( $event_key ) === '' ) {
            return new \WP_Error( 'nabz_cashback_invalid_event', __( 'A unique cashback event key is required.', 'nabz-lite' ) );
        }
        return null;
    }

    private function begin(): void {
        $this->checked_query( 'START TRANSACTION' );
    }

    private function commit(): void {
        $this->checked_query( 'COMMIT' );
    }

    private function rollback(): void {
        // Do not let a secondary rollback error hide the original failure.
        $this->db->query( 'ROLLBACK' );
    }

    private function checked_query( string $sql ): int {
        $result = $this->db->query( $sql );
        if ( $result === false ) {
            throw new \RuntimeException( 'Cashback database query failed: ' . esc_html( (string) $this->db->last_error ) );
        }
        return (int) $result;
    }

    /** Insert the account if needed and lock it; returns its signed balance. */
    private function lock_account( int $user_id ): int {
        $now = $this->now();
        $this->checked_query( $this->db->prepare(
            'INSERT IGNORE INTO ' . Schema::accounts_table() . ' (user_id, balance_irr, created_at, updated_at) VALUES (%d, 0, %s, %s)',
            $user_id,
            $now,
            $now
        ) );
        $balance = $this->db->get_var( $this->db->prepare(
            'SELECT balance_irr FROM ' . Schema::accounts_table() . ' WHERE user_id = %d FOR UPDATE',
            $user_id
        ) );
        if ( $balance === null ) {
            throw new \RuntimeException( 'Cashback account could not be locked.' );
        }
        return (int) $balance;
    }

    private function raw_balance_locked( int $user_id ): int {
        return (int) $this->db->get_var( $this->db->prepare(
            'SELECT balance_irr FROM ' . Schema::accounts_table() . ' WHERE user_id = %d FOR UPDATE',
            $user_id
        ) );
    }

    private function set_balance_locked( int $user_id, int $balance ): void {
        $this->checked_query( $this->db->prepare(
            'UPDATE ' . Schema::accounts_table() . ' SET balance_irr = %d, updated_at = %s WHERE user_id = %d',
            $balance,
            $this->now(),
            $user_id
        ) );
    }

    /** @return array<string,mixed>|null */
    private function find_transaction_locked( int $user_id, string $event_key ): ?array {
        $row = $this->db->get_row( $this->db->prepare(
            'SELECT * FROM ' . Schema::transactions_table() . ' WHERE user_id = %d AND event_key = %s LIMIT 1 FOR UPDATE',
            $user_id,
            $event_key
        ), ARRAY_A );
        return is_array( $row ) ? $row : null;
    }

    private function insert_transaction_locked( int $user_id, string $type, int $amount_irr, string $event_key, array $metadata ): int {
        $order_id  = isset( $metadata['order_id'] ) ? max( 0, (int) $metadata['order_id'] ) : null;
        $refund_id = isset( $metadata['refund_id'] ) ? max( 0, (int) $metadata['refund_id'] ) : null;
        $json = function_exists( 'wp_json_encode' ) ? wp_json_encode( $metadata ) : json_encode( $metadata );
        if ( ! is_string( $json ) ) {
            $json = '{}';
        }
        $inserted = $this->db->insert(
            Schema::transactions_table(),
            [
                'user_id'          => $user_id,
                'event_key'        => $event_key,
                'transaction_type' => $type,
                'amount_irr'       => $amount_irr,
                'order_id'         => $order_id ?: null,
                'refund_id'        => $refund_id ?: null,
                'metadata'         => $json,
                'created_at'       => $this->now(),
            ],
            [ '%d', '%s', '%s', '%d', '%d', '%d', '%s', '%s' ]
        );
        if ( $inserted === false ) {
            throw new \RuntimeException( 'Cashback transaction insert failed: ' . esc_html( (string) $this->db->last_error ) );
        }
        return (int) $this->db->insert_id;
    }

    private function insert_grant_locked(
        int $user_id,
        int $transaction_id,
        int $amount_irr,
        int $remaining_irr,
        ?string $expires_at
    ): int {
        $now = $this->now();
        $inserted = $this->db->insert(
            Schema::grants_table(),
            [
                'user_id'               => $user_id,
                'credit_transaction_id' => $transaction_id,
                'amount_irr'             => $amount_irr,
                'remaining_irr'          => $remaining_irr,
                'revoked_irr'            => 0,
                'expired_revoke_irr'     => 0,
                'expires_at'             => $expires_at,
                'status'                 => $remaining_irr > 0 ? 'active' : 'depleted',
                'created_at'             => $now,
                'updated_at'             => $now,
            ],
            [ '%d', '%d', '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%s' ]
        );
        if ( $inserted === false ) {
            throw new \RuntimeException( 'Cashback grant insert failed: ' . esc_html( (string) $this->db->last_error ) );
        }
        return (int) $this->db->insert_id;
    }

    /**
     * @return array<int,int> Map of grant id to allocated IRR.
     */
    private function consume_grants_locked( int $user_id, int $amount_irr, int $transaction_id, int $preferred_grant_id = 0 ): array {
        if ( $amount_irr <= 0 ) {
            return [];
        }
        $rows = $this->db->get_results( $this->db->prepare(
            'SELECT id, remaining_irr FROM ' . Schema::grants_table() . " WHERE user_id = %d AND status = 'active' AND remaining_irr > 0 AND (expires_at IS NULL OR expires_at > %s) ORDER BY CASE WHEN id = %d THEN 0 ELSE 1 END, CASE WHEN expires_at IS NULL THEN 1 ELSE 0 END, expires_at ASC, id ASC FOR UPDATE",
            $user_id,
            $this->now(),
            $preferred_grant_id
        ), ARRAY_A );
        if ( ! is_array( $rows ) ) {
            throw new \RuntimeException( 'Cashback grants could not be locked.' );
        }

        $remaining = $amount_irr;
        $allocated = [];
        foreach ( $rows as $row ) {
            if ( $remaining <= 0 ) {
                break;
            }
            $available = (int) $row['remaining_irr'];
            $part = min( $remaining, $available );
            if ( $part <= 0 ) {
                continue;
            }
            $left = $available - $part;
            $this->checked_query( $this->db->prepare(
                'UPDATE ' . Schema::grants_table() . ' SET remaining_irr = %d, status = %s, updated_at = %s WHERE id = %d',
                $left,
                $left > 0 ? 'active' : 'depleted',
                $this->now(),
                (int) $row['id']
            ) );
            $inserted = $this->db->insert(
                Schema::allocations_table(),
                [
                    'transaction_id' => $transaction_id,
                    'grant_id'       => (int) $row['id'],
                    'amount_irr'     => $part,
                    'restored_irr'   => 0,
                    'created_at'     => $this->now(),
                ],
                [ '%d', '%d', '%d', '%d', '%s' ]
            );
            if ( $inserted === false ) {
                throw new \RuntimeException( 'Cashback allocation insert failed: ' . esc_html( (string) $this->db->last_error ) );
            }
            $allocated[ (int) $row['id'] ] = $part;
            $remaining -= $part;
        }
        return $allocated;
    }

    /** @return array<int,array<string,mixed>> */
    private function allocation_rows_locked( int $transaction_id ): array {
        $rows = $this->db->get_results( $this->db->prepare(
            'SELECT * FROM ' . Schema::allocations_table() . ' WHERE transaction_id = %d ORDER BY id ASC FOR UPDATE',
            $transaction_id
        ), ARRAY_A );
        return is_array( $rows ) ? $rows : [];
    }

    /**
     * Expire grants while the account row is already locked.
     *
     * @return array{amount_irr:int,transaction_ids:array<int,int>,scanned:int}
     */
    private function expire_locked( int $user_id, string $as_of, int $limit, int $balance ): array {
        $rows = $this->db->get_results( $this->db->prepare(
            'SELECT id, remaining_irr, expires_at FROM ' . Schema::grants_table() . " WHERE user_id = %d AND status = 'active' AND remaining_irr > 0 AND expires_at IS NOT NULL AND expires_at <= %s ORDER BY expires_at ASC, id ASC LIMIT %d FOR UPDATE",
            $user_id,
            $as_of,
            $limit
        ), ARRAY_A );
        if ( ! is_array( $rows ) ) {
            throw new \RuntimeException( 'Cashback expiry scan failed.' );
        }

        $expired_total = 0;
        $transaction_ids = [];
        foreach ( $rows as $row ) {
            $grant_id = (int) $row['id'];
            $amount   = (int) $row['remaining_irr'];
            if ( $amount <= 0 ) {
                continue;
            }
            $event_key = $this->normalize_event_key( 'expire:grant:' . $grant_id );
            $existing = $this->find_transaction_locked( $user_id, $event_key );
            if ( $existing ) {
                // Self-heal a grant left active after a partially completed old
                // migration without writing a second immutable transaction.
                $this->checked_query( $this->db->prepare(
                    "UPDATE " . Schema::grants_table() . " SET remaining_irr = 0, status = 'expired', updated_at = %s WHERE id = %d",
                    $this->now(),
                    $grant_id
                ) );
                continue;
            }
            $transaction_id = $this->insert_transaction_locked(
                $user_id,
                self::TYPE_EXPIRE,
                -$amount,
                $event_key,
                [ 'grant_id' => $grant_id, 'expires_at' => (string) $row['expires_at'] ]
            );
            $this->checked_query( $this->db->prepare(
                "UPDATE " . Schema::grants_table() . " SET remaining_irr = 0, status = 'expired', updated_at = %s WHERE id = %d",
                $this->now(),
                $grant_id
            ) );
            $inserted = $this->db->insert(
                Schema::allocations_table(),
                [
                    'transaction_id' => $transaction_id,
                    'grant_id'       => $grant_id,
                    'amount_irr'     => $amount,
                    'restored_irr'   => 0,
                    'created_at'     => $this->now(),
                ],
                [ '%d', '%d', '%d', '%d', '%s' ]
            );
            if ( $inserted === false ) {
                throw new \RuntimeException( 'Cashback expiry allocation failed: ' . esc_html( (string) $this->db->last_error ) );
            }
            $expired_total += $amount;
            $transaction_ids[] = $transaction_id;
        }

        if ( $expired_total > 0 ) {
            $this->set_balance_locked( $user_id, $balance - $expired_total );
        }
        return [
            'amount_irr'      => $expired_total,
            'transaction_ids' => $transaction_ids,
            'scanned'         => count( $rows ),
        ];
    }

    /** Expire every due grant for a locked account before a balance mutation. */
    private function expire_all_locked( int $user_id, string $as_of, int $balance ): int {
        for ( $batch = 0; $batch < 100; $batch++ ) {
            $expired = $this->expire_locked( $user_id, $as_of, 1000, $balance );
            $balance = $this->raw_balance_locked( $user_id );
            if ( (int) $expired['scanned'] < 1000 ) {
                return $balance;
            }
        }
        throw new \RuntimeException( 'Cashback expiry backlog is too large for an interactive mutation.' );
    }

    /** @return array<string,mixed> */
    private function transaction_result_locked( array $transaction, bool $idempotent ): array {
        $grant = $this->db->get_row( $this->db->prepare(
            'SELECT id, expires_at FROM ' . Schema::grants_table() . ' WHERE credit_transaction_id = %d LIMIT 1',
            (int) $transaction['id']
        ), ARRAY_A );
        $raw_balance = $this->raw_balance_locked( (int) $transaction['user_id'] );
        $metadata = json_decode( (string) ( $transaction['metadata'] ?? '' ), true );
        $metadata = is_array( $metadata ) ? $metadata : [];
        $result = [
            'transaction_id' => (int) $transaction['id'],
            'grant_id'       => is_array( $grant ) ? (int) $grant['id'] : null,
            'user_id'        => (int) $transaction['user_id'],
            'type'           => (string) $transaction['transaction_type'],
            'amount_irr'     => (int) $transaction['amount_irr'],
            'balance_irr'    => max( 0, $raw_balance ),
            'raw_balance_irr'=> $raw_balance,
            'expires_at'     => is_array( $grant ) && ! empty( $grant['expires_at'] ) ? (string) $grant['expires_at'] : null,
            'metadata'       => $metadata,
            'created'        => ! $idempotent,
            'idempotent'     => $idempotent,
        ];
        if ( (string) $transaction['transaction_type'] === self::TYPE_REVOKE ) {
            $result['revoked_irr'] = isset( $metadata['revoked_amount_irr'] )
                ? (int) $metadata['revoked_amount_irr']
                : abs( (int) $transaction['amount_irr'] );
            $result['voided_expired_irr'] = (int) ( $metadata['voided_expired_irr'] ?? 0 );
        }
        return $result;
    }

    /** @return array<string,mixed> */
    private function hydrate_transaction( array $row ): array {
        $metadata = json_decode( (string) ( $row['metadata'] ?? '' ), true );
        return [
            'id'               => (int) $row['id'],
            'user_id'          => (int) $row['user_id'],
            'event_key'        => (string) $row['event_key'],
            'type'             => (string) $row['transaction_type'],
            'amount_irr'       => (int) $row['amount_irr'],
            'order_id'         => empty( $row['order_id'] ) ? null : (int) $row['order_id'],
            'refund_id'        => empty( $row['refund_id'] ) ? null : (int) $row['refund_id'],
            'metadata'         => is_array( $metadata ) ? $metadata : [],
            'grant_id'         => empty( $row['grant_id'] ) ? null : (int) $row['grant_id'],
            'expires_at'       => empty( $row['grant_expires_at'] ) ? null : (string) $row['grant_expires_at'],
            'created_at'       => (string) $row['created_at'],
        ];
    }

    /** @return string|\WP_Error|null */
    private function normalize_datetime( ?string $value ) {
        if ( $value === null || trim( $value ) === '' ) {
            return null;
        }
        try {
            $date = new \DateTimeImmutable( trim( $value ), new \DateTimeZone( 'UTC' ) );
            return $date->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
        } catch ( \Throwable $error ) {
            return new \WP_Error( 'nabz_cashback_invalid_date', __( 'The cashback date is invalid.', 'nabz-lite' ) );
        }
    }

    private function normalize_event_key( string $event_key ): string {
        $event_key = trim( preg_replace( '/[\x00-\x1F\x7F]+/u', '', $event_key ) ?? '' );
        if ( strlen( $event_key ) > 191 ) {
            return 'sha256:' . hash( 'sha256', $event_key );
        }
        return $event_key;
    }

    private function same_idempotent_mutation( array $transaction, string $type, int $amount_irr ): bool {
        return (string) ( $transaction['transaction_type'] ?? '' ) === $type
            && (int) ( $transaction['amount_irr'] ?? 0 ) === $amount_irr;
    }

    private function idempotency_conflict(): \WP_Error {
        return new \WP_Error(
            'nabz_cashback_idempotency_conflict',
            __( 'This cashback event key was already used with different details.', 'nabz-lite' )
        );
    }

    private function now(): string {
        return gmdate( 'Y-m-d H:i:s' );
    }

    private function database_error( \Throwable $error ): \WP_Error {
        /**
         * Fires after a cashback mutation was rolled back.
         *
         * The Throwable is intended for local logging only; it is never exposed
         * in the customer-facing WP_Error message.
         */
        do_action( 'nabz_cashback_ledger_error', $error );
        return new \WP_Error(
            'nabz_cashback_db_error',
            __( 'Cashback could not be updated. Please try again.', 'nabz-lite' )
        );
    }
}
