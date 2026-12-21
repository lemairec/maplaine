<?php

namespace App\Form\Iot;

use App\Entity\Iot\SonnetteListener;
use App\Entity\Iot\SonnetteSetter;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

class SonnetteListenerType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options)
    {
        $builder
            ->add('name')
            ->add('label')
            ->add('setter', EntityType::class, [
                'class' => SonnetteSetter::class,
                'choices' => $options['setters'],
                'required' => false,
                'placeholder' => '-',
            ])
        ;
    }

    public function configureOptions(OptionsResolver $resolver)
    {
        $resolver->setDefaults([
            'data_class' => SonnetteListener::class,
            'setters' => [],
        ]);
    }
}
