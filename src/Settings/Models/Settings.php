<?php

namespace WeDevs\PM\Settings\Models;

use ArrayAccess;
use WeDevs\PM\Core\Abstracts\Base_Model;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * A settings row (pm_settings); global rows have no project_id. The value is
 * stored encoded (JSON, or serialized in old rows) and reads decoded.
 * ArrayAccess because add-ons read saved rows as $setting['key'].
 */
class Settings extends Base_Model implements ArrayAccess {

    const TABLE = 'pm_settings';

    const FIELDS = [
        'key',
        'value',
        'project_id',
        'created_by',
        'updated_by',
    ];

    public static $hideSettings = [
        'zapier_api',
        'ai_api_key_openai',
        'ai_api_key_anthropic',
        'ai_api_key_google',
        'github_access_token',
        'notion_access_token',
        'pusher_secret',
        // Tokens of the old Asana and ActiveCollab importers, still stored on sites that used them.
        'asana_credentials',
        'activecol_credentials',
    ];

    /**
     * Secrets stored inside an array setting (setting key => sub-keys). They are
     * never sent to the browser; a `{sub_key}_set` flag says whether one is saved.
     */
    public static $secretSubkeys = [
        'invoice' => [ 'secret_key', 'live_secret_key' ],
    ];

    /**
     * Sub-keys of an array setting only a site admin may change (setting key =>
     * sub-keys). Pro's GitHub two-way sync writes to the repository in git_bit
     * with the site's token; the project settings screen saves git_bit without it.
     */
    public static $adminSubkeys = [
        'git_bit' => [ 'github_repo' ],
    ];

    /**
     * Strip secret sub-keys from a setting value before it leaves the server.
     *
     * @param string $key
     * @param mixed  $value
     * @return mixed
     */
    public static function redact_secret_subkeys( $key, $value ) {
        if ( empty( self::$secretSubkeys[ $key ] ) || ! is_array( $value ) ) {
            return $value;
        }

        foreach ( self::$secretSubkeys[ $key ] as $sub_key ) {
            $value[ $sub_key . '_set' ] = ! empty( $value[ $sub_key ] );
            $value[ $sub_key ]          = '';
        }

        return $value;
    }

    /**
     * Keep a stored secret when a save sends the sub-key back empty (the form
     * never receives the real value, so blank means "unchanged").
     *
     * @param string $key
     * @param mixed  $incoming New value.
     * @param mixed  $stored   Value currently saved.
     * @return mixed
     */
    public static function keep_secret_subkeys( $key, $incoming, $stored ) {
        if ( empty( self::$secretSubkeys[ $key ] ) || ! is_array( $incoming ) ) {
            return $incoming;
        }

        foreach ( self::$secretSubkeys[ $key ] as $sub_key ) {
            unset( $incoming[ $sub_key . '_set' ] );

            if ( ( ! isset( $incoming[ $sub_key ] ) || '' === $incoming[ $sub_key ] ) && is_array( $stored ) && ! empty( $stored[ $sub_key ] ) ) {
                $incoming[ $sub_key ] = $stored[ $sub_key ];
            }
        }

        return $incoming;
    }

    /**
     * A save by anyone but a site admin keeps the stored admin-only sub-keys,
     * whatever the request sent for them.
     *
     * @param string $key
     * @param mixed  $incoming New value.
     * @param mixed  $stored   Value currently saved.
     * @return mixed
     */
    public static function keep_admin_subkeys( $key, $incoming, $stored ) {
        if ( empty( self::$adminSubkeys[ $key ] ) || ! is_array( $incoming ) || current_user_can( 'manage_options' ) ) {
            return $incoming;
        }

        foreach ( self::$adminSubkeys[ $key ] as $sub_key ) {
            unset( $incoming[ $sub_key ] );

            if ( is_array( $stored ) && isset( $stored[ $sub_key ] ) ) {
                $incoming[ $sub_key ] = $stored[ $sub_key ];
            }
        }

        return $incoming;
    }

    /**
     * @param string $key      Column.
     * @param mixed  $fallback Value when missing.
     *
     * @return mixed The value column decoded.
     */
    public function get_prop( $key, $fallback = null ) {
        $value = parent::get_prop( $key, $fallback );

        return 'value' === $key ? self::decode_value( $value ) : $value;
    }

    /**
     * A value as it is stored: arrays and scalars as JSON, JSON strings as is.
     *
     * @param mixed $value Value.
     *
     * @return string
     */
    public static function encode_value( $value ) {
        if ( null === $value || '' === $value ) {
            return '';
        }

        if ( is_array( $value ) || is_object( $value ) ) {
            $encoded = json_encode( $value, JSON_UNESCAPED_UNICODE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- false on bad UTF-8 picks the fallback, as before.

            return false === $encoded ? serialize( $value ) : $encoded; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- fallback the model always had.
        }

        if ( is_string( $value ) && self::is_json( $value ) ) {
            return $value;
        }

        $encoded = json_encode( $value, JSON_UNESCAPED_UNICODE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- false on bad UTF-8 picks the fallback, as before.

        return false === $encoded ? (string) $value : $encoded;
    }

    /**
     * A stored value decoded: JSON first, then old serialized rows, else the
     * plain string.
     *
     * @param mixed $value Stored value.
     *
     * @return mixed
     */
    public static function decode_value( $value ) {
        if ( null === $value || '' === $value ) {
            return $value;
        }

        $decoded = json_decode( $value, true );

        if ( json_last_error() === JSON_ERROR_NONE ) {
            return $decoded;
        }

        $unserialized = @unserialize( $value, [ 'allowed_classes' => false ] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- no objects allowed.

        return false !== $unserialized ? $unserialized : $value;
    }

    /**
     * @param string $value Value.
     *
     * @return bool
     */
    private static function is_json( $value ) {
        json_decode( $value );

        return json_last_error() === JSON_ERROR_NONE;
    }

    /**
     * @param mixed $offset Column.
     *
     * @return bool
     */
    #[\ReturnTypeWillChange]
    public function offsetExists( $offset ) {
        return isset( $this->data[ $offset ] );
    }

    /**
     * @param mixed $offset Column.
     *
     * @return mixed
     */
    #[\ReturnTypeWillChange]
    public function offsetGet( $offset ) {
        return $this->get_prop( $offset );
    }

    /**
     * @param mixed $offset Column.
     * @param mixed $value  Value.
     *
     * @return void
     */
    #[\ReturnTypeWillChange]
    public function offsetSet( $offset, $value ) {
        $this->set_prop( $offset, $value );
    }

    /**
     * @param mixed $offset Column.
     *
     * @return void
     */
    #[\ReturnTypeWillChange]
    public function offsetUnset( $offset ) {
        unset( $this->data[ $offset ] );
    }
}
