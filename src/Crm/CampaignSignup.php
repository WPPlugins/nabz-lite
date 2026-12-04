<?php
namespace Nabz\Crm;

defined( 'ABSPATH' ) || exit;

use Nabz\Events\Helpers;

final class CampaignSignup {
    private const QUERY = 'nabz_campaign_signup';

    public static function register(): void {
        add_action( 'template_redirect', [ self::class, 'serve' ], 1 );
    }

    public static function url(): string {
        return add_query_arg( self::QUERY, '1', home_url( '/' ) );
    }

    /** Contacts collected publicly must be verified by the merchant before sending. */
    public static function serve(): void {
        if ( ! isset( $_GET[ self::QUERY ] ) || $_GET[ self::QUERY ] !== '1' ) {
            return;
        }
        status_header( 200 );
        nocache_headers();
        header( 'X-Robots-Tag: noindex, follow', true );
        header( 'Content-Type: text/html; charset=UTF-8', true );
        $message = '';
        $saved = false;
        if ( ( $_SERVER['REQUEST_METHOD'] ?? '' ) === 'POST' ) {
            $nonce = self::posted( '_wpnonce' );
            $phone = Helpers::normalize_phone( self::posted( 'phone' ) );
            $ip = (string) ( $_SERVER['REMOTE_ADDR'] ?? '' );
            $rate_key = 'nabz_signup_' . hash_hmac( 'sha256', $ip, wp_salt( 'nonce' ) );
            $hits = (int) get_transient( $rate_key );
            if ( ! wp_verify_nonce( $nonce, self::QUERY ) || $phone === '' || self::posted( 'accept' ) !== '1' ) {
                $message = 'شمارهٔ معتبر وارد کنید و اجازهٔ دریافت پیام را تأیید کنید.';
            } elseif ( $hits >= 12 ) {
                $message = 'تعداد درخواست‌ها بیش از حد است. کمی بعد دوباره تلاش کنید.';
            } elseif ( self::posted( 'website' ) === '' ) {
                set_transient( $rate_key, $hits + 1, 15 * MINUTE_IN_SECONDS );
                $saved = CampaignAudiences::import(
                    [ [ 'phone' => $phone, 'name' => self::posted( 'name' ) ] ],
                    'form', 'عضویت آنلاین', 'pending'
                );
                $message = $saved ? 'درخواست عضویت ثبت شد. فروشگاه پس از بررسی درخواست می‌تواند با شما ارتباط بگیرد.' : 'ثبت انجام نشد. دوباره تلاش کنید.';
            }
        }
        ?>
        <!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
        <title>عضویت در خبرهای فروشگاه</title>
        <style>
        body{font:1rem/1.9 system-ui,sans-serif;color:#172e25;background:#f4f8f5;margin:0;padding:1rem}
        main{box-sizing:border-box;max-width:32rem;margin:4rem auto;padding:clamp(1.25rem,5vw,2.5rem);background:white;border:1px solid #d7e3dc;border-radius:1rem}
        h1{margin-block-start:0;font-size:1.5rem}.field{display:block;margin-block:1rem}
        .field input{display:block;box-sizing:border-box;width:100%;padding:.65rem;margin-block-start:.25rem;font:inherit;border:1px solid #879a8e;border-radius:.5rem}
        button{display:block;margin-block-start:1rem;padding:.55rem 1.1rem;border:0;border-radius:.45rem;color:white;background:#135638;font:inherit;cursor:pointer}
        a{color:#135638} .trap{position:absolute;inset-inline-start:-9999px}
        </style></head><body><main>
        <h1>عضویت در خبرهای <?php echo esc_html( get_bloginfo( 'name' ) ); ?></h1>
        <?php if ( $message !== '' ) : ?><p role="<?php echo $saved ? 'status' : 'alert'; ?>"><?php echo esc_html( $message ); ?></p><?php endif; ?>
        <?php if ( ! $saved ) : ?>
        <form method="post" action="<?php echo esc_url( self::url() ); ?>">
            <?php wp_nonce_field( self::QUERY, '_wpnonce', false ); ?>
            <label class="field">نام (اختیاری)<input name="name" autocomplete="name" maxlength="100"></label>
            <label class="field">شمارهٔ موبایل<input name="phone" type="tel" autocomplete="tel" dir="ltr" maxlength="24" required></label>
            <label class="trap" aria-hidden="true">وب‌سایت<input name="website" tabindex="-1" autocomplete="off"></label>
            <label><input name="accept" type="checkbox" value="1" required> مایلم خبرها و پیشنهادهای این فروشگاه را دریافت کنم.</label>
            <button type="submit">درخواست عضویت</button>
        </form>
        <?php endif; ?>
        <?php if ( get_privacy_policy_url() ) : ?><p><a href="<?php echo esc_url( get_privacy_policy_url() ); ?>">حریم خصوصی فروشگاه</a></p><?php endif; ?>
        </main></body></html>
        <?php
        exit;
    }

    private static function posted( string $key ): string {
        return isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] )
            ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) )
            : '';
    }
}
