<?php

namespace App\Security;

use Symfony\Component\Security\Core\Exception\AuthenticationException;

final class OidcUnavailableException extends AuthenticationException
{
    public function getMessageKey(): string
    {
        return 'The OIDC provider is unavailable.';
    }
}
