<?php

namespace WeDevs\PM\Activity;

use ReflectionClass;
use Reflection;
use WeDevs\PM\Activity\Models\Activity;

class Activity_Log {

    /**
     * @param object      $resource Model the event is about.
     * @param string      $act      created, updated or deleting.
     * @param object|null $old      The row before an update (data-store models).
     */
    public static function entry( $resource, $act, $old = null ) {
        $reflector = new ReflectionClass( $resource );
        $resource_name = $reflector->getName();
        $resource_short_name = $reflector->getShortName();

        $observer = str_replace(
            "Models\\{$resource_short_name}",
            "Observers\\",
            $resource_name
        );

        $observer .= $resource_short_name . "_Observer";

        if ( class_exists( $observer ) ) {
            (new $observer)->handle( $resource, $act, $old );
        }
    }
}