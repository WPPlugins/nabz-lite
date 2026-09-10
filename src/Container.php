<?php
namespace Nabz;

defined( 'ABSPATH' ) || exit;

/**
 * Tiny manual DI container. Each entry is a Closure resolved on first access and cached.
 */
class Container {
    /** @var array<string,\Closure> */
    private array $factories = [];
    /** @var array<string,object> */
    private array $instances = [];

    public function set( string $id, \Closure $factory ): void {
        $this->factories[ $id ] = $factory;
        unset( $this->instances[ $id ] );
    }

    public function get( string $id ) {
        if ( isset( $this->instances[ $id ] ) ) {
            return $this->instances[ $id ];
        }
        if ( ! isset( $this->factories[ $id ] ) ) {
            throw new \RuntimeException( 'Requested Nabz service is not registered.' );
        }
        $this->instances[ $id ] = ( $this->factories[ $id ] )( $this );
        return $this->instances[ $id ];
    }
}
