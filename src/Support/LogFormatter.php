<?php
namespace Nabz\Support;

defined( 'ABSPATH' ) || exit;

use Nabz\Sms\MessageGroups;

/**
 * Keeps operational logs readable for Persian-speaking store owners while
 * retaining compact technical identifiers where they are actually useful.
 */
final class LogFormatter {
    public static function level_label( string $level ): string {
        $level = strtolower( trim( $level ) );
        return [
            'debug'     => 'فنی',
            'info'      => 'اطلاع',
            'notice'    => 'توجه',
            'warn'      => 'هشدار',
            'warning'   => 'هشدار',
            'error'     => 'خطا',
            'critical'  => 'بحرانی',
            'alert'     => 'فوری',
            'emergency' => 'اضطراری',
        ][ $level ] ?? 'اطلاع';
    }

    public static function event_label( string $event ): string {
        return [
            'job_completed'             => 'تکمیل کار صف',
            'job_retry'                 => 'تلاش مجدد کار صف',
            'job_dead'                  => 'توقف کار صف',
            'job_exception'             => 'خطای اجرای کار صف',
            'sms_sent'                  => 'ارسال موفق پیامک',
            'sms_failed'                => 'ارسال ناموفق پیامک',
            'dev_sms'                   => 'آزمایش ارسال پیامک',
            'api_request'               => 'ارتباط با سرور نبض',
            'api_flavor'                => 'شناسایی نسخه سرور',
            'license'                   => 'وضعیت لایسنس',
            'remote'                    => 'کنترل از راه دور',
            'otp_provider_send'         => 'ارسال کد تأیید',
            'otp_provider_verify'       => 'بررسی کد تأیید',
            'checkout_otp_send'         => 'ارسال کد تأیید پرداخت',
            'checkout_otp_verify'       => 'بررسی کد تأیید پرداخت',
            'checkout_otp_phone_format' => 'شماره موبایل پرداخت',
            'checkout_otp_process'      => 'ورود هنگام پرداخت',
            'checkout_otp_profile'      => 'پروفایل مشتری',
            'checkout_otp_create_user'  => 'ساخت حساب مشتری',
            'checkout_otp_customer_id'  => 'اتصال سفارش به مشتری',
            'checkout_otp_login'        => 'ورود مشتری',
            'dev_pwd_login'             => 'آزمایش ورود',
            'dev_otp'                   => 'تولید آزمایشی کد تأیید',
            'campaign_sent'             => 'ثبت کمپین',
            'abandoned_cart'            => 'سبد خرید رهاشده',
            'cart_link'                 => 'لینک سبد خرید',
            'attribution'               => 'انتساب سفارش به پیامک',
            'winback'                   => 'بازگشت مشتری',
            'rfm_recompute'             => 'به‌روزرسانی دسته‌بندی مشتریان',
            'maintenance_retry'         => 'تلاش مجدد محاسبات و نگهداری',
        ][ $event ] ?? 'رویداد سامانه';
    }

    public static function job_type_label( string $type ): string {
        return [
            'sms_send' => 'ارسال پیامک',
        ][ $type ] ?? 'کار سامانه';
    }

    public static function message_type_label( string $type ): string {
        if ( substr( $type, -6 ) === '_admin' ) {
            $base  = substr( $type, 0, -6 );
            $label = MessageGroups::label( $base );
            return ( $label === $base ? 'پیام سیستمی' : $label ) . ' برای مدیر';
        }
        $special = [
            'platform_otp'     => 'کد ورود پنل نبض',
            'license_approved' => 'تأیید لایسنس',
            'license_rejected' => 'رد لایسنس',
            'low_balance'      => 'هشدار کاهش اعتبار',
        ];
        if ( isset( $special[ $type ] ) ) {
            return $special[ $type ];
        }
        $label = MessageGroups::label( $type );
        return $type !== '' && $label !== $type ? $label : 'پیام سیستمی';
    }

