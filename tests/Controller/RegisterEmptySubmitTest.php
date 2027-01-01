<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Boş kayıt formu gönderildiğinde 500 yerine alan hatalarıyla aynı sayfa döner (her kayıt türü).
 */
final class RegisterEmptySubmitTest extends WebTestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function flows(): iterable
    {
        yield 'ogrenci' => ['ogrenci'];
        yield 'veli' => ['veli'];
        yield 'ogretmen' => ['ogretmen'];
        yield 'kurum' => ['kurum'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('flows')]
    public function testEmptySubmitShowsFieldErrorsInsteadOfServerError(string $flow): void
    {
        $client = static::createClient();
        $client->catchExceptions(false);
        $crawler = $client->request('GET', '/kayit/'.$flow);
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[name="registration_form"]')->form();
        $values = [];
        foreach ($form->all() as $name => $field) {
            if (str_ends_with($name, '[_token]')) {
                continue;
            }
            if ($field instanceof \Symfony\Component\DomCrawler\Field\ChoiceFormField && 'checkbox' === $field->getType()) {
                $field->untick();
                continue;
            }
            if ($field instanceof \Symfony\Component\DomCrawler\Field\InputFormField || $field instanceof \Symfony\Component\DomCrawler\Field\TextareaFormField) {
                $values[$name] = '';
            }
        }
        $client->submit($form, $values);
        $status = $client->getResponse()->getStatusCode();
        self::assertLessThan(500, $status, 'Boş kayıt formu sunucu hatası vermemeli.');
        self::assertSelectorExists('form[name="registration_form"]');
        self::assertSelectorTextContains('body', 'Ad zorunludur.');
        self::assertSelectorTextContains('body', 'E-posta zorunludur.');
    }

    public function testEmptyForgotPasswordSubmitDoesNotCrash(): void
    {
        $client = static::createClient();
        $client->catchExceptions(false);
        $crawler = $client->request('GET', '/sifremi-unuttum');
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[method="post"]')->first()->form();
        $values = [];
        foreach ($form->all() as $name => $field) {
            if (!str_ends_with($name, '[_token]') && $field instanceof \Symfony\Component\DomCrawler\Field\InputFormField) {
                $values[$name] = '';
            }
        }
        $client->submit($form, $values);
        self::assertLessThan(500, $client->getResponse()->getStatusCode(), 'Boş parola sıfırlama formu sunucu hatası vermemeli.');
    }
}
