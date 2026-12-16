<?php

namespace WeDevs\PM\Core\Database;

use Reflection;
use WeDevs\PM\Core\Abstracts\Base_Model;

abstract class Model_Observer {

    public function handle( $resource, $act, $old = null ) {
        if ( method_exists( $this, $act ) ) {
            $this->$act( $resource, $old );
        }
    }

    /**
     * Call the observer method named after each changed column.
     *
     * @param object          $resource Model after the update.
     * @param Base_Model|null $previous The row before it, for data-store models.
     */
    public function call_attribute_methods( $resource, $previous = null ) {
        if ( $resource instanceof Base_Model ) {
            $fillable_attributes = $resource::FIELDS;
            $old = $previous instanceof Base_Model ? $previous->to_array() : [];
            $new = $resource->to_array();
        } else {
            $fillable_attributes = $resource->getFillable();
            $old = $resource->getOriginal();
            $new = $resource->getAttributes();
        }

        foreach ( $fillable_attributes as $attribute ) {
            // array_key_exists, not isset: a first value set on an empty field
            // (or a value cleared) is a change too.
            if ( ! array_key_exists( $attribute, $old ) || ! array_key_exists( $attribute, $new ) ) {
                continue;
            }
            if ( $old[$attribute] != $new[$attribute]  && method_exists( $this, $attribute ) ) {
                $this->$attribute( $resource, $old[$attribute] );
            }
        }
    }

    abstract protected function created( $resource );

    abstract protected function updated( $resource );
}
