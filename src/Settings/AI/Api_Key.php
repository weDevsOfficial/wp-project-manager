<?php

namespace WeDevs\PM\Settings\AI;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Encrypts AI provider API keys at rest (AES-256-CBC keyed by the auth salt).
 */
class Api_Key {

    /**
     * Encrypt API key
     *
     * @param string $api_key
     * @return string
     */
    public static function encrypt( $api_key ) {
        if ( empty( $api_key ) ) {
            return '';
        }

        $key = wp_salt( 'auth' );
        $method = 'AES-256-CBC';
        $iv_length = openssl_cipher_iv_length( $method );

        if ( $iv_length === false ) {
            return '';
        }

        $iv = openssl_random_pseudo_bytes( $iv_length );
        if ( $iv === false ) {
            return '';
        }

        $encrypted = openssl_encrypt( $api_key, $method, $key, 0, $iv );

        if ( $encrypted === false ) {
            return '';
        }

        $result = base64_encode( $encrypted . '::' . $iv );

        return $result;
    }

    /**
     * Decrypt API key
     *
     * @param string $encrypted_key
     * @return string
     */
    public static function decrypt( $encrypted_key ) {
        if ( empty( $encrypted_key ) ) {
            return '';
        }

        $key = wp_salt( 'auth' );
        $method = 'AES-256-CBC';

        $data = base64_decode( $encrypted_key );
        if ( $data === false ) {
            return '';
        }

        $parts = explode( '::', $data, 2 );
        if ( count( $parts ) !== 2 ) {
            return '';
        }

        list( $encrypted, $iv ) = $parts;

        $decrypted = openssl_decrypt( $encrypted, $method, $key, 0, $iv );

        if ( $decrypted === false ) {
            return '';
        }

        return $decrypted;
    }
}
