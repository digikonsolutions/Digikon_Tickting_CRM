<?php

namespace Tests\Support;

use CBOR\ByteStringObject;
use CBOR\MapItem;
use CBOR\MapObject;
use CBOR\NegativeIntegerObject;
use CBOR\TextStringObject;
use CBOR\UnsignedIntegerObject;
use ParagonIE\ConstantTime\Base64UrlSafe;

/**
 * A pretend phone for tests: a real P-256 key that answers WebAuthn set-up and sign-in requests the way a browser
 * would, so the server's checks run on genuine signatures. Switches make it misbehave.
 */
final class FakePhone
{
    private \OpenSSLAsymmetricKey $key;

    public string $id;

    public int $counter = 0;

    public ?string $userHandle = null;

    public bool $userVerified = true;

    public string $origin = 'http://localhost:5173';

    public string $rpId = 'localhost';

    public function __construct()
    {
        $this->key = openssl_pkey_new(self::options() + ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $this->id = random_bytes(32);
    }

    /**
     * @param  array<string, mixed>  $options  the server's creation options
     * @return array<string, mixed>
     */
    public function create(array $options): array
    {
        $details = openssl_pkey_get_details($this->key)['ec'];
        $cose = MapObject::create([
            MapItem::create(UnsignedIntegerObject::create(1), UnsignedIntegerObject::create(2)),          // kty: EC2
            MapItem::create(UnsignedIntegerObject::create(3), NegativeIntegerObject::create(-7)),          // alg: ES256
            MapItem::create(NegativeIntegerObject::create(-1), UnsignedIntegerObject::create(1)),          // curve: P-256
            MapItem::create(NegativeIntegerObject::create(-2), ByteStringObject::create(str_pad($details['x'], 32, "\0", STR_PAD_LEFT))),
            MapItem::create(NegativeIntegerObject::create(-3), ByteStringObject::create(str_pad($details['y'], 32, "\0", STR_PAD_LEFT))),
        ]);
        // Real phones keep the account handle and send it back when signing.
        $this->userHandle = $options['user']['id'];
        $authData = $this->authData(0x40).str_repeat("\0", 16).pack('n', strlen($this->id)).$this->id.(string) $cose;
        $attestation = MapObject::create([
            MapItem::create(TextStringObject::create('fmt'), TextStringObject::create('none')),
            MapItem::create(TextStringObject::create('attStmt'), MapObject::create([])),
            MapItem::create(TextStringObject::create('authData'), ByteStringObject::create($authData)),
        ]);

        return $this->wrap([
            'clientDataJSON' => self::encode($this->clientData('webauthn.create', $options['challenge'])),
            'attestationObject' => self::encode((string) $attestation),
            'transports' => ['internal'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $options  the server's request options
     * @return array<string, mixed>
     */
    public function sign(array $options): array
    {
        $this->counter++;
        $authData = $this->authData(0);
        $clientData = $this->clientData('webauthn.get', $options['challenge']);
        openssl_sign($authData.hash('sha256', $clientData, true), $signature, $this->key, OPENSSL_ALGO_SHA256);

        return $this->wrap([
            'clientDataJSON' => self::encode($clientData),
            'authenticatorData' => self::encode($authData),
            'signature' => self::encode($signature),
            'userHandle' => $this->userHandle,
        ]);
    }

    private function authData(int $extra): string
    {
        $flags = 0x01 | ($this->userVerified ? 0x04 : 0) | $extra;

        return hash('sha256', $this->rpId, true).chr($flags).pack('N', $this->counter);
    }

    private function clientData(string $type, string $challenge): string
    {
        return (string) json_encode(['type' => $type, 'challenge' => $challenge, 'origin' => $this->origin, 'crossOrigin' => false], JSON_UNESCAPED_SLASHES);
    }

    /** @param array<string, mixed> $response @return array<string, mixed> */
    private function wrap(array $response): array
    {
        $id = self::encode($this->id);

        return ['id' => $id, 'rawId' => $id, 'type' => 'public-key', 'authenticatorAttachment' => 'platform', 'clientExtensionResults' => [], 'response' => $response];
    }

    private static function encode(string $bytes): string
    {
        return Base64UrlSafe::encodeUnpadded($bytes);
    }

    /** OpenSSL on Windows needs to be told where its configuration is. @return array<string, string> */
    private static function options(): array
    {
        $config = dirname(PHP_BINARY).'/extras/ssl/openssl.cnf';

        return is_file($config) ? ['config' => $config] : [];
    }
}
