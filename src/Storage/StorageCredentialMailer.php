<?php

declare(strict_types=1);

namespace App\Storage;

use App\Entity\User;
use App\Repository\UserRepository;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;

/**
 * Notifies active SuperAdmins that storage connection details changed.
 * Mail failure does not undo the saved change. The secret is never included.
 */
final class StorageCredentialMailer
{
    public function __construct(
        private readonly MailerInterface $mailer,
        private readonly UserRepository $users,
        private readonly LoggerInterface $logger,
        #[Autowire('%env(MAILER_FROM_EMAIL)%')]
        private readonly string $fromEmail,
        #[Autowire('%env(MAILER_FROM_NAME)%')]
        private readonly string $fromName,
    ) {
    }

    public function notify(User $actor, string $provider, string $action, \DateTimeImmutable $at): void
    {
        $when = $at->setTimezone(new \DateTimeZone('Europe/Istanbul'))->format('d.m.Y H:i');
        $who = trim($actor->getFirstName().' '.$actor->getLastName());
        foreach ($this->users->findActiveVerifiedSuperAdmins() as $recipient) {
            try {
                $this->mailer->send(
                    (new TemplatedEmail())
                        ->from(new Address($this->fromEmail, $this->fromName))
                        ->to(new Address($recipient->getEmail()))
                        ->subject('turnstile' === $provider ? 'Robot doğrulaması anahtarları değiştirildi' : 'Depolama bağlantı bilgileri değiştirildi')
                        ->textTemplate('turnstile' === $provider ? 'email/turnstile_credentials_changed.txt.twig' : 'email/storage_credentials_changed.txt.twig')
                        ->context([
                            'who' => $who,
                            'when' => $when,
                            'provider' => $provider,
                            'action' => $action,
                        ]),
                );
            } catch (\Throwable) {
                $this->logger->warning('Storage credential change mail could not be sent.', [
                    'provider' => $provider,
                    'action' => $action,
                ]);
            }
        }
    }
}
