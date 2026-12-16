<?php

function wedevs_pm_required( $value ) {
    return is_scalar( $value ) ? trim( (string) $value ) : false;
}

function wedevs_pm_numeric( $value ) {
    return is_numeric( $value );
}

/**
 * At most N characters (max:N), or N bytes for TEXT columns (max:N,bytes).
 */
function wedevs_pm_max( $value, $args ) {
    if ( ! is_scalar( $value ) ) {
        return false;
    }

    $value = (string) $value;
    $limit = isset( $args[0] ) ? (int) $args[0] : 255;
    $bytes = isset( $args[1] ) && 'bytes' === trim( $args[1] );

    return ( $bytes ? strlen( $value ) : mb_strlen( $value ) ) <= $limit;
}

function wedevs_pm_email( $value ) {
    return is_email( $value );
}

/**
 * Greater than zero (gtz)
 */
function wedevs_pm_gtz( $value ) {

	$filter_options = array( 
    'options' => array( 'min_range' => 1 ) 
	);

	if( filter_var( $value, FILTER_VALIDATE_INT, $filter_options ) !== FALSE) {
		return true;
	} 

	return false;
}

function wedevs_pm_unique ($value, $args) {
    if ( ! is_scalar( $value ) ) {
        return false;
    }

    // Listing all the variables
    list($model, $collumn) = $args;
    if ( empty( $collumn ) ) {
        $collumn = 'title';
    }

    
    $id = empty( $args[2] ) ? 0 : intval( $args[2] );
    

    // The model's store, e.g. Project_Store for pm_unique:Project,title.
    $store = "WeDevs\\PM\\" . $model . "\\DataStore\\" . $model . "_Store";
    $class = "WeDevs\\PM\\" . $model . "\\Models\\" . $model;

    if ( class_exists( $store ) && class_exists( $class ) && in_array( $collumn, $class::FIELDS, true ) ) {
        global $wpdb;

        return ! ( new $store() )->count( [ 'where' => [ $collumn => $value ], 'extra' => $wpdb->prepare( ' AND id != %d', $id ) ] );
    }

    return true;
}
