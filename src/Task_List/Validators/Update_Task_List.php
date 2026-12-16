<?php

namespace WeDevs\PM\Task_List\Validators;

use WeDevs\PM\Core\Validator\Abstract_Validator;

class Update_Task_List extends Abstract_Validator {
    public function messages() {
        return [
            'title.required' => __( 'Task list title is required.', 'wedevs-project-manager' ),
            'id.required'    => __( 'Task list ID is required.', 'wedevs-project-manager' ),
            'id.gtz'         => __( 'Task list ID must be greater than zero', 'wedevs-project-manager' ),
        ];
    }

    public function rules() {
        return [
            'title' => 'required|max:255',
            'description' => 'max:65535,bytes',
            'id'    => 'required|gtz', //Greater than zero (gtz)
        ];
    }
}
