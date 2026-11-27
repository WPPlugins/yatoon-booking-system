<?php
/**
 * WebAuthn (passkey) verification without external libraries.
 *
 * Only the public key is kept on the site; the private key never leaves the
 * customer's device. Attestation is not requested ("none"), so no certificate
 * chains are handled. Supported keys: ES256 (P-256) and RS256, which cover
 * every current platform authenticator.
 *
 * @package Yatoon_Booking_System
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class YATOON_WebAuthn {

    /** Browsers only offer passkeys on HTTPS pages (and on localhost while developing). */
    public static function secure_site() {
        $host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
        return 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME ) || 'localhost' === $host || '127.0.0.1' === $host;
    }

    /** Relying party ID: the site's host name, without port. */
    public static function rp_id() {
        return strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
    }

    /** Origins a ceremony may come from: the public site and, if different, the WordPress address. */
    public static function origins() {
        $origins = array();
        foreach ( array( home_url(), site_url() ) as $url ) {
            $parts = wp_parse_url( $url );
            if ( empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
                continue;
            }
            $origins[] = strtolower( $parts['scheme'] . '://' . $parts['host'] ) . ( empty( $parts['port'] ) ? '' : ':' . (int) $parts['port'] );
        }
        return array_values( array_unique( $origins ) );
    }

    /* ── Encoding helpers ─────────────────────────────────────────────────────── */

    public static function b64u_encode( $bytes ) {
        return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- WebAuthn uses base64url for binary values.
    }

    /** Strict base64url decode; returns null for anything that is not base64url. */
    public static function b64u_decode( $text ) {
        $text = (string) $text;
        if ( '' === $text || ! preg_match( '/^[A-Za-z0-9_-]+$/D', $text ) ) {
            return null;
        }
        $decoded = base64_decode( strtr( $text, '-_', '+/' ) . str_repeat( '=', ( 4 - strlen( $text ) % 4 ) % 4 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- WebAuthn uses base64url for binary values.
        return false === $decoded ? null : $decoded;
    }

    /**
     * Minimal CBOR decoder for WebAuthn: integers, byte and text strings, arrays,
     * maps and simple values with definite lengths. Throws on anything else.
     *
     * @param string $data   CBOR bytes.
     * @param int    $offset Read position, advanced past the decoded item.
     * @param int    $depth  Nesting guard.
     * @return mixed
     * @throws UnexpectedValueException On malformed or unsupported input.
     */
    public static function cbor_decode( $data, &$offset, $depth = 0 ) {
        if ( $depth > 16 || $offset >= strlen( $data ) ) {
            throw new UnexpectedValueException( 'cbor' );
        }
        $initial = ord( $data[ $offset++ ] );
        $major   = $initial >> 5;
        $info    = $initial & 31;
        if ( $info < 24 ) {
            $value = $info;
        } elseif ( $info <= 27 ) {
            $size = 1 << ( $info - 24 );
            if ( $offset + $size > strlen( $data ) ) {
                throw new UnexpectedValueException( 'cbor' );
            }
            $value = 0;
            for ( $i = 0; $i < $size; $i++ ) {
                $value = ( $value << 8 ) | ord( $data[ $offset + $i ] );
            }
            $offset += $size;
            if ( $value < 0 ) {
                throw new UnexpectedValueException( 'cbor' );
            }
        } else {
            throw new UnexpectedValueException( 'cbor' ); // Indefinite lengths are never used here.
        }
        switch ( $major ) {
            case 0:
                return $value;
            case 1:
                return -1 - $value;
            case 2:
            case 3:
                if ( $value > strlen( $data ) - $offset ) {
                    throw new UnexpectedValueException( 'cbor' );
                }
                $bytes   = substr( $data, $offset, $value );
                $offset += $value;
                return $bytes;
            case 4:
                $list = array();
                for ( $i = 0; $i < $value; $i++ ) {
                    $list[] = self::cbor_decode( $data, $offset, $depth + 1 );
                }
                return $list;
            case 5:
                $map = array();
                for ( $i = 0; $i < $value; $i++ ) {
                    $key = self::cbor_decode( $data, $offset, $depth + 1 );
                    if ( ! is_int( $key ) && ! is_string( $key ) ) {
                        throw new UnexpectedValueException( 'cbor' );
                    }
                    $map[ $key ] = self::cbor_decode( $data, $offset, $depth + 1 );
                }
                return $map;
            case 7:
                if ( 20 === $value ) {
                    return false;
                }
                if ( 21 === $value ) {
                    return true;
                }
                if ( 22 === $value ) {
                    return null;
                }
        }
        throw new UnexpectedValueException( 'cbor' );
    }

    public static function der_length( $length ) {
        if ( $length < 128 ) {
            return chr( $length );
        }
        $bytes = ltrim( pack( 'N', $length ), "\0" );
        return chr( 0x80 | strlen( $bytes ) ) . $bytes;
    }

    public static function der( $tag, $content ) {
        return chr( $tag ) . self::der_length( strlen( $content ) ) . $content;
    }

    /** Convert a COSE public key (map) to a PEM key OpenSSL can verify with. */
    public static function cose_to_pem( $cose ) {
        if ( ! is_array( $cose ) || ! isset( $cose[1], $cose[3] ) ) {
            return null;
        }
        $der = '';
        if ( 2 === $cose[1] && -7 === $cose[3] ) { // EC2, ES256 on P-256.
            if ( ( $cose[-1] ?? 0 ) !== 1 || ! is_string( $cose[-2] ?? null ) || ! is_string( $cose[-3] ?? null ) || 32 !== strlen( $cose[-2] ) || 32 !== strlen( $cose[-3] ) ) {
                return null;
            }
            $der = hex2bin( '3059301306072a8648ce3d020106082a8648ce3d030107034200' ) . "\x04" . $cose[-2] . $cose[-3];
        } elseif ( 3 === $cose[1] && -257 === $cose[3] ) { // RSA, RS256.
            $n = $cose[-1] ?? null;
            $e = $cose[-2] ?? null;
            if ( ! is_string( $n ) || ! is_string( $e ) || strlen( $n ) < 256 || '' === $e ) {
                return null;
            }
            $int = static function ( $bytes ) {
                $bytes = ltrim( $bytes, "\0" );
                if ( '' === $bytes || ord( $bytes[0] ) > 127 ) {
                    $bytes = "\0" . $bytes;
                }
                return self::der( 0x02, $bytes );
            };
            $key = self::der( 0x30, $int( $n ) . $int( $e ) );
            $alg = self::der( 0x30, hex2bin( '06092a864886f70d010101' ) . "\x05\x00" );
            $der = self::der( 0x30, $alg . self::der( 0x03, "\0" . $key ) );
        } else {
            return null;
        }
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split( base64_encode( $der ), 64, "\n" ) . "-----END PUBLIC KEY-----\n"; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PEM encoding.
    }

    /* ── Verification (pure functions, no WordPress state) ────────────────────── */

    /**
     * Check clientDataJSON against the expected ceremony, challenge and origins.
     *
     * @return true|WP_Error
     */
    public static function check_client_data( $client_data_json, $type, $challenge, $origins ) {
        $client = json_decode( (string) $client_data_json, true );
        if ( ! is_array( $client ) || ( $client['type'] ?? '' ) !== $type ) {
            return new WP_Error( 'passkey_client', 'type' );
        }
        if ( ! is_string( $client['challenge'] ?? null ) || ! hash_equals( (string) $challenge, $client['challenge'] ) ) {
            return new WP_Error( 'passkey_client', 'challenge' );
        }
        if ( ! in_array( strtolower( (string) ( $client['origin'] ?? '' ) ), (array) $origins, true ) || ! empty( $client['crossOrigin'] ) ) {
            return new WP_Error( 'passkey_client', 'origin' );
        }
        return true;
    }

    /**
     * Check the authenticator data header: relying party, user presence and verification.
     *
     * @return array|WP_Error Parsed header: flags, count.
     */
    public static function check_auth_data( $auth_data, $rp_id ) {
        if ( strlen( (string) $auth_data ) < 37 ) {
            return new WP_Error( 'passkey_data', 'short' );
        }
        if ( ! hash_equals( hash( 'sha256', $rp_id, true ), substr( $auth_data, 0, 32 ) ) ) {
            return new WP_Error( 'passkey_data', 'rp' );
        }
        $flags = ord( $auth_data[32] );
        if ( ! ( $flags & 0x01 ) || ! ( $flags & 0x04 ) ) { // User present and user verified.
            return new WP_Error( 'passkey_data', 'flags' );
        }
        $count = unpack( 'N', substr( $auth_data, 33, 4 ) );
        return array(
            'flags' => $flags,
            'count' => (int) $count[1],
        );
    }

    /**
     * Verify a registration (navigator.credentials.create) response.
     *
     * @return array|WP_Error { id: raw credential id, pem, count }.
     */
    public static function verify_registration( $challenge, $client_data_json, $attestation_object, $rp_id, $origins ) {
        $client = self::check_client_data( $client_data_json, 'webauthn.create', $challenge, $origins );
        if ( is_wp_error( $client ) ) {
            return $client;
        }
        try {
            $offset = 0;
            $object = self::cbor_decode( (string) $attestation_object, $offset );
        } catch ( UnexpectedValueException $e ) {
            return new WP_Error( 'passkey_data', 'cbor' );
        }
        if ( ! is_array( $object ) || ! is_string( $object['authData'] ?? null ) ) {
            return new WP_Error( 'passkey_data', 'attestation' );
        }
        $auth_data = $object['authData'];
        $header    = self::check_auth_data( $auth_data, $rp_id );
        if ( is_wp_error( $header ) ) {
            return $header;
        }
        if ( ! ( $header['flags'] & 0x40 ) || strlen( $auth_data ) < 55 ) { // Attested credential data must be present.
            return new WP_Error( 'passkey_data', 'credential' );
        }
        $length = unpack( 'n', substr( $auth_data, 53, 2 ) );
        $length = (int) $length[1];
        if ( $length < 16 || $length > 1023 || strlen( $auth_data ) < 55 + $length + 1 ) {
            return new WP_Error( 'passkey_data', 'credential' );
        }
        $id     = substr( $auth_data, 55, $length );
        $offset = 55 + $length;
        try {
            $cose = self::cbor_decode( $auth_data, $offset );
        } catch ( UnexpectedValueException $e ) {
            return new WP_Error( 'passkey_data', 'key' );
        }
        $pem = self::cose_to_pem( $cose );
        if ( ! $pem || false === openssl_pkey_get_public( $pem ) ) {
            return new WP_Error( 'passkey_key', 'unsupported' );
        }
        return array(
            'id'    => $id,
            'pem'   => $pem,
            'count' => $header['count'],
        );
    }

    /**
     * Verify a sign-in (navigator.credentials.get) response against a stored key.
     *
     * @return int|WP_Error New signature counter.
     */
    public static function verify_assertion( $challenge, $client_data_json, $auth_data, $signature, $pem, $stored_count, $rp_id, $origins ) {
        $client = self::check_client_data( $client_data_json, 'webauthn.get', $challenge, $origins );
        if ( is_wp_error( $client ) ) {
            return $client;
        }
        $header = self::check_auth_data( $auth_data, $rp_id );
        if ( is_wp_error( $header ) ) {
            return $header;
        }
        if ( 1 !== openssl_verify( $auth_data . hash( 'sha256', (string) $client_data_json, true ), (string) $signature, (string) $pem, OPENSSL_ALGO_SHA256 ) ) {
            return new WP_Error( 'passkey_signature', 'signature' );
        }
        // A counter that stops increasing points to a cloned key; synced passkeys always report 0.
        if ( ( $header['count'] > 0 || $stored_count > 0 ) && $header['count'] <= (int) $stored_count ) {
            return new WP_Error( 'passkey_counter', 'counter' );
        }
        return $header['count'];
    }
}
