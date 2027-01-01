<?php

declare(strict_types=1);

namespace App\Form;

use App\Dto\ChangePasswordRequest;
use App\Security\PasswordPolicy;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\RepeatedType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * @extends AbstractType<ChangePasswordRequest>
 */
final class ChangePasswordFormType extends AbstractType
{
    public function __construct(
        #[Autowire('%kernel.environment%')]
        private readonly string $environment,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $passwordConstraints = [];
        if ('test' !== $this->environment) {
            $passwordConstraints[] = PasswordPolicy::notCompromisedConstraint();
        }

        $builder
            ->add('currentPassword', PasswordType::class, [
                'empty_data' => '',
                'label' => 'Mevcut parola',
                'attr' => ['autocomplete' => 'current-password'],
                'trim' => false,
            ])
            ->add('newPassword', RepeatedType::class, [
                'type' => PasswordType::class,
                'invalid_message' => 'Parola alanları eşleşmiyor.',
                'first_options' => [
                    'label' => 'Yeni parola',
                    'attr' => ['autocomplete' => 'new-password'],
                    'help' => PasswordPolicy::HELP_TEXT,
                    'constraints' => $passwordConstraints,
                    'trim' => false,
                ],
                'second_options' => [
                    'label' => 'Yeni parola tekrarı',
                    'attr' => ['autocomplete' => 'new-password'],
                    'trim' => false,
                ],
            ]);

        // RepeatedType iki alan boşken null döndürür; DTO alanı string olduğu için '' yapılır (yoksa 500).
        $builder->get('newPassword')->addModelTransformer(new CallbackTransformer(
            static fn (?string $value): string => $value ?? '',
            static fn (?string $value): string => $value ?? '',
        ));
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => ChangePasswordRequest::class,
            'csrf_protection' => true,
            'csrf_token_id' => 'change_password',
            'allow_extra_fields' => false,
        ]);
    }
}
