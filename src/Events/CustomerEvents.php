<?php
namespace Nabz\Events;

defined( 'ABSPATH' ) || exit;

use Nabz\Container;
use Nabz\Jobs\Dispatcher;

class CustomerEvents {
    private Dispatcher $dispatcher;

    public function __construct( Container $c ) {
        $this->dispatcher = $c->get( Dispatcher::class );
    }

    public function register(): void {
        add_action( 'user_register',                 [ $this, 'on_register' ], 10, 1 );
        add_action( 'woocommerce_created_customer',  [ $this, 'on_register' ], 10, 1 );
    }

    public function on_register( int $user_id ): void {
        $phone = Helpers::user_phone( $user_id );
        if ( $phone === '' ) {
            return;
        }
        $u = get_user_by( 'id', $user_id );
        $this->dispatcher->queue(
            'user_registered',
            $phone,
            [
                'customer_name' => $u ? $u->display_name : '',
                'tracked_url'   => home_url( '/' ),
                'user_id'       => $user_id,
                'mobile'        => $phone,
            ],
            'reg:' . $user_id
        );
    }

}
