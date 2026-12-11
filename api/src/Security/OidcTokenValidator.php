<?php

namespace App\Security;

use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class OidcTokenValidator
{
    private ?array $keys = null;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly string $issuer,
        private readonly string $jwksUri,
        private readonly string $audience,
    ) {
    }

    public function validate(string $token): array
    {
        $segments = explode('.', $token);
        if (3 !== \count($segments)) {
            throw new AuthenticationException('Invalid OIDC token.');
        }

        $header = $this->decodeJson($segments[0]);
        $payload = $this->decodeJson($segments[1]);
        if (($header['alg'] ?? null) !== 'RS256') {
            throw new AuthenticationException('OIDC tokens must use RS256.');
        }
        if (($payload['iss'] ?? null) !== $this->issuer) {
            throw new AuthenticationException('Unexpected OIDC issuer.');
        }
        if (!$this->audienceMatches($payload['aud'] ?? null)) {
            throw new AuthenticationException('Unexpected OIDC audience.');
        }
        if (!isset($payload['exp']) || !\is_int($payload['exp']) || $payload['exp'] <= time()) {
            throw new AuthenticationException('OIDC token expired.');
        }

        $key = $this->findKey($header['kid'] ?? null);
        $signedData = $segments[0].'.'.$segments[1];
        $signature = $this->base64UrlDecode($segments[2]);
        $publicKey = $this->publicKeyFromJwk($key);

        if (1 !== openssl_verify($signedData, $signature, $publicKey, OPENSSL_ALGO_SHA256)) {
            throw new AuthenticationException('Invalid OIDC signature.');
        }

        return $payload;
    }

    public static function rolesFromPayload(array $payload): array
    {
        $roles = ['ROLE_USER'];
        foreach (($payload['realm_access']['roles'] ?? []) as $role) {
            if (\is_string($role) && str_starts_with($role, 'ROLE_')) {
                $roles[] = $role;
            }
        }

        foreach (($payload['resource_access']['eventflow-front']['roles'] ?? []) as $role) {
            if (\is_string($role) && str_starts_with($role, 'ROLE_')) {
                $roles[] = $role;
            }
        }

        return array_values(array_unique($roles));
    }

    private function audienceMatches(string|array|null $audience): bool
    {
        if (\is_string($audience)) {
            return $audience === $this->audience;
        }
        if (\is_array($audience)) {
            return \in_array($this->audience, $audience, true);
        }

        return false;
    }

    private function decodeJson(string $value): array
    {
        $decoded = json_decode($this->base64UrlDecodeToString($value), true);
        if (!\is_array($decoded)) {
            throw new AuthenticationException('Invalid OIDC token payload.');
        }

        return $decoded;
    }

    private function base64UrlDecodeToString(string $value): string
    {
        return base64_decode(strtr($value, '-_', '+/').str_repeat('=', (4 - \strlen($value) % 4) % 4), true) ?: '';
    }

    private function base64UrlDecode(string $value): string
    {
        return $this->base64UrlDecodeToString($value);
    }

    private function findKey(?string $kid): array
    {
        if (null === $this->keys) {
            try {
                $response = $this->httpClient->request('GET', $this->jwksUri);
                $data = $response->toArray();
            } catch (ExceptionInterface) {
                throw new OidcUnavailableException();
            }
            if (!isset($data['keys']) || !\is_array($data['keys'])) {
                throw new OidcUnavailableException();
            }
            $this->keys = $data['keys'];
        }

        foreach ($this->keys as $key) {
            if (($key['kid'] ?? null) === $kid) {
                return $key;
            }
        }

        throw new AuthenticationException('OIDC signing key not found.');
    }

    private function publicKeyFromJwk(array $key): mixed
    {
        if (isset($key['x5c'][0]) && \is_string($key['x5c'][0])) {
            $certificate = "-----BEGIN CERTIFICATE-----\n"
                .chunk_split($key['x5c'][0], 64, "\n")
                .'-----END CERTIFICATE-----';
            $publicKey = openssl_pkey_get_public($certificate);
            if (false !== $publicKey) {
                return $publicKey;
            }
        }

        if (!isset($key['n'], $key['e']) || !\is_string($key['n']) || !\is_string($key['e'])) {
            throw new AuthenticationException('Invalid OIDC signing key.');
        }

        $modulus = $this->base64UrlDecode($key['n']);
        $exponent = $this->base64UrlDecode($key['e']);
        $rsaPublicKey = $this->derSequence(
            $this->derInteger("\x00".$modulus)
            .$this->derInteger($exponent),
        );
        $algorithm = hex2bin('300d06092a864886f70d0101010500');
        $subjectPublicKey = hex2bin('03').$this->derLength(\strlen($rsaPublicKey) + 1)."\x00".$rsaPublicKey;
        $spki = $this->derSequence($algorithm.$subjectPublicKey);
        $pem = "-----BEGIN PUBLIC KEY-----\n"
            .chunk_split(base64_encode($spki), 64, "\n")
            .'-----END PUBLIC KEY-----';
        $publicKey = openssl_pkey_get_public($pem);
        if (false === $publicKey) {
            throw new AuthenticationException('Invalid OIDC signing key.');
        }

        return $publicKey;
    }

    private function derInteger(string $value): string
    {
        return "\x02".$this->derLength(\strlen($value)).$value;
    }

    private function derSequence(string $value): string
    {
        return "\x30".$this->derLength(\strlen($value)).$value;
    }

    private function derLength(int $length): string
    {
        if ($length < 128) {
            return \chr($length);
        }
        $bytes = '';
        for ($remaining = $length; $remaining > 0; $remaining >>= 8) {
            $bytes = \chr($remaining & 0xFF).$bytes;
        }

        return \chr(0x80 | \strlen($bytes)).$bytes;
    }
}
