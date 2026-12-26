<?php
namespace Nabz\Admin\Views;

use Nabz\Support\Icons;

defined( 'ABSPATH' ) || exit;

final class CashbackWidgetPreview {
    public function render(): void {
        ?>
        <dialog id="nbz-cashback-widget-preview" class="nbz-cashback-widget-preview" aria-labelledby="nbz-cashback-widget-preview-title">
            <div class="nbz-cashback-widget-preview__box">
                <header class="nbz-cashback-widget-preview__header">
                    <h2 id="nbz-cashback-widget-preview-title" data-nbz-cashback-preview-title></h2>
                    <button type="button" class="ss-preview__close" data-nbz-cashback-preview-close aria-label="بستن پیش‌نمایش" autofocus>×</button>
                </header>
                <div class="nbz-cashback-widget-preview__samples" dir="rtl">
                    <section data-nbz-cashback-sample="cashback_product_widget" hidden>
                        <div class="nbz-cashback-widget-preview__product"><strong>محصول نمونه</strong><span>۱٬۲۵۰٬۰۰۰ تومان</span></div>
                        <aside class="nbz-cashback-offer">
                            <span class="nbz-cashback-offer__icon"><?php $this->gift_icon(); ?></span>
                            <span class="nbz-cashback-offer__copy"><strong data-nbz-cashback-preview="product"></strong><small>پس از تکمیل سفارش، <span data-nbz-cashback-example="{amount}"></span> اعتبار برای خرید بعدی می‌گیرید.</small></span>
                        </aside>
                    </section>
                    <section data-nbz-cashback-sample="cashback_loop_badge" hidden>
                        <article class="nbz-cashback-widget-preview__product nbz-cashback-widget-preview__product--listing">
                            <strong>محصول نمونه</strong><span>۱٬۲۵۰٬۰۰۰ تومان</span>
                            <span class="nbz-cashback-badge nbz-cashback-badge--loop"><?php $this->gift_icon(); ?><span class="nbz-cashback-badge__label" data-nbz-cashback-example="{amount} کش‌بک"></span></span>
                        </article>
                    </section>
                    <section data-nbz-cashback-sample="cashback_cart_widget" hidden>
                        <?php $this->render_wallet( 'cart' ); ?>
                    </section>
                    <section data-nbz-cashback-sample="cashback_checkout_widget" hidden>
                        <div class="nbz-cashback-widget-preview__product"><strong>خلاصه سفارش</strong><span>۱٬۲۵۰٬۰۰۰ تومان</span></div>
                        <?php $this->render_wallet( 'checkout' ); ?>
                    </section>
                    <section data-nbz-cashback-sample="cashback_account_widget" hidden>
                        <?php $this->render_wallet( 'account' ); ?>
                        <section class="nbz-cashback-history" aria-label="گردش اعتبار">
                            <div class="nbz-cashback-history__head"><h3>گردش اعتبار</h3></div>
                            <div class="nbz-cashback-history__table-wrap"><table>
                                <thead><tr><th scope="col">رویداد</th><th scope="col">مبلغ</th></tr></thead>
                                <tbody><tr><td data-label="رویداد"><span class="nbz-cashback-history__type nbz-cashback-history__type--earned">کسب اعتبار</span></td><td data-label="مبلغ"><strong class="nbz-cashback-history__amount nbz-cashback-history__amount--plus" data-nbz-cashback-example="+{amount}"></strong></td></tr></tbody>
                            </table></div>
                        </section>
                    </section>
                    <section data-nbz-cashback-sample="cashback_modal_enabled" hidden>
                        <div class="nbz-cashback-modal__dialog">
                            <div class="nbz-cashback-modal__medal" aria-hidden="true"><?php $this->gift_icon(); ?><span data-nbz-cashback-example="{percent}٪"></span></div>
                            <span class="nbz-cashback-modal__eyebrow">هدیهٔ خرید بعدی شما</span>
                            <h3 data-nbz-cashback-preview="modal-title"></h3>
                            <p data-nbz-cashback-preview="modal-text"></p>
                            <div class="nbz-cashback-modal__steps" aria-label="روش دریافت کش‌بک"><span><i>۱</i>خرید را تکمیل کنید</span><span><i>۲</i>اعتبار بگیرید</span><span><i>۳</i>در خرید بعدی خرج کنید</span></div>
                            <span class="nbz-cashback-button" data-nbz-cashback-preview="modal-button"></span>
                        </div>
                    </section>
                </div>
                <p class="nbz-cashback-widget-preview__note">نمونه با داده‌های آزمایشی</p>
            </div>
        </dialog>
        <?php
    }

    private function render_wallet( string $context ): void {
        ?>
        <div class="nbz-cashback-wallet nbz-cashback-wallet--<?php echo esc_attr( $context ); ?>">
            <div class="nbz-cashback-wallet__head">
                <span class="nbz-cashback-wallet__mark"><?php $this->gift_icon(); ?></span>
                <div>
                    <small data-nbz-cashback-preview="account-title"></small>
                    <strong data-nbz-cashback-example="{balance}"></strong>
                </div>
            </div>
            <div class="nbz-cashback-wallet__main">
                <?php if ( $context === 'account' ) : ?>
                    <div class="nbz-cashback-wallet__expiry"><span data-nbz-cashback-preview-expiry></span></div>
                <?php else : ?>
                    <p data-nbz-cashback-preview="cart"></p>
                    <small>اعتبار پس از تکمیل سفارش قابل استفاده است.</small>
                <?php endif; ?>
            </div>
            <div class="nbz-cashback-wallet__action">
                <span class="nbz-cashback-button"><?php echo esc_html( $context === 'account' ? 'استفاده در سبد خرید' : 'استفاده از موجودی' ); ?></span>
            </div>
        </div>
        <?php
    }

    private function gift_icon(): void {
        echo wp_kses( Icons::get( 'gift' ), Icons::allowed_html() );
    }
}
