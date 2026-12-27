<?php

namespace App\EventSubscriber;

use App\Repository\UserRepository;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Uid\Uuid;

final class AdminSessionGuard implements EventSubscriberInterface
{
    private const EXCLUDED_PATHS = ['/admin/login', '/admin/callback', '/admin/logout'];

    public function __construct(
        private readonly RouterInterface $router,
        private readonly UserRepository $userRepository,
        private readonly string $appEnv = 'prod',
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['onRequest', 8]];
    }

    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $path = $event->getRequest()->getPathInfo();

        if (!str_starts_with($path, '/admin/')) {
            return;
        }

        if ('/admin/debug-token' === $path && !in_array($this->appEnv, ['dev', 'test'], true)) {
            throw new NotFoundHttpException();
        }

        if (in_array($path, self::EXCLUDED_PATHS, true)) {
            return;
        }

        $session = $event->getRequest()->getSession();
        $adminUserId = $session->get('admin_user_id');

        if (is_string($adminUserId) && Uuid::isValid($adminUserId)) {
            $user = $this->userRepository->find($adminUserId);
            if (null !== $user && $user->isAdmin()) {
                return;
            }
            $session->remove('admin_user_id');
            $session->remove('admin_access_token');
        }

        $event->setResponse(new RedirectResponse($this->router->generate('admin_login')));
    }
}
