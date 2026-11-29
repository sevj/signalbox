<?php

declare(strict_types=1);

namespace Signalbox\Dashboard;

use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * @internal
 */
final readonly class Access
{
    public const string VIEW = 'SIGNALBOX_VIEW';
    public const string OPERATE = 'SIGNALBOX_OPERATE';

    public function __construct(
        private ?AuthorizationCheckerInterface $checker = null,
        private ?TokenStorageInterface $tokens = null,
    ) {
    }

    public function operator(): string
    {
        return $this->tokens?->getToken()?->getUserIdentifier() ?: 'web';
    }

    public function can(string $permission): bool
    {
        return null === $this->checker || $this->checker->isGranted($permission);
    }

    public function require(string $permission): void
    {
        if (!$this->can($permission)) {
            throw new AccessDeniedHttpException(\sprintf('Missing the %s permission.', $permission));
        }
    }
}
