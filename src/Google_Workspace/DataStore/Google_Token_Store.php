<?php
namespace WeDevs\PM\Google_Workspace\DataStore;

use WeDevs\PM\Core\Abstracts\Base_Store;
use WeDevs\PM\Google_Workspace\Models\Google_Token;

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Per-user Google OAuth tokens (pm_google_tokens).
 */
class Google_Token_Store extends Base_Store {

    /**
     * @var string
     */
    protected $model = Google_Token::class;
}
