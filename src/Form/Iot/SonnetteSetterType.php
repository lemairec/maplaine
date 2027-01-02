<?php

namespace App\Form\Iot;

use App\Entity\Iot\SonnetteSetter;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

class SonnetteSetterType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options)
    {
        $builder
            ->add('name')
            ->add('label', null, ['empty_data' => ''])
            ->add('description')
            ->add('filter_on', CheckboxType::class, ['label' => 'Filtre actif', 'required' => false])
            ->add('filter_ms', IntegerType::class, [
                'label' => 'Durée mini (ms)',
                'attr' => ['min' => 100, 'max' => 10000],
            ])
        ;
    }

    public function configureOptions(OptionsResolver $resolver)
    {
        $resolver->setDefaults([
            'data_class' => SonnetteSetter::class,
        ]);
    }
}
