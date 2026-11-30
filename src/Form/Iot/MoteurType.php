<?php

namespace App\Form\Iot;

use App\Entity\Iot\Moteur;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TimeType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

class MoteurType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options)
    {
        $builder
            // l'identifiant vient du boitier (balise_no) : non modifiable une fois défini
            ->add('name', null, ['label' => 'Identifiant', 'disabled' => !empty($options['data']->name ?? null)])
            ->add('label', null, ['label' => 'Nom', 'required' => false, 'empty_data' => ''])
            ->add('description', TextareaType::class, ['required' => false, 'attr' => ['rows' => 2]])
            ->add('mode', ChoiceType::class, [
                'choices' => [
                    'Auto (température)' => Moteur::MODE_AUTO,
                    'Manuel' => Moteur::MODE_MANUEL,
                    'Timer' => Moteur::MODE_TIMER,
                ],
                'expanded' => true,
            ])
            ->add('manuel_on', CheckboxType::class, ['label' => 'Marche', 'required' => false])
            ->add('timer_start', TimeType::class, ['label' => 'Mise en route', 'widget' => 'single_text', 'required' => false])
            ->add('timer_end', TimeType::class, ['label' => 'Arrêt', 'widget' => 'single_text', 'required' => false])
            ->add('type_temperature', ChoiceType::class, [
                'label' => 'Référence',
                'choices' => [
                    'Sonde (balise)' => 'balise',
                    'Température fixe' => 'fixe',
                ],
            ])
            ->add('balise', null, ['label' => 'Sonde', 'required' => false])
            ->add('temperature_fixe', NumberType::class, ['label' => 'T° fixe', 'required' => false])
            ->add('ecart_temperature_hc', null, ['label' => 'Écart heures creuses'])
            ->add('ecart_temperature_hp', null, ['label' => 'Écart heures pleines'])
        ;
    }

    public function configureOptions(OptionsResolver $resolver)
    {
        $resolver->setDefaults([
            'data_class' => Moteur::class,
        ]);
    }
}
