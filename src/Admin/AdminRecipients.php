<?php
namespace Nabz\Admin;

defined( 'ABSPATH' ) || exit;

use Nabz\Settings\Options;
use Nabz\Support\Icons;

/** Shared recipient editor for Lite and Premium message settings. */
final class AdminRecipients {
    public static function render_card(): void {
        ?>
        <div class="ss-card">
            <div class="ss-card__header"><div>
                <h2 class="ss-card__title"><?php echo wp_kses( Icons::get( 'admin-users' ), Icons::allowed_html() ); ?> مدیران</h2>
                <p class="ss-card__desc">پیامک‌های مدیریتیِ فعال به این شماره‌ها ارسال می‌شوند.</p>
            </div></div>
            <div class="ss-card__body">
                <?php self::render(); ?>
            </div>
        </div>
        <?php
    }

    /** @return array<int,array{name:string,phone:string}> */
    public static function posted_recipients( array $post ): array {
        $rows = $post['admin_recipients'] ?? [];
        $recipients = [];
        foreach ( is_array( $rows ) ? wp_unslash( $rows ) : [] as $row ) {
            if ( ! is_array( $row ) || ! is_string( $row['phone'] ?? null ) ) {
                continue;
            }
            $phone = sanitize_text_field( $row['phone'] );
            if ( $phone !== '' ) {
                $recipients[] = [
                    'name'  => sanitize_text_field( $row['name'] ?? '' ),
                    'phone' => $phone,
                ];
            }
        }
        return $recipients;
    }

    private static function render(): void {
        $recipients = array_values( Options::admin_recipients() );
        ?>
        <div class="nbz-admins" data-admin-list data-admin-next="<?php echo (int) count( $recipients ); ?>">
            <div class="nbz-admins__empty" data-admin-empty<?php echo $recipients ? ' hidden' : ''; ?>>
                <span>هنوز مدیری اضافه نشده است.</span>
                <?php self::render_add_button(); ?>
            </div>
            <?php foreach ( $recipients as $index => $recipient ) : ?>
                <?php self::render_row( (string) $index, $recipient, $index === count( $recipients ) - 1 ); ?>
            <?php endforeach; ?>
        </div>
        <template data-admin-tpl><?php self::render_row( '__i__', [ 'name' => '', 'phone' => '' ], true ); ?></template>
        <?php
    }

    /** @param array{name:string,phone:string} $recipient */
    private static function render_row( string $index, array $recipient, bool $last ): void {
        ?>
        <div class="nbz-admin-row" data-admin-row>
            <input type="text" dir="rtl" name="admin_recipients[<?php echo esc_attr( $index ); ?>][name]" value="<?php echo esc_attr( $recipient['name'] ); ?>" placeholder="نام مدیر" aria-label="نام مدیر">
            <input type="text" dir="ltr" name="admin_recipients[<?php echo esc_attr( $index ); ?>][phone]" value="<?php echo esc_attr( $recipient['phone'] ); ?>" placeholder="09xxxxxxxxx" aria-label="شماره موبایل مدیر">
            <div class="nbz-admin-row__actions">
                <button type="button" class="button nbz-admin-row__del" data-admin-remove data-nbz-confirm="این مدیر از فهرست گیرندگان پیام حذف شود؟" data-nbz-confirm-title="حذف گیرندهٔ مدیر" data-nbz-confirm-button="حذف مدیر" data-nbz-confirm-danger="true" aria-label="حذف مدیر" title="حذف مدیر"><?php echo wp_kses( Icons::get( 'dismiss' ), Icons::allowed_html() ); ?></button>
                <?php self::render_add_button( ! $last ); ?>
            </div>
        </div>
        <?php
    }

    private static function render_add_button( bool $hidden = false ): void {
        ?>
        <button type="button" class="button nbz-admin-row__add" data-admin-add aria-label="افزودن مدیر" title="افزودن مدیر"<?php echo $hidden ? ' hidden' : ''; ?>><?php echo wp_kses( Icons::get( 'plus' ), Icons::allowed_html() ); ?></button>
        <?php
    }
}
