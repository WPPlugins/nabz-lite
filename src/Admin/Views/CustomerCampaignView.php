<?php
namespace Nabz\Admin\Views;

defined( 'ABSPATH' ) || exit;

use Nabz\Support\Icons;

/** Shared CRM campaign cards; suggestions are provided by the paid controller. */
class CustomerCampaignView {
    public function render( array $playbooks, bool $preview = false ): void {
        $messages_url = admin_url( 'admin.php?page=nabz-messages' );
        ?>
        <div class="ss-card nbz-acc is-open">
            <div class="ss-card__header nbz-acc__header" role="button" tabindex="0" aria-expanded="true"><div>
                <h2 class="ss-card__title"><?php echo Icons::get( 'megaphone' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> پیشنهاد هوشمند کمپین</h2>
                <p class="ss-card__desc"><?php echo $preview ? 'تحلیل و آماده‌سازی کمپین در پریمیوم فعال می‌شود.' : 'پیشنهادهای آماده بر اساس وضعیت واقعی مشتریان فروشگاه.'; ?></p>
            </div></div>
            <div class="ss-card__body"><div class="nbz-pb-grid">
                <?php if ( $preview ) : ?>
                    <p class="description">پیشنهاد کمپین و تعداد مخاطبان در پیش‌نمایش محاسبه نمی‌شوند؛ پس از فعال‌سازی پریمیوم، تحلیل واقعی مشتریان نمایش داده می‌شود.</p>
                <?php endif; ?>
                <?php foreach ( $playbooks as $playbook ) :
                    $url = add_query_arg( [
                        'campaign_segment' => sanitize_key( (string) $playbook['segment'] ),
                        'campaign_msg'     => rawurlencode( (string) $playbook['message'] ),
                    ], $messages_url ) . '#nbz-campaign';
                    ?>
                    <div class="nbz-pb-card" style="--seg:<?php echo esc_attr( (string) $playbook['color'] ); ?>">
                        <h3 class="nbz-pb-card__title"><?php echo esc_html( (string) $playbook['title'] ); ?></h3>
                        <p class="nbz-pb-card__desc"><?php echo esc_html( (string) $playbook['desc'] ); ?></p>
                        <div class="nbz-pb-card__footer"><span>مخاطبان: <strong><?php echo esc_html( number_format_i18n( (int) $playbook['count'] ) ); ?></strong></span><a class="button button-primary button-small" href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( (string) $playbook['cta'] ); ?></a></div>
                    </div>
                <?php endforeach; ?>
            </div></div>
        </div>
        <?php
    }
}
