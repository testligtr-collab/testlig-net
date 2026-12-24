<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\User;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mime\Address;

/**
 * Institution-managed student accounts have a placeholder mailbox on a reserved
 * .invalid domain (Görev 82). Those recipients are removed before sending; a message
 * left without recipients is rejected instead of reaching the transport.
 */
final class ManagedAccountMailGuardSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [MessageEvent::class => ['onMessage', 255]];
    }

    public function onMessage(MessageEvent $event): void
    {
        $envelope = $event->getEnvelope();
        $recipients = array_values(array_filter(
            $envelope->getRecipients(),
            static fn (Address $address): bool => !User::isManagedPlaceholderEmail($address->getAddress()),
        ));

        if (\count($recipients) === \count($envelope->getRecipients())) {
            return;
        }

        if ([] === $recipients) {
            $event->reject();

            return;
        }

        $event->setEnvelope(new Envelope($envelope->getSender(), $recipients));
    }
}
