<?php

namespace WeDevs\PM\Common;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Batch reads for list serializers.
 *
 * A serializer queues the ids of a page with want(); the first get() of a
 * group then reads every queued id in one grouped query instead of one query
 * per item. Values live only while a run() is in progress, so nothing read
 * here survives into a later write in the same request.
 */
class Prefetch {

    /**
     * @var int
     */
    private static $depth = 0;

    /**
     * Group => [ id => true ] still to read.
     *
     * @var array
     */
    private static $wanted = [];

    /**
     * Group => [ id => value ].
     *
     * @var array
     */
    private static $values = [];

    /**
     * Run $callback with batching on; the values are dropped when the
     * outermost run ends.
     *
     * @param callable $callback Serializer.
     *
     * @return mixed What $callback returns.
     */
    public static function run( callable $callback ) {
        self::$depth++;

        try {
            return $callback();
        } finally {
            if ( 0 === --self::$depth ) {
                self::$wanted = [];
                self::$values = [];
            }
        }
    }

    /**
     * Queue ids for the next read of $group.
     *
     * @param string $group Group name.
     * @param int[]  $ids   Ids.
     *
     * @return void
     */
    public static function want( $group, array $ids ) {
        if ( ! self::$depth ) {
            return;
        }

        foreach ( $ids as $id ) {
            $id = (int) $id;

            if ( $id && ! ( isset( self::$values[ $group ] ) && array_key_exists( $id, self::$values[ $group ] ) ) ) {
                self::$wanted[ $group ][ $id ] = true;
            }
        }
    }

    /**
     * The value of $id in $group, reading every queued id of the group at once.
     *
     * @param string   $group   Group name.
     * @param int      $id      Id.
     * @param \Closure $load    Gets int[] ids, returns id => value for those it found
     *                          (a closure from code, never a callable name).
     * @param mixed    $default Value for ids $load did not return.
     *
     * @return mixed
     */
    public static function get( $group, $id, \Closure $load, $default = null ) {
        $id = (int) $id;

        if ( ! self::$depth ) {
            $found = $load->__invoke( [ $id ] );

            return array_key_exists( $id, $found ) ? $found[ $id ] : $default;
        }

        if ( isset( self::$values[ $group ] ) && array_key_exists( $id, self::$values[ $group ] ) ) {
            return self::$values[ $group ][ $id ];
        }

        $ids   = isset( self::$wanted[ $group ] ) ? array_keys( self::$wanted[ $group ] ) : [];
        $ids[] = $id;
        $ids   = array_values( array_unique( $ids ) );
        $found = $load->__invoke( $ids );

        unset( self::$wanted[ $group ] );

        foreach ( $ids as $one ) {
            self::$values[ $group ][ $one ] = array_key_exists( $one, $found ) ? $found[ $one ] : $default;
        }

        return self::$values[ $group ][ $id ];
    }
}
