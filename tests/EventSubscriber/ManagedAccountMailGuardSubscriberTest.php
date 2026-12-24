<?php

declare(strict_types=1);

namespace App\Tests\EventSubscriber;

use App\EventSubscriber\ManagedAccountMailGuardSubscriber;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

final class ManagedAccountMailGuardSubscriberTest extends TestCase
{
    public function testMessageOnlyToPlaceholderIsRejected(): void
    {
        $event = $this->event(['ali.101@ogrenci.testlig.invalid']);
        (new ManagedAccountMailGuardSubscriber())->onMessage($event);

        self::assertTrue($event->isRejected());
    }

    public function testPlaceholderRecipientIsRemovedFromMixedMessage(): void
    {
        $event = $this->event(['ali.101@ogrenci.testlig.invalid', 'veli@example.com']);
        (new ManagedAccountMailGuardSubscriber())->onMessage($event);

        self::assertFalse($event->isRejected());
        $recipients = array_map(static fn (Address $a): string => $a->getAddress(), $event->getEnvelope()->getRecipients());
        self::assertSame(['veli@example.com'], $recipients);
    }

    public function testNormalMessageIsUntouched(): void
    {
        $event = $this->event(['veli@example.com']);
        (new ManagedAccountMailGuardSubscriber())->onMessage($event);

        self::assertFalse($event->isRejected());
        self::assertCount(1, $event->getEnvelope()->getRecipients());
    }

    /**
     * @param list<string> $to
     */
    private function event(array $to): MessageEvent
    {
        $email = (new Email())->from('noreply@testlig.net')->to(...$to)->text('x');
        $envelope = new Envelope(new Address('noreply@testlig.net'), array_map(static fn (string $a): Address => new Address($a), $to));

        return new MessageEvent($email, $envelope, 'null://');
    }
}
