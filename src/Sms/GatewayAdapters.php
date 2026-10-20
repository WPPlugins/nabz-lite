<?php
namespace Nabz\Sms;

defined( 'ABSPATH' ) || exit;

/** Provider wire contracts. HTTP, journaling and OTP policy stay in ExternalGateway. */
final class GatewayAdapters {
    /** @return array{0:string,1:array} */
    public static function request( string $provider, array $profile, string $mobile, string $message, string $code, array $mapped ): array {
        $secret = GatewaySettings::secret( $provider );
        if ( $provider === 'melipayamak' ) {
            $body = [ 'username' => $profile['username'], 'password' => $secret, 'to' => $mobile ];
            if ( $code !== '' ) {
                foreach ( $mapped as $value ) {
                    if ( strpos( $value, ';' ) !== false ) { throw new \InvalidArgumentException( 'متغیر الگوی ملی‌پیامک نباید شامل ; باشد.' ); }
                }
                $body += [ 'bodyId' => $code, 'text' => implode( ';', array_values( $mapped ) ) ];
            } else { $body += [ 'from' => $profile['sender'], 'text' => $message, 'isflash' => 'false' ]; }
            return [ 'https://rest.payamak-panel.com/api/SendSMS/' . ( $code !== '' ? 'BaseServiceNumber' : 'SendSMS' ), [ 'body' => $body ] ];
        }
        if ( $provider === 'kavenegar' ) {
            $body = [ 'receptor' => $mobile ];
            if ( $code !== '' ) {
                if ( ! isset( $mapped['token'] ) ) { throw new \InvalidArgumentException( 'نگاشت token کاوه‌نگار الزامی است.' ); }
                foreach ( $mapped as $token => $value ) {
                    $spaces = [ 'token' => 0, 'token2' => 0, 'token3' => 0, 'token10' => 5, 'token20' => 8 ];
                    if ( ! isset( $spaces[ $token ] ) || $value === '' || ! preg_match( '/^[\p{L}\p{M}\p{N}\x{200C} ]{1,100}$/uD', $value ) || substr_count( $value, ' ' ) > $spaces[ $token ] ) {
                        throw new \InvalidArgumentException( 'مقدار متغیر کاوه‌نگار با محدودیت ۱۰۰ کاراکتر و تعداد فاصلهٔ token سازگار نیست؛ نگاشت الگو را بررسی کنید.' );
                    }
                }
                $body += [ 'template' => $code, 'type' => 'sms' ] + $mapped;
            } else { $body += [ 'sender' => $profile['sender'], 'message' => $message ]; }
            // The provider requires the API key in the path. Never return/log this URL.
            return [ 'https://api.kavenegar.com/v1/' . rawurlencode( $secret ) . '/' . ( $code !== '' ? 'verify/lookup' : 'sms/send' ) . '.json', [ 'body' => $body ] ];
        }
        if ( $provider === 'smsir' ) {
            if ( $code !== '' ) {
                $parameters = [];
                foreach ( $mapped as $name => $value ) { $parameters[] = [ 'name' => $name, 'value' => $value ]; }
                $body = [ 'mobile' => $mobile, 'templateId' => (int) $code, 'parameters' => $parameters ];
            } else {
                $body = [ 'lineNumber' => $profile['sender'], 'messageText' => $message, 'mobiles' => [ $mobile ], 'sendDateTime' => null ];
            }
            return self::json( 'https://api.sms.ir/v1/send/' . ( $code !== '' ? 'verify' : 'bulk' ), [ 'X-API-KEY' => $secret ], $body );
        }
        if ( $provider === 'ghasedak' ) {
            $body = [ 'sendDate' => gmdate( 'c' ), 'udh' => false ];
            if ( $code !== '' ) {
                $inputs = [];
                foreach ( $mapped as $name => $value ) { $inputs[] = [ 'param' => $name, 'value' => $value ]; }
                $body += [ 'receptors' => [ [ 'mobile' => $mobile, 'clientReferenceId' => null ] ], 'templateName' => $code, 'inputs' => $inputs, 'isVoice' => false ];
            } else {
                $body += [ 'lineNumber' => $profile['sender'], 'receptor' => $mobile, 'message' => $message, 'clientReferenceId' => null ];
            }
            return self::json( 'https://Gateway.ghasedak.me/Rest/api/v1/WebService/' . ( $code !== '' ? 'SendOtpSMS' : 'SendSingleSMS' ), [ 'ApiKey' => $secret ], $body );
        }
        if ( $provider === 'faraz' ) {
            $body = [ 'sending_type' => $code !== '' ? 'pattern' : 'webservice', 'from_number' => $profile['sender'] ];
            if ( $code !== '' ) { $body += [ 'code' => $code, 'recipients' => [ '+98' . substr( $mobile, 1 ) ], 'params' => $mapped ]; }
            else { $body += [ 'message' => $message, 'params' => [ 'recipients' => [ '+98' . substr( $mobile, 1 ) ] ] ]; }
            return self::json( 'https://edge.ippanel.com/v1/api/send', [ 'Authorization' => $secret ], $body );
        }
        throw new \InvalidArgumentException( 'پنل پیامکی معتبر نیست.' );
    }

