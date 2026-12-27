<?php

namespace App\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Rejects NUL bytes ("\0") anywhere in query parameters before controllers or
 * PostgreSQL queries see them (PostgreSQL rejects 0x00 in UTF-8 strings with
 * SQLSTATE 22021, which would otherwise surface as a 500).
 */
final readonly class NullByteRequestSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['onRequest', 64]];
    }

    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        if ($this->containsNullByte($event->getRequest()->query->all())) {
            throw new BadRequestHttpException('Invalid query parameter: null bytes are not allowed.');
        }
    }

    /**
     * @param array<int|string, mixed> $values
     */
    private function containsNullByte(array $values): bool
    {
        foreach ($values as $key => $value) {
            if (is_string($key) && str_contains($key, "\0")) {
                return true;
            }

            if (is_string($value) && str_contains($value, "\0")) {
                return true;
            }

            if (is_array($value) && $this->containsNullByte($value)) {
                return true;
            }
        }

        return false;
    }
}