    /** Persian explanation for a known error code; empty for an unknown code. */
    public static function error_code_message( string $code ): string {
        $exact = [
            'rfm_storage_engine'               => 'جدول محاسبات مشتریان به InnoDB نیاز دارد؛ تبدیل خودکار جدول انجام نشد. دسترسی ALTER و پشتیبانی InnoDB پایگاه‌داده را بررسی کنید.',
            'rfm_busy'                         => 'محاسبهٔ دیگری در حال اجراست؛ پس از آزادشدن قفل دوباره تلاش می‌شود.',
            'connection_invalid'               => 'اعتبار اتصال حساب نامعتبر است؛ دوباره وارد حساب نبض شوید.',
            'account_connection_required'       => 'اتصال حساب نبض برقرار نیست؛ در پیشخوان نبض دوباره وارد حساب شوید یا وضعیت اتصال را همگام کنید.',
            'account_connection_unavailable'    => 'حساب وارد شده است، اما سرور مجوز اتصال سرویس ارسال را صادر نکرد؛ اتصال دوباره بررسی می‌شود.',
            'service_disabled'                  => 'سرویس ارسال این سایت غیرفعال است؛ وضعیت حساب نبض را بررسی کنید.',

            'installation_already_bound'        => 'این سایت به نصب دیگری متصل است؛ ابتدا از پنل نبض انتقال نصب را انجام دهید.',
            'installation_transfer_required'    => 'برای اتصال این نصب جدید، ابتدا انتقال نصب را در پنل نبض تأیید کنید.',
            'installation_revoked'              => 'اتصال این نصب در پنل نبض لغو یا به نصب دیگری منتقل شده است.',
            'installation_not_found'            => 'نصب فعال این افزونه در سرور نبض پیدا نشد یا اطلاعات آن کامل نیست.',
            'installation_token_invalid'        => 'اعتبار اتصال امن این نصب نامعتبر است؛ دوباره وارد حساب نبض شوید.',
            'installation_id_invalid'           => 'شناسه این نصب معتبر نیست؛ وضعیت اتصال افزونه را در پنل نبض بررسی کنید.',
            'installation_key_invalid'          => 'کلید امنیتی این نصب معتبر نیست؛ وضعیت اتصال افزونه را در پنل نبض بررسی کنید.',
            'installation_mismatch'             => 'هویت نصب فعلی با نصب ثبت‌شده در نبض مطابقت ندارد.',
            'domain_mismatch'                   => 'دامنه فعلی سایت با دامنه ثبت‌شده در نبض مطابقت ندارد.',
            'license_inactive'                  => 'مجوز ارسال این سایت فعال نیست؛ وضعیت سرویس را در پنل نبض بررسی کنید.',
            'license_expired'                   => 'مهلت اعتبار مجوز سرویس این سایت تمام شده است.',
            'license_revoked'                   => 'مجوز سرویس این سایت لغو شده است.',
            'license_not_found'                 => 'مجوز سرویس این سایت در نبض پیدا نشد.',
            'request_signature_invalid'         => 'تأیید امنیتی درخواست ناموفق بود؛ اتصال امن افزونه را بررسی کنید.',
            'request_expired'                   => 'مهلت اعتبار درخواست تمام شده است؛ ساعت سرور سایت را بررسی کنید و دوباره تلاش کنید.',
            'request_replayed'                  => 'این درخواست قبلاً پردازش شده است؛ وضعیت عملیات را بررسی کنید.',
            'request_body_invalid'              => 'اطلاعات درخواست معتبر نیست؛ افزونه را به‌روز کنید و دوباره تلاش کنید.',
            'no_license'                        => 'سرویس ارسال این سایت هنوز متصل نشده است؛ ابتدا وارد حساب نبض شوید.',
            'breaker_open'                       => 'ارتباط با سرور موقتاً متوقف شده است؛ کمی بعد دوباره تلاش می‌شود.',
            'invalid site domain'                => 'سرور نبض اتصال سرویس ارسال برای این دامنه را نپذیرفت؛ نشانی سایت و نسخهٔ سرور را بررسی کنید.',
            'unknown_error'                      => 'خطای نامشخصی رخ داد؛ دوباره تلاش کنید.',
            'unknown'                            => 'خطای نامشخصی رخ داد.',
            'array'                              => 'پاسخ نامعتبر از سرویس دریافت شد.',
            'unknown_job_type'                   => 'نوع کار صف شناخته‌شده نیست.',
            'license inactive'                   => 'لایسنس غیرفعال است.',
            'message type not entitled'          => 'این نوع پیام در لایسنس فعال نیست.',
            'message pattern not registered'     => 'الگوی این پیام روی سرور ثبت نشده است.',
            'message pattern not approved'       => 'الگوی این پیام هنوز تأیید نشده است.',
            'insufficient wallet balance'        => 'اعتبار کیف پول برای ارسال کافی نیست.',
            'retired: legacy rendered SMS payload' => 'این پیام مربوط به ساختار قدیمی صف بود و ارسال نشد.',
        ];
        return $exact[ strtolower( trim( $code ) ) ] ?? '';
    }

