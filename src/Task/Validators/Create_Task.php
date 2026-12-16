<?php

namespace WeDevs\PM\Task\Validators;

use WeDevs\PM\Core\Validator\Abstract_Validator;

class Create_Task extends Abstract_Validator {
    public function messages() {
        return [
            'title.required'      => __( 'Task title is required.', 'wedevs-project-manager' ),
            'project_id.required' => __( 'Project ID is required.', 'wedevs-project-manager' ),
            'project_id.numeric'  => __( 'Project ID shoud be numeric.', 'wedevs-project-manager' ),
            'estimation.estimation' => __( 'The estimation must be between 0 and 9999 hours.', 'wedevs-project-manager' ),
        ];
    }

    public function rules() {
        return [
            'title'      => 'required|max:255',
            'description' => 'max:65535,bytes',
            'estimation'  => 'estimation',
            'project_id' => 'required|numeric',
        ];
    }
}
