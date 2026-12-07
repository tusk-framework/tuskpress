<?php

declare(strict_types=1);

namespace TuskPress\Listeners;

use Psr\Log\LoggerInterface;
use Tusk\Contracts\Attributes\Service;
use Tusk\Events\Attributes\EventListener;
use TuskPress\Domain\Post\Event\PostSavedEvent;
use TuskPress\Domain\User\Event\UserRegisteredEvent;

#[Service]
class AuditLogger
{
    private ?LoggerInterface $logger = null;

    public function setLogger(LoggerInterface $logger): void
    {
        $this->logger = $logger;
    }

    #[EventListener]
    public function onPostSaved(PostSavedEvent $event): void
    {
        $this->writeAudit(sprintf(
            "Post Saved: ID %d, Title '%s'",
            $event->post->idValue ?? 0,
            $this->sanitize($event->post->title)
        ));
    }

    #[EventListener]
    public function onUserRegistered(UserRegisteredEvent $event): void
    {
        $this->writeAudit(sprintf(
            'User Registered: %s (Email: %s)',
            $this->sanitize($event->user->login),
            $this->sanitize($event->user->email)
        ));
    }

    private function writeAudit(string $message): void
    {
        if ($this->logger !== null) {
            $this->logger->info($message);
            return;
        }

        error_log('[tuskpress.audit] ' . $message);
    }

    private function sanitize(string $value): string
    {
        $cleaned = preg_replace('/[\r\n\x00-\x1F\x7F]+/', ' ', $value);
        return trim($cleaned ?? '');
    }
}