    private static function json( string $url, array $headers, array $body ): array {
        return [ $url, [ 'headers' => $headers + [ 'Content-Type' => 'application/json', 'Accept' => 'application/json' ], 'body' => wp_json_encode( $body ) ] ];
    }

    /** Parse acceptance only; malformed success responses remain uncertain and must not retry. */
    public static function receipt( string $provider, array $data, bool $pattern ): array {
        $id = '';
        $rejected = false;
        $rate_limited = false;
        if ( $provider === 'melipayamak' ) {
            $value = $data['Value'] ?? null;
            if ( (int) ( $data['RetStatus'] ?? 0 ) === 1 && self::positive_id( $value ) && (float) $value > 10000 ) { $id = (string) $value; }
            $rejected = isset( $data['RetStatus'] ) && ( (int) $data['RetStatus'] !== 1 || ( is_numeric( $value ) && (float) $value <= 100 ) );
        } elseif ( $provider === 'faraz' ) {
            $ids = $data['data']['message_outbox_ids'] ?? null;
            if ( ( $data['meta']['status'] ?? null ) === true && self::single_id( $ids ) ) { $id = (string) $ids[0]; }
            $rejected = ( $data['meta']['status'] ?? null ) === false;
        } elseif ( $provider === 'kavenegar' ) {
            $status = $data['return']['status'] ?? null;
            $entries = $data['entries'] ?? null;
            $entry = is_array( $entries ) && count( $entries ) === 1 ? ( $entries[0] ?? [] ) : [];
            $message_status = $entry['status'] ?? null;
            if ( (int) $status === 200 && self::positive_id( $entry['messageid'] ?? null ) && in_array( (int) $message_status, [ 1, 2, 4, 5, 10 ], true ) ) { $id = (string) $entry['messageid']; }
            $rate_limited = (int) $status === 409; // Official API: server busy, retry later.
            $rejected = is_numeric( $status ) && ( (int) $status !== 200 || ( is_numeric( $message_status ) && ! in_array( (int) $message_status, [ 1, 2, 4, 5, 10 ], true ) ) );
        } elseif ( $provider === 'smsir' ) {
            $ids = $pattern ? [ $data['data']['messageId'] ?? null ] : ( $data['data']['messageIds'] ?? null );
            if ( (int) ( $data['status'] ?? 0 ) === 1 && self::single_id( $ids ) ) { $id = (string) $ids[0]; }
            $rejected = isset( $data['status'] ) && ( (int) $data['status'] !== 1 || ( is_array( $ids ) && count( $ids ) === 1 && is_numeric( $ids[0] ?? null ) && (float) $ids[0] <= 0 ) );
        } elseif ( $provider === 'ghasedak' ) {
            // Published examples use PascalCase; the official PHP SDK uses camelCase.
            $data = self::lower_keys( $data );
            $items = $data['data']['items'] ?? null;
            $value = $pattern ? ( is_array( $items ) && count( $items ) === 1 ? ( $items[0]['messageid'] ?? null ) : null ) : ( $data['data']['messageid'] ?? null );
            if ( ( $data['issuccess'] ?? null ) === true && self::positive_id( $value ) ) { $id = (string) $value; }
            $rejected = ( $data['issuccess'] ?? null ) === false || ( is_numeric( $value ) && (float) $value <= 0 );
        }
        return [ 'id' => $id, 'rejected' => $rejected, 'rate_limited' => $rate_limited ];
    }

    private static function positive_id( $id ): bool {
        return ( is_string( $id ) || is_int( $id ) ) && ctype_digit( (string) $id ) && (float) $id > 0;
    }

    private static function lower_keys( array $data ): array {
        $result = [];
        foreach ( $data as $key => $value ) { $result[ is_string( $key ) ? strtolower( $key ) : $key ] = is_array( $value ) ? self::lower_keys( $value ) : $value; }
        return $result;
    }

    private static function single_id( $ids ): bool {
        return is_array( $ids ) && count( $ids ) === 1 && self::positive_id( $ids[0] ?? null );
    }
}
