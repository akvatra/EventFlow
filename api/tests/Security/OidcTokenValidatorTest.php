<?php

namespace App\Tests\Security;

use App\Security\OidcTokenValidator;
use PHPUnit\Framework\TestCase;

final class OidcTokenValidatorTest extends TestCase
{
    public function testKeycloakRolesAreConvertedToSymfonyRoles(): void
    {
        $roles = OidcTokenValidator::rolesFromPayload([
            'realm_access' => [
                'roles' => ['ROLE_USER', 'ROLE_SCANNER', 'default-roles-eventflow'],
            ],
        ]);

        self::assertSame(['ROLE_USER', 'ROLE_SCANNER'], $roles);
    }

    public function testKeycloakAdminRoleIsPreserved(): void
    {
        $roles = OidcTokenValidator::rolesFromPayload([
            'realm_access' => [
                'roles' => ['ROLE_ADMIN', 'ROLE_USER'],
            ],
        ]);

        self::assertContains('ROLE_ADMIN', $roles);
    }
}
