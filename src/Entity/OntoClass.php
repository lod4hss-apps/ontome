<?php

/**
 * Created by PhpStorm.
 * User: Djamel
 * Date: 09/06/2017
 * Time: 16:29.
 */

namespace App\Entity;

use App\Utils\StringUtils;
use DateTimeImmutable;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Doctrine\Common\Collections\Order;

/**
 * Class OntoClass.
 */
#[ORM\Table(schema: 'che', name: 'class')]
#[ORM\Index(name: 'class_identifier_in_namespace_idx', columns: ['identifier_in_namespace'])]
#[ORM\Entity]
class OntoClass
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(name: 'pk_class')]
    private int $id;

    #[Assert\Regex(pattern: '/^[a-zA-Z0-9_.]+$/', message: 'This identifier should be alphanumeric without space. Underscores and dots are allowed.')]
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $identifierInNamespace = null;

    #[Assert\NotBlank(message: 'The identifier in URI field cannot be empty')]
    #[ORM\Column(type: 'text', name: 'identifier_in_uri')]
    private ?string $identifierInURI = null;

    // A non-persisted field that's used to know if the $identifierInNamespace field is manually set by the user
    // or automatically set by a trigger in the database
    private bool $isManualIdentifier = false;

    #[ORM\OneToMany(targetEntity: OntoClassVersion::class, mappedBy: 'class', cascade: ['persist'])]
    #[ORM\OrderBy(['creationTime' => \SortDirection::Descending])]
    private Collection $classVersions;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $importerXmlField = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $importerTextField = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $notes = null;

    #[Assert\NotBlank]
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'creator', referencedColumnName: 'pk_user', nullable: false)]
    private User $creator;

    #[Assert\NotBlank]
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'modifier', referencedColumnName: 'pk_user', nullable: false)]
    private User $modifier;

    #[ORM\Column(options: ['default' => 'CURRENT_TIMESTAMP'])]
    private DateTimeImmutable $creationTime;

    #[ORM\Column]
    private DateTimeImmutable $modificationTime;

    #[ORM\OneToMany(targetEntity: ClassAssociation::class, mappedBy: 'childClass')]
    private Collection $childClassAssociations;

    #[ORM\OneToMany(targetEntity: ClassAssociation::class, mappedBy: 'parentClass')]
    private Collection $parentClassAssociations;

    #[ORM\OneToMany(targetEntity: EntityAssociation::class, mappedBy: 'sourceClass')]
    private Collection $sourceEntityAssociations;

    #[ORM\OneToMany(targetEntity: EntityAssociation::class, mappedBy: 'targetClass')]
    private Collection $targetEntityAssociations;

    #[Assert\Valid]
    #[Assert\NotNull]
    #[ORM\OneToMany(targetEntity: Label::class, mappedBy: 'class', cascade: ['persist'])]
    #[ORM\OrderBy(['languageIsoCode' => \SortDirection::Ascending])]
    private Collection $labels;

    #[Assert\Valid]
    #[Assert\NotNull]
    #[ORM\OneToMany(targetEntity: TextProperty::class, mappedBy: 'class', cascade: ['persist'])]
    #[ORM\OrderBy(['languageIsoCode' => \SortDirection::Ascending, 'creationTime' => \SortDirection::Descending])]
    private Collection $textProperties;

    #[ORM\OneToMany(targetEntity: Comment::class, mappedBy: 'class')]
    #[ORM\OrderBy(['creationTime' => \SortDirection::Descending])]
    private Collection $comments;

    #[Assert\Valid]
    #[ORM\OneToMany(targetEntity: ProfileAssociation::class, mappedBy: 'class', cascade: ['persist'])]
    #[ORM\OrderBy(['systemType' => \SortDirection::Ascending])]
    private Collection $profileAssociations;

    #[ORM\Column(options: ['default' => false])]
    private bool $isRecursive;

    #[ORM\OneToMany(targetEntity: PropertyVersion::class, mappedBy: 'domain')]
    private Collection $propertiesAsDomain;

    #[ORM\OneToMany(targetEntity: PropertyVersion::class, mappedBy: 'range')]
    private Collection $propertiesAsRange;

    public function __construct()
    {
        $this->classVersions = new ArrayCollection();
        $this->labels = new ArrayCollection();
        $this->textProperties = new ArrayCollection();
        $this->parentClassAssociations = new ArrayCollection();
        $this->childClassAssociations = new ArrayCollection();
        $this->comments = new ArrayCollection();
        $this->sourceEntityAssociations = new ArrayCollection();
        $this->targetEntityAssociations = new ArrayCollection();
        $this->profileAssociations = new ArrayCollection();
        $this->propertiesAsDomain = new ArrayCollection();
        $this->propertiesAsRange = new ArrayCollection();
    }

    #[Assert\Callback]
    public function validate(ExecutionContextInterface $context, $payload)
    {
        // check if the identifier is set when needed
        if ($this->isManualIdentifier && empty($this->identifierInNamespace)) {
            $context->buildViolation('The identifier cannot be null.')
                ->atPath('identifierInNamespace')
                ->addViolation();
        } elseif ($this->isManualIdentifier) {
            // Retrouver l'ensemble d'espaces de noms concernés pour l'identifiant.
            // Il ne faut donc PAS utiliser $this->getNamespaces qui ne retrouve que les namespaces de CETTE classe
            // (d'autres namespaces du même root mais qui n'ont pas cette classe, peuvent donc échapper)
            // il faut donc simplement récupérer le root et boucler dessus
            $rootNamespace = $this->getClassVersionForDisplay()->getNamespaceForVersion()->getTopLevelNamespace();
            $uniqueIdentifiant = true;
            foreach ($rootNamespace->getChildVersions() as $namespace) {
                foreach ($namespace->getClasses() as $class) {
                    if ($class->identifierInNamespace == $this->identifierInNamespace and $class != $this) {
                        $uniqueIdentifiant = false;
                        break;
                    }
                }
                // Il faut aussi boucler sur les identifiants des propriétés
                foreach ($namespace->getProperties() as $property) {
                    if ($property->getIdentifierInNamespace() == $this->identifierInNamespace) {
                        $uniqueIdentifiant = false;
                        break;
                    }
                }
            }
            if (!$uniqueIdentifiant) {
                $context->buildViolation('The identifier must be unique within the same namespace. Please enter a different one.')
                    ->atPath('identifierInNamespace')
                    ->addViolation();
            }
        }
    }

    public function getId()
    {
        return $this->id;
    }

    public function getIdentifierInNamespace()
    {
        return $this->identifierInNamespace;
    }

    public function getIdentifierInURI()
    {
        return $this->identifierInURI;
    }

    /**
     * @return bool
     */
    public function isManualIdentifier()
    {
        return $this->isManualIdentifier;
    }

    /**
     * @return ArrayCollection|OntoClassVersion[]
     */
    public function getClassVersions()
    {
        return $this->classVersions;
    }

    public function getImporterXmlField()
    {
        return $this->importerXmlField;
    }

    public function getImporterTextField()
    {
        return $this->importerTextField;
    }

    public function getNotes()
    {
        return $this->notes;
    }

    public function getCreator()
    {
        return $this->creator;
    }

    public function getModifier()
    {
        return $this->modifier;
    }

    public function getCreationTime()
    {
        return $this->creationTime;
    }

    public function getModificationTime()
    {
        return $this->modificationTime;
    }

    /**
     * @return ArrayCollection|OntoNamespace[]
     */
    public function getNamespaces()
    {
        $namespaces = [];
        foreach ($this->classVersions as $classVersion) {
            $namespaces[] = $classVersion->getNamespaceForVersion();
        }
        return $namespaces;
    }

    /**
     * @return ArrayCollection|Label[]
     */
    public function getLabels()
    {
        return $this->labels;
    }

    /**
     * @return ArrayCollection|TextProperty[]
     */
    public function getTextProperties()
    {
        return $this->textProperties;
    }

    /**
     * @return ArrayCollection|Profile[]
     */
    public function getProfiles()
    {
        $profiles = [];
        foreach ($this->profileAssociations as $profileAssociation) {
            $profiles[] = $profileAssociation->getProfile();
        }
        return $profiles;
    }

    /**
     * @return ArrayCollection|Comment[]
     */
    public function getComments()
    {
        return $this->comments;
    }

    /**
     * @return OntoNamespace
     */
    public function getTopLevelNamespace()
    {
        /* On n'a besoin que d'un seul namespace, donc on pioche le 1er */
        return $this->getNamespaces()[0]->getTopLevelNamespace();
    }

    /**
     * @return ArrayCollection|ClassAssociation[]
     */
    public function getParentClassAssociations()
    {
        return $this->parentClassAssociations;
    }

    /**
     * @return ArrayCollection|ClassAssociation[]
     */
    public function getChildClassAssociations()
    {
        return $this->childClassAssociations;
    }

    /**
     * @return ArrayCollection|ProfileAssociation[]
     */
    public function getProfileAssociations()
    {
        return $this->profileAssociations;
    }

    /**
     * @return string a human readable identification of the object
     */
    public function getObjectIdentification()
    {
        return $this->identifierInNamespace;
    }

    public function setIdentifierInNamespace($identifierInNamespace)
    {
        $this->identifierInNamespace = $identifierInNamespace;
    }

    public function setIdentifierInURI($identifierInURI)
    {
        $this->identifierInURI = $identifierInURI;
    }

    /**
     * @param bool $isManualIdentifier
     */
    public function setIsManualIdentifier($isManualIdentifier)
    {
        $this->isManualIdentifier = $isManualIdentifier;
    }

    public function setLabels($labels)
    {
        $this->labels = $labels;
    }

    public function setTextProperties($textProperties)
    {
        $this->textProperties = $textProperties;
    }

    public function setCreator($creator)
    {
        $this->creator = $creator;
    }

    public function setModifier($modifier)
    {
        $this->modifier = $modifier;
    }

    public function setCreationTime($creationTime)
    {
        $this->creationTime = $creationTime;
    }

    public function setModificationTime($modificationTime)
    {
        $this->modificationTime = $modificationTime;
    }

    public function addClassVersion(OntoClassVersion $classVersion)
    {
        if ($this->classVersions->contains($classVersion)) {
            return;
        }
        $this->classVersions[] = $classVersion;
        // needed to update the owning side of the relationship!
        $classVersion->setClass($this);
    }

    public function addTextProperty(TextProperty $textProperty)
    {
        if ($this->textProperties->contains($textProperty)) {
            return;
        }
        $this->textProperties[] = $textProperty;
        // needed to update the owning side of the relationship!
        $textProperty->setClass($this);
    }

    public function addLabel(Label $label)
    {
        if ($this->labels->contains($label)) {
            return;
        }
        $this->labels[] = $label;
        // needed to update the owning side of the relationship!
        $label->setClass($this);
    }

    public function addProfileAssociation(ProfileAssociation $profileAssociation)
    {
        if ($this->profileAssociations->contains($profileAssociation)) {
            return;
        }
        $this->profileAssociations[] = $profileAssociation;
        // needed to update the owning side of the relationship!
        $profileAssociation->setClass($this);
    }

    public function getSourceEntityAssociations()
    {
        return $this->sourceEntityAssociations;
    }

    public function setSourceEntityAssociations($sourceEntityAssociations)
    {
        $this->sourceEntityAssociations = $sourceEntityAssociations;
    }

    public function getTargetEntityAssociations()
    {
        return $this->targetEntityAssociations;
    }

    public function setTargetEntityAssociations($targetEntityAssociations)
    {
        $this->targetEntityAssociations = $targetEntityAssociations;
    }

    /**
     * @return ArrayCollection|ClassAssociation[]
     */
    public function getEntityAssociations()
    {
        $entityAssociations = new ArrayCollection();
        foreach ($this->sourceEntityAssociations as $entityAssociation) {
            $entityAssociations->add($entityAssociation);
        }
        foreach ($this->targetEntityAssociations as $entityAssociation) {
            $entityAssociations->add($entityAssociation);
        }

        return $entityAssociations;
    }

    /**
     * @return OntoClassVersion the classVersion to be displayed
     */
    public function getClassVersionForDisplay(?OntoNamespace $namespace = null)
    {
        $cvCollection = $this->getClassVersions();

        if (!is_null($namespace)) {
            $cvCollection = $this->getClassVersions()->filter(fn (OntoClassVersion $classVersion) => $classVersion->getNamespaceForVersion() === $namespace);
        } else {
            if ($cvCollection->count() > 1) {
                $cvCollection = $this->getClassVersions()->filter(fn (OntoClassVersion $classVersion) => $classVersion->getNamespaceForVersion()->getIsOngoing());
            }
        }

        // La classe a été trouvée
        if ($cvCollection->count() == 1) {
            return $cvCollection->first();
        }

        // Avec le filtre IsOngoing ci dessus, si un NS root n'en possède pas, cvCollection est maintenant vide, il faut donc le réinitialiser
        $cvCollection = $this->getClassVersions();
        // filtrer que les NS qui ont bien published_at rempli
        $cvCollection = $cvCollection->filter(
            fn (OntoClassVersion $classVersion) =>
            !is_null($classVersion->getNamespaceForVersion()->getPublishedAt())
            );

       $items = $cvCollection->toArray();

        uasort($items, fn ($a, $b) =>
            $b->getNamespaceForVersion()->getPublishedAt()
                <=> $a->getNamespaceForVersion()->getPublishedAt()
        );

        $collection = new ArrayCollection($items);

        return $collection->first();
    }

    /**
     * @return ArrayCollection|mixed Retourne un arbre hierarchique de classes descendantes dans un NS donné
     */
    public function getHierarchicalTreeClasses($namespace, ?ArrayCollection $tree = null, $depth = 1)
    {
        $tree ??= new ArrayCollection();
        $nsRef = $namespace->getAllReferencedNamespaces();
        $nsRef->add($namespace);
        if ($this->getParentClassAssociations()->filter(fn ($v) => $namespace == $v->getNamespaceForVersion())->isEmpty()) {
            return $tree;
        }

        foreach ($this->getParentClassAssociations()->filter(fn ($v) => $namespace == $v->getNamespaceForVersion()) as $parentClassAssociation) {
            $tree->add([$parentClassAssociation->getChildClass(), $depth, $parentClassAssociation->getChildClassNamespace()]);
            $tree = $parentClassAssociation->getChildClass()->getHierarchicalTreeClasses($namespace, $tree, $depth + 1);
        }

        return $tree;
    }

    public function getIsRecursive()
    {
        return $this->isRecursive;
    }

    public function setIsRecursive($isRecursive)
    {
        $this->isRecursive = $isRecursive;
    }

    public function updateIdentifierInUri()
    {
        $uriParameter = $this->getTopLevelNamespace()->getUriParameter();
        switch ($uriParameter) {
            case 0: // Entity identifier
                $this->setIdentifierInURI($this->getIdentifierInNamespace());
                break;
            case 1: // Entity identifier + label
                $label = $this->getClassVersionForDisplay()->getStandardLabel(); // classVersionForDisplay renverra l'ongoing par défaut sans paramètres
                // Remplacer les espaces par des underscores
                $label = StringUtils::deleteAccents($label);
                $label = str_replace(['"', "'"], '', $label);
                $newIdentifierInUri = str_replace(' ', '_', $this->getIdentifierInNamespace().' '.$label);
                $this->setIdentifierInURI($newIdentifierInUri);
                break;
            case 2: // Camel Case
                $label = $this->getClassVersionForDisplay()->getStandardLabel();
                $label = StringUtils::deleteAccents($label);
                $label = str_replace(['"', "'"], '', $label);
                $words = preg_split('/[^a-zA-Z0-9]+/', $label);
                $camelCaseString = implode('', array_map('ucfirst', $words));
                $newIdentifierInUri = lcfirst($camelCaseString);
                $this->setIdentifierInURI($newIdentifierInUri);
                break;
        }
    }
}
