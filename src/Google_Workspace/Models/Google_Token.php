<?php
namespace WeDevs\PM\Google_Workspace\Models;

use WeDevs\PM\Core\Abstracts\Base_Model;

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * A user's Google OAuth grant (pm_google_tokens), tokens encrypted at rest.
 */
class Google_Token extends Base_Model {

    const TABLE = 'pm_google_tokens';

    const FIELDS = [
        'user_id',
        'google_email',
        'access_token',
        'refresh_token',
        'scope',
        'expires_at',
        'last_used_at',
    ];
}
