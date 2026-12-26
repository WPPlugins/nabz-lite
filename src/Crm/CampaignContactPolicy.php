<?php
namespace Nabz\Crm;

defined( 'ABSPATH' ) || exit;

/**
 * Applies the shop-wide promotional contact-pressure guardrail.
 *
 * The timestamp is written only after a new campaign job is accepted by the
 * queue. Preview and send therefore share the same rule and a failed queue
 * attempt never silences a customer.
 */
class CampaignContactPolicy {
    public const META_KEY = '_nabz_last_campaign_queued_at';

    /**
     * @param array<int,array<string,mixed>> $recipients
     * @return array{eligible:array<int,array<string,mixed>>,suppressed:array<int,array<string,mixed>>,eligible_count:int,suppressed_count:int,total:int}
     */
    public function apply( array $recipients, int $frequency_cap_hours ): array {
        $hours = max( 0, min( 720, $frequency_cap_hours ) );
        $rules = CampaignAudiences::contact_rules( array_column( $recipients, 'phone' ) );

        $user_ids = [];
        foreach ( $recipients as $recipient ) {
            $user_id = (int) ( $recipient['user_id'] ?? 0 );
            if ( $user_id > 0 ) {
                $user_ids[ $user_id ] = true;
            }
        }
        if ( $hours > 0 && $user_ids ) {
            update_meta_cache( 'user', array_keys( $user_ids ) );
        }

        $threshold  = time() - $hours * HOUR_IN_SECONDS;
        $eligible   = [];
        $suppressed = [];
        foreach ( $recipients as $recipient ) {
            $user_id = (int) ( $recipient['user_id'] ?? 0 );
            $rule = $rules[ $recipient['phone'] ?? '' ] ?? null;
            $last_user = $hours > 0 && $user_id > 0 ? (int) get_user_meta( $user_id, self::META_KEY, true ) : 0;
            $last = max( $last_user, (int) ( $rule['last_queued'] ?? 0 ) );
            if ( ( $rule && $rule['permission'] !== 'allowed' ) || ( $hours > 0 && $last > $threshold ) ) {
                $suppressed[] = $recipient;
            } else {
                $eligible[] = $recipient;
            }
        }

        return [
            'eligible'         => $eligible,
            'suppressed'       => $suppressed,
            'eligible_count'   => count( $eligible ),
            'suppressed_count' => count( $suppressed ),
            'total'            => count( $recipients ),
        ];
    }

    /** @param array<string,mixed> $recipient */
    public function mark_queued( array $recipient, ?int $queued_at = null ): void {
        $timestamp = $queued_at ?? time();
        if ( ! empty( $recipient['phone'] ) ) {
            CampaignAudiences::mark_queued( (string) $recipient['phone'], $timestamp );
        }
        $user_id = (int) ( $recipient['user_id'] ?? 0 );
        if ( $user_id > 0 ) {
            update_user_meta( $user_id, self::META_KEY, $timestamp );
        }
    }
}
