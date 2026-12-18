<?php

namespace App\Form;

use App\Entity\PropertyAssociation;
use App\Entity\User;
use App\Form\DataTransformer\PropertyToNumberTransformer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

class ParentPropertyAssociationForm extends AbstractType
{
    private $transformer;

    private $tokenStorage;

    private $em;

    public function __construct(PropertyToNumberTransformer $transformer, TokenStorageInterface $tokenStorage, EntityManagerInterface $em)
    {
        $this->transformer = $transformer;
        $this->tokenStorage = $tokenStorage;
        $this->em = $em;
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $userID = $this->tokenStorage->getToken()->getUser()->getId();
        $user = $this->em->getRepository(User::class)->find($userID);

        if (!$user) {
            throw new \LogicException('The ParentPropertyAssociationForm cannot be used without an authenticated user!');
        }

        $choices = [];
        foreach ($options['propertiesVersion'] as $pv) {
            if ($pv['standardLabel'] != $pv['identifierInNamespace']) {
                $choices[$pv['rootNamespacePrefix'].':'.$pv['identifierInNamespace'].' '.$pv['standardLabel']] = $pv['id'];
            } else {
                $choices[$pv['rootNamespacePrefix'].':'.$pv['standardLabel']] = $pv['id'];
            }
        }

        $builder
            ->add('parentPropertyVersion', ChoiceType::class, [
                'mapped' => false,
                'placeholder' => '',
                'choices' => $choices,
                'label' => 'Parent property',
            ])
            ->add('parentProperty', HiddenType::class)
            ->add('childProperty', HiddenType::class)
            ->add('textProperties', CollectionType::class, [
                'entry_type' => TextPropertyType::class,
                'entry_options' => ['label' => false],
                'error_bubbling' => false,
                'allow_add' => true,
                'by_reference' => false,
            ]);

        $builder->get('parentProperty')
            ->addModelTransformer($this->transformer);

        $builder->get('childProperty')
            ->addModelTransformer($this->transformer);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => PropertyAssociation::class,
            'allow_extra_fields' => true,
            'propertiesVersion' => null,
        ]);
    }
}
