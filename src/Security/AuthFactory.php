<?php

declare(strict_types=1);

namespace TuskPress\Security;

use Tusk\Security\Authentication\AuthManager;
use Tusk\Security\Contract\GuardInterface;

class AuthFactory
{
    public function createGuard(SessionGuard $sessionGuard): GuardInterface
    {
        return $sessionGuard;
    }

    public function createAuthManager(SessionGuard $sessionGuard): AuthManager
    {
        $manager = new AuthManager();
        $manager->addGuard('session', $sessionGuard, true);
        return $manager;
    }
}
