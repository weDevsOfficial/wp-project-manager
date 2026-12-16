<?php

namespace WeDevs\PM\Common\Traits;

use ReflectionClass;
use WeDevs\PM\Core\File_System\File_System;
use WeDevs\PM\File\DataStore\File_Store;

trait File_Attachment {

    private function attach_files( $entity, $files ) {
    	
        $reflector   = new ReflectionClass( $entity );
        $entity_type = $reflector->getShortName();
        $entity_type = strtolower( $entity_type );
        $parent = isset( $entity->parent_id ) ? $entity->parent_id : 0; 
        
        $attachment_ids = File_System::multiple_upload( $files );
        $store          = new File_Store();

        foreach ( $attachment_ids as $attachment_id ) {
            $store->create([
                'fileable_id'   => $entity->id,
                'fileable_type' => $entity_type,
                'attachment_id' => $attachment_id,
                'project_id'    => $entity->project_id,
                'parent'        => $parent,
                'type'          => isset( $entity->type ) ? $entity->type : 'file'
            ]);
        }
    }

    private function detach_files( $entity, $file_ids = [] ) {
        $type = strtolower( ( new ReflectionClass( $entity ) )->getShortName() );

        ( new File_Store() )->detach( $type, $entity->get_id(), array_map( 'intval', (array) $file_ids ) );
    }
}