    /** Turn provider/network output into a short Persian operator message. */
    public static function error( string $error, int $http_status = 0 ): string {
        $error = trim( $error );
        if ( $error === '' ) {
            return self::http_error( $http_status );
        }

        if ( self::looks_like_html( $error ) ) {
            if ( ! $http_status && preg_match( '/\b([45][0-9]{2})\b/', $error, $match ) ) {
                $http_status = (int) $match[1];
            }
            return self::http_error( $http_status );
        }

        $code_message = self::error_code_message( $error );
        if ( $code_message !== '' ) {
            return $code_message;
        }

        if ( preg_match( '/(?:cURL error 28|timed?\s*out|timeout)/i', $error ) ) {
            return 'مهلت ارتباط با سرور نبض به پایان رسید؛ کمی بعد دوباره تلاش می‌شود.';
        }
        if ( preg_match( '/(?:could not resolve host|name or service not known|dns)/i', $error ) ) {
            return 'نشانی سرور نبض پیدا نشد؛ اتصال اینترنت و تنظیمات دامنه را بررسی کنید.';
        }
        if ( preg_match( '/(?:connection refused|failed to connect|couldn.t connect)/i', $error ) ) {
            return 'اتصال به سرور نبض برقرار نشد؛ کمی بعد دوباره تلاش می‌شود.';
        }
        if ( preg_match( '/^stuck reset at\b/i', $error ) ) {
            return 'کار متوقف‌شده برای تلاش مجدد به صف بازگردانده شد.';
        }

        $clean = html_entity_decode( wp_strip_all_tags( $error ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        $clean = preg_replace( '/\s+/u', ' ', $clean );
        $clean = trim( (string) $clean );
        if ( $clean === '' ) {
            return self::http_error( $http_status );
        }
        if ( ! preg_match( '/[\x{0600}-\x{06FF}]/u', $clean ) ) {
            return 'جزئیات فنی خطا: ' . self::limit( $clean, 180 );
        }
        return self::limit( $clean, 280 );
    }

    /** Persian, concise rendering for both new and historical log messages. */
    public static function message( string $event, string $message, array $context = [] ): string {
        $job_id = isset( $context['id'] ) ? (int) $context['id'] : 0;
        if ( preg_match( '/job\s+#(\d+)/i', $message, $match ) ) {
            $job_id = (int) $match[1];
        }
        $job_number = $job_id ? ' شماره ' . self::fa_digits( (string) $job_id ) : '';

        if ( $event === 'job_completed' ) {
            $type = preg_match( '/job\s+#\d+\s+([^\s]+)/i', $message, $match ) ? $match[1] : 'sms_send';
            return 'کار' . $job_number . ' (' . self::job_type_label( $type ) . ') با موفقیت انجام شد.';
        }
        if ( $event === 'job_retry' ) {
            $raw = preg_replace( '/^.*?retry:\s*/is', '', $message );
            return 'کار' . $job_number . ' ناموفق بود و برای تلاش مجدد در صف قرار گرفت: ' . self::error( (string) $raw );
        }
        if ( $event === 'maintenance_retry' ) {
            return 'اجرای محاسبات یا نگهداری ناموفق بود و دوباره تلاش می‌شود: ' . self::error( (string) ( $context['error'] ?? $message ) );
        }
        if ( $event === 'job_dead' ) {
            $raw = preg_replace( '/^.*?dropped:\s*/is', '', $message );
            return 'کار' . $job_number . ' پس از پایان تلاش‌ها متوقف شد: ' . self::error( (string) $raw );
        }
        if ( $event === 'job_exception' ) {
            return 'اجرای کار' . $job_number . ' با خطا متوقف شد: ' . self::error( $message );
        }
        if ( self::looks_like_html( $message ) ) {
            return self::error( $message, (int) ( $context['http_status'] ?? 0 ) );
        }
        if ( $event === 'api_request' ) {
            $raw = preg_replace( '/^WP error:\s*/i', '', $message );
            return 'ارتباط با سرور نبض ناموفق بود: ' . self::error( (string) $raw );
        }
        if ( $event === 'sms_sent' || $event === 'sms_failed' ) {
            $type  = self::message_type_label( (string) ( $context['message_type'] ?? '' ) );
            $phone = (string) ( $context['customer_number'] ?? '' );
            $test  = ! empty( $context['technical_test'] ) ? '[تست فنی] ' : '';
            if ( $event === 'sms_sent' ) {
                return $test . 'پیامک «' . $type . '» برای شماره ' . $phone . ' با موفقیت ارسال شد.';
            }
            return $test . 'ارسال پیامک «' . $type . '» برای شماره ' . $phone . ' ناموفق بود: '
                . self::error( (string) ( $context['error'] ?? $message ), (int) ( $context['http_status'] ?? 0 ) );
        }

        $fixed = [
            'Activated via remote control'   => 'افزونه از راه دور فعال شد.',
            'Deactivated via remote control' => 'افزونه از راه دور غیرفعال شد.',
            'Order attributed to SMS'        => 'سفارش به پیامک ارسالی نسبت داده شد.',
            'One-click cart link used'       => 'لینک یک‌کلیکی سبد خرید استفاده شد.',
            'Campaign queued'                => 'کمپین برای ارسال در صف قرار گرفت.',
            'Win-back tick'                  => 'چرخه بازگشت مشتریان اجرا شد.',
            'RFM recomputed'                 => 'دسته‌بندی مشتریان به‌روزرسانی شد.',
        ];
        if ( isset( $fixed[ $message ] ) ) {
            return $fixed[ $message ];
        }
        if ( $event === 'api_flavor' ) {
            return 'نسخه ارتباطی سرور نبض شناسایی شد.';
        }
        if ( $event === 'license' ) {
            if ( stripos( $message, 'license/domain not found' ) !== false ) {
                return 'لایسنس یا دامنه در سرور پیدا نشد و اتصال افزونه غیرفعال شد.';
            }
            return 'لایسنس به‌دلیل ردشدن از سمت سرور غیرفعال شد.';
        }
        if ( $event === 'dev_pwd_login' ) {
            $mobile = (string) ( $context['mobile'] ?? '' );
            if ( preg_match( '/یافت شد\s+#(\d+)/u', $message, $match ) ) {
                return '[تست فنی] کاربر شماره ' . $mobile . ' با شناسه ' . self::fa_digits( $match[1] ) . ' پیدا شد.';
            }
            return '[تست فنی] کاربری با شماره ' . $mobile . ' پیدا نشد.';
        }

        $clean = html_entity_decode( wp_strip_all_tags( $message ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        $clean = trim( (string) preg_replace( '/\s+/u', ' ', $clean ) );
        $clean = str_replace(
            [ '[DEV]', 'کد OTP', 'توکن OTP', 'OTP', 'checkout', 'API' ],
            [ '[تست فنی]', 'کد تأیید', 'توکن تأیید', 'کد تأیید', 'پرداخت', 'سرویس' ],
            $clean
        );
        if ( $clean === '' ) {
            return 'رویداد سامانه ثبت شد.';
        }
        if ( ! preg_match( '/[\x{0600}-\x{06FF}]/u', $clean ) ) {
            return 'جزئیات فنی این رویداد ثبت شد.';
        }
        return self::limit( $clean, 400 );
    }

    public static function context_label( string $key ): string {
        return [
            'id'                => 'شناسه کار',
            'path'              => 'مسیر درخواست',
            'mobile'            => 'شماره موبایل',
            'message_type'      => 'نوع پیام',
            'customer_number'   => 'شماره مقصد',
            'channel'           => 'کانال ارسال',
            'http_status'       => 'وضعیت ارتباط',
            'send_status'       => 'وضعیت ارسال',
            'technical_test'    => 'ارسال آزمایشی',
            'parameter_keys'    => 'پارامترهای رویداد',
            'attempts'          => 'تعداد تلاش',
            'retry'             => 'ارسال مجدد',
            'error'             => 'خطا',
            'task'              => 'نام کار',
            'retry_after'       => 'تلاش مجدد پس از (ثانیه)',
            'response'          => 'پاسخ سرور',
            'backend'           => 'نتیجه سرور',
            'job'               => 'اطلاعات کار',
            'backend_url'       => 'نشانی سرور',
            'action'            => 'عملیات',
            'added'             => 'تعداد افزوده‌شده',
            'enrolled'          => 'مشتریان افزوده‌شده',
            'advanced'          => 'مشتریان پیش‌رفته',
            'challenge_id'      => 'شناسه درخواست',
            'wallet_balance_irr'=> 'اعتبار کیف پول',
            'message_id'        => 'شناسه پیام',
            'status'            => 'وضعیت',
            'parts'             => 'تعداد بخش',
            'billed_amount_irr' => 'هزینه ارسال',
            'idempotent_replay' => 'پاسخ تکراری امن',
            'job_type'          => 'نوع کار',
            'max_attempts'      => 'حداکثر تلاش',
            'found'             => 'کاربر پیدا شد',
            'user_id'           => 'شناسه کاربر',
            'username'          => 'نام کاربری',
            'code'              => 'کد تأیید',
        ][ $key ] ?? 'جزئیات';
    }

    /** @param mixed $value */
    public static function context_value( string $key, $value ): string {
        if ( $key === 'error' && is_scalar( $value ) ) {
            return self::error( (string) $value );
        }
        if ( $key === 'message_type' && is_scalar( $value ) ) {
            return self::message_type_label( (string) $value );
        }
        if ( $key === 'job_type' && is_scalar( $value ) ) {
            return self::job_type_label( (string) $value );
        }
        if ( $key === 'channel' && is_scalar( $value ) ) {
            return strtolower( (string) $value ) === 'sms' ? 'پیامک' : 'کانال سیستمی';
        }
        if ( in_array( $key, [ 'send_status', 'status' ], true ) && is_scalar( $value ) ) {
            return self::status_label( (string) $value );
        }
        if ( $key === 'parameter_keys' && is_array( $value ) ) {
            $labels = array_map( [ self::class, 'parameter_label' ], array_map( 'strval', $value ) );
            return implode( '، ', array_unique( $labels ) );
        }
        if ( is_bool( $value ) ) {
            return $value ? 'بله' : 'خیر';
        }
        if ( $value === null || $value === '' ) {
            return '—';
        }
        if ( is_array( $value ) ) {
            if ( $key === 'job' ) {
                $id       = isset( $value['id'] ) ? self::fa_digits( (string) $value['id'] ) : '—';
                $type     = self::job_type_label( (string) ( $value['job_type'] ?? '' ) );
                $attempts = self::fa_digits( (string) ( $value['attempts'] ?? 0 ) );
                $max      = self::fa_digits( (string) ( $value['max_attempts'] ?? 0 ) );
                return 'شماره ' . $id . '، ' . $type . '، تلاش ' . $attempts . ' از ' . $max;
            }
            $parts = [];
            $is_list = $value === [] || array_keys( $value ) === range( 0, count( $value ) - 1 );
            foreach ( array_slice( $value, 0, 10, true ) as $inner_key => $inner_value ) {
                if ( is_array( $inner_value ) ) {
                    continue;
                }
                $rendered = self::context_value( (string) $inner_key, $inner_value );
                $parts[]  = $is_list ? $rendered : self::context_label( (string) $inner_key ) . ': ' . $rendered;
            }
            return $parts ? implode( '، ', $parts ) : 'اطلاعات فنی ثبت شده است.';
        }
        if ( ! is_scalar( $value ) ) {
            return 'اطلاعات فنی ثبت شده است.';
        }
        $text = (string) $value;
        if ( self::looks_like_html( $text ) ) {
            return self::error( $text );
        }
        if ( in_array( $key, [ 'id', 'http_status', 'attempts', 'max_attempts', 'message_id', 'parts', 'billed_amount_irr', 'wallet_balance_irr', 'added', 'enrolled', 'advanced' ], true ) ) {
            return self::fa_digits( $text );
        }
        return self::limit( trim( (string) preg_replace( '/\s+/u', ' ', $text ) ), 240 );
    }

    /** Remove HTML/error pages from stored context without discarding useful keys. */
    public static function sanitize_context( array $context, int $depth = 0 ): array {
        if ( $depth > 3 ) {
            return [];
        }
        $clean = [];
        foreach ( array_slice( $context, 0, 30, true ) as $key => $value ) {
            if ( is_array( $value ) ) {
                $clean[ $key ] = self::sanitize_context( $value, $depth + 1 );
            } elseif ( is_string( $value ) ) {
                $clean[ $key ] = ( $key === 'error' || self::looks_like_html( $value ) )
                    ? self::error( $value, (int) ( $context['http_status'] ?? 0 ) )
                    : self::limit( $value, 500 );
            } elseif ( is_scalar( $value ) || $value === null ) {
                $clean[ $key ] = $value;
            }
        }
        return $clean;
    }

    private static function status_label( string $status ): string {
        return [
            'sent'           => 'ارسال شد',
            'accepted'       => 'پذیرفته شد',
            'pending'        => 'در انتظار',
            'queued'         => 'در صف',
            'failed'         => 'ناموفق',
            'failed_final'   => 'ناموفق نهایی',
            'reconciliation' => 'در حال بررسی',
            'sms'            => 'پیامک',
        ][ strtolower( $status ) ] ?? self::limit( $status, 80 );
    }

    public static function parameter_label( string $parameter ): string {
        return [
            'site_name'       => 'نام فروشگاه',
            'customer_name'   => 'نام مشتری',
            'order_id'        => 'شماره سفارش',
            'order_total'     => 'مبلغ سفارش',
            'order_url'       => 'لینک سفارش',
            'product_name'    => 'نام محصول',
            'product_url'     => 'لینک محصول',
            'cart_url'        => 'لینک سبد خرید',
            'tracked_url'     => 'لینک پیگیری‌شده',
            'tracking_code'   => 'کد رهگیری',
            'shipping_method' => 'روش ارسال',
            'discount_code'   => 'کد تخفیف',
            'reorder_url'     => 'لینک خرید مجدد',
            'order_eta'       => 'زمان تقریبی تحویل',
            'cashback_amount' => 'مبلغ کش‌بک',
            'cashback_balance'=> 'موجودی کیف پول',
            'expires_at'      => 'تاریخ انقضا',
            'otp'             => 'کد تأیید',
            'otp_code'        => 'کد تأیید',
            'message'         => 'متن پیام',
        ][ $parameter ] ?? 'پارامتر فنی';
    }

    private static function http_error( int $status ): string {
        if ( $status === 429 ) {
            return 'تعداد درخواست‌ها زیاد است؛ کمی بعد دوباره تلاش می‌شود.';
        }
        if ( $status >= 500 && $status <= 599 ) {
            return 'سرور نبض موقتاً پاسخ‌گو نیست (خطای ' . self::fa_digits( (string) $status ) . ').';
        }
        if ( $status >= 400 && $status <= 499 ) {
            return 'درخواست توسط سرور پذیرفته نشد (خطای ' . self::fa_digits( (string) $status ) . ').';
        }
        return 'ارتباط با سرور نبض برقرار نشد.';
    }

    private static function looks_like_html( string $value ): bool {
        return (bool) preg_match( '/<!doctype\s+html|<html\b|<body\b|<title\b|<style\b/i', $value );
    }

    private static function limit( string $value, int $length ): string {
        if ( mb_strlen( $value ) <= $length ) {
            return $value;
        }
        return rtrim( mb_substr( $value, 0, $length - 1 ) ) . '…';
    }

    private static function fa_digits( string $value ): string {
        return strtr( $value, [
            '0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴',
            '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹',
        ] );
    }
}
