<?php

declare(strict_types=1);

namespace App\Form;

use App\Dto\CatalogUnitRequest;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * @extends AbstractType<CatalogUnitRequest>
 */
final class CatalogUnitFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('name', TextType::class, [
                'empty_data' => '',
                'label' => 'Ünite adı',
                'attr' => ['maxlength' => 160],
            ])
            ->add('description', TextareaType::class, [
                'label' => 'Açıklama',
                'required' => false,
                'attr' => ['rows' => 3, 'maxlength' => 2000],
            ])
            ->add('position', IntegerType::class, [
                'label' => 'Sıra',
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => CatalogUnitRequest::class,
            'csrf_protection' => true,
            'csrf_token_id' => 'catalog_unit',
        ]);
    }

    public function getBlockPrefix(): string
    {
        return 'catalog_unit';
    }
}
