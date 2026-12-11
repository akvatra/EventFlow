<?php

namespace App\Security;

use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;

final class OidcAuthenticator extends AbstractAuthenticator
{
    public function __construct(
        private readonly OidcTokenValidator $validator,
        private readonly UserRepository $users,
        private readonly EntityManagerInterface $entityManager,
        private readonly string $issuer,
        private readonly string $jwtPublicKeyPath,
    ) {
    }

    public function supports(Request $request): ?bool
    {
        $authorization = $request->headers->get('Authorization', '');

        return str_starts_with($authorization, 'Bearer ');
    }

    public function authenticate(Request $request): Passport
    {
        $token = substr((string) $request->headers->get('Authorization'), 7);
        $payload = $this->decodeLocalPayload($token);
        if (($payload['iss'] ?? null) === $this->issuer) {
            $payload = $this->validator->validate($token);
            $email = $payload['email'] ?? $payload['preferred_username'] ?? null;
        } else {
            $payload = $this->validateLocalJwt($token);
            $email = $payload['username'] ?? null;
        }

        if (!\is_string($email) || '' === $email) {
            throw new AuthenticationException('JWT token has no usable email.');
        }

        return new SelfValidatingPassport(new UserBadge($email, function () use ($email, $payload): User {
            $user = $this->users->findOneBy(['email' => $email]);
            if (!$user instanceof User) {
                $user = new User($email);
                $this->entityManager->persist($user);
            }
            $user->setRoles(
                isset($payload['iss']) && $payload['iss'] === $this->issuer
                    ? OidcTokenValidator::rolesFromPayload($payload)
                    : ($payload['roles'] ?? ['ROLE_USER']),
            );
            $this->entityManager->flush();

            return $user;
        }));
    }

    public function onAuthenticationSuccess(Request $request, $token, string $firewallName): ?Response
    {
        return null;
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): ?Response
    {
        $status = $exception instanceof OidcUnavailableException
            ? Response::HTTP_SERVICE_UNAVAILABLE
            : Response::HTTP_UNAUTHORIZED;
        $message = Response::HTTP_SERVICE_UNAVAILABLE === $status
            ? 'Le service d’authentification Keycloak est indisponible.'
            : 'Token OpenID Connect invalide: '.$exception->getMessage();

        return new JsonResponse(['error' => $message], $status);
    }

    private function decodeLocalPayload(string $token): array
    {
        $segments = explode('.', $token);
        if (3 !== \count($segments)) {
            throw new AuthenticationException('Invalid JWT token.');
        }
        $payload = json_decode($this->base64UrlDecode($segments[1]), true);
        if (!\is_array($payload)) {
            throw new AuthenticationException('Invalid JWT payload.');
        }

        return $payload;
    }

    private function validateLocalJwt(string $token): array
    {
        $segments = explode('.', $token);
        $header = json_decode($this->base64UrlDecode($segments[0]), true);
        if (($header['alg'] ?? null) !== 'RS256') {
            throw new AuthenticationException('Local JWT tokens must use RS256.');
        }
        $payload = $this->decodeLocalPayload($token);
        if (!isset($payload['exp']) || !\is_int($payload['exp']) || $payload['exp'] <= time()) {
            throw new AuthenticationException('Local JWT token expired.');
        }
        $publicKey = file_get_contents($this->jwtPublicKeyPath);
        if (false === $publicKey) {
            throw new AuthenticationException('Local JWT public key is unavailable.');
        }
        $signature = $this->base64UrlDecodeBinary($segments[2]);
        if (1 !== openssl_verify(
            $segments[0].'.'.$segments[1],
            $signature,
            $publicKey,
            OPENSSL_ALGO_SHA256,
        )) {
            throw new AuthenticationException('Invalid local JWT signature.');
        }

        return $payload;
    }

    private function base64UrlDecode(string $value): string
    {
        return base64_decode(
            strtr($value, '-_', '+/')
            .str_repeat('=', (4 - \strlen($value) % 4) % 4),
            true,
        ) ?: '';
    }

    private function base64UrlDecodeBinary(string $value): string
    {
        return $this->base64UrlDecode($value);
    }
}
