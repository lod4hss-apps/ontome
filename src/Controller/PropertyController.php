<?php

/**
 * Created by PhpStorm.
 * User: Djamel
 * Date: 12/06/2017
 * Time: 17:11.
 */

namespace App\Controller;

use App\Entity\Label;
use App\Entity\OntoClass;
use App\Entity\OntoNamespace;
use App\Entity\Property;
use App\Entity\PropertyVersion;
use App\Entity\SystemType;
use App\Entity\TextProperty;
use App\Form\IngoingPropertyQuickAddForm;
use App\Form\OutgoingPropertyQuickAddForm;
use App\Form\PropertyEditForm;
use App\Form\PropertyEditIdentifierForm;
use App\Form\PropertyEditUriIdentifierForm;
use App\Repository\ClassRepository;
use App\Repository\ClassVersionRepository;
use App\Repository\NamespaceRepository;
use App\Repository\PropertyRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;

class PropertyController extends AbstractController
{
    #[Route(path: '/property')]
    public function listAction(NamespaceRepository $namespaceRepository, PropertyRepository $propertyRepository): Response
    {
        return $this->render('property/list.html.twig');
    }

    #[Route('/property/datatable', name: 'property_datatable', methods: ['GET'])]
    public function datatableAction(
        Request $request,
        NamespaceRepository $namespaceRepository,
        PropertyRepository $propertyRepository
    ): JsonResponse {
        // FILTRAGE : Récupérer les namespaces
        if (is_null($this->getUser()) || $this->getUser()->getCurrentActiveProject()->getId() == 21) {
            $namespacesId = $namespaceRepository->findPublicProjectNamespacesId();
        } else {
            $namespacesId = $namespaceRepository->findNamespacesIdByUser($this->getUser());
        }

        // Compléter avec les références parents (directs/indirects)
        $refsNsId = [];
        foreach ($namespaceRepository->findBy(['id' => $namespacesId]) as $ns) {
            foreach ($ns->getAllReferencedNamespaces() as $refNs) {
                if (!in_array($refNs->getId(), $refsNsId)) {
                    $refsNsId[] = $refNs->getId();
                }
            }
        }
        $namespacesId = array_merge($namespacesId, $refsNsId);

        // Namespaces root déjà utilisés
        $rootNamespacesId = [];
        foreach ($namespaceRepository->findBy(['id' => $namespacesId]) as $namespace) {
            $rootNamespacesId[] = $namespace->getTopLevelNamespace()->getId();
        }

        // Ajouter la bonne version (dernière publiée, sinon ongoing) des autres roots
        $allNamespacesId = $namespacesId;
        foreach ($namespaceRepository->findBy(['isTopLevelNamespace' => true]) as $rootNamespace) {
            if (in_array($rootNamespace->getId(), $rootNamespacesId)) {
                continue;
            }
            $defaultNamespace = null;
            foreach ($rootNamespace->getChildVersions() as $childVersion) {
                if ($childVersion->getIsOngoing() && !$rootNamespace->getHasPublication()) {
                    $defaultNamespace = $childVersion;
                } elseif (
                    is_null($defaultNamespace)
                    || (!is_null($defaultNamespace->getPublishedAt())
                        && !is_null($childVersion->getPublishedAt())
                        && $defaultNamespace->getPublishedAt() < $childVersion->getPublishedAt())
                ) {
                    $defaultNamespace = $childVersion;
                }
            }
            if (!is_null($defaultNamespace)) {
                $allNamespacesId[] = $defaultNamespace->getId();
            }
        }

        $draw    = (int) $request->query->get('draw', 1);
        $start   = max(0, (int) $request->query->get('start', 0));
        $length  = min(max((int) $request->query->get('length', 50), 10), 200);
        $showAll = $request->query->get('showAll', '0') === '1';

        $searchBag = $request->query->all('search');
        $search = is_array($searchBag) ? trim((string) ($searchBag['value'] ?? '')) : '';

        // Le bouton "Show all namespaces" devient un choix de namespaces côté serveur
        $baseNamespacesId = $showAll ? $allNamespacesId : $namespacesId;

        $total    = $propertyRepository->countPropertiesByNamespacesId($allNamespacesId, $search);
        $filtered = $propertyRepository->countPropertiesByNamespacesId($baseNamespacesId, $search);

        $qb = $propertyRepository->findPropertiesByNamespacesIdQueryBuilder($baseNamespacesId, $start, $length);
        if ($search !== '') {
            $qb->leftJoin('property.labels', 'propertyLabel')
                ->andWhere(
                    $qb->expr()->orX(
                        'propertyLabel.label LIKE :search',
                        'property.identifierInNamespace LIKE :search'
                    )
                )
                ->setParameter('search', '%' . $search . '%');
        }
        // Tri autorisé uniquement sur les colonnes 2 (identifier) et 3 (label)
        $orderable = [2 => 'property.identifierInNamespace', 3 => 'property.label'];
        $orderBag = $request->query->all('order');
        $orderCol = (int) ($orderBag[0]['column'] ?? 2);
        $orderDir = strtolower((string) ($orderBag[0]['dir'] ?? 'asc')) === 'desc'
            ? \SortDirection::Descending
            : \SortDirection::Ascending;
        $qb->orderBy($orderable[$orderCol] ?? 'property.identifierInNamespace', $orderDir);

        $user = $this->getUser();

        // Rend le lien Domain/Range (avec classe text-danger en cas de mismatch), comme dans le Twig
        $renderClassLink = function ($class, $classNamespace, $namespaceForVersion) {
            if (is_null($class) || is_null($classNamespace)) {
                return '';
            }
            $isGood = in_array($classNamespace->getId(), $namespaceForVersion->getSelectedNamespacesId());
            $route = $isGood
                ? ['class_show_with_version', ['id' => $class->getId(), 'namespaceFromUrlId' => $classNamespace->getId()]]
                : ['namespace_show', ['id' => $namespaceForVersion->getId(), '_fragment' => 'mismatches']];
            $label = $class->getClassVersionForDisplay($classNamespace);
            return '<a href="' . $this->generateUrl($route[0], $route[1]) . '"'
                . ($isGood ? '' : ' class="text-danger"') . '>'
                . htmlspecialchars((string) $label) . '</a>';
        };

        $data = [];
        foreach ($qb->getQuery()->getResult() as $property) {
            foreach ($property->getPropertyVersions() as $pv) {
                $ns = $pv->getNamespaceForVersion();
                // Même condition que le filtre Twig + restriction aux namespaces actifs
                if (!in_array($ns->getId(), $baseNamespacesId)) {
                    continue;
                }
                $hasAccess = $ns->getIsVisible() || (
                    !is_null($user)
                    && null !== $ns->getProjectForTopLevelNamespace()
                    && count(array_filter(
                        $ns->getProjectForTopLevelNamespace()->getUserProjectAssociations()->toArray(),
                        fn ($a) => $a->getUser()->getId() === $user->getId()
                    )) === 1
                );
                if (!$hasAccess) {
                    continue;
                }

                $updated = $pv->getModificationTime() ?? $pv->getCreationTime();

                $data[] = [
                    'domain'       => $renderClassLink($pv->getDomain(), $pv->getDomainNamespace(), $ns),
                    'domainQuant'  => htmlspecialchars((string) $pv->getDomainQuantifiers()),
                    'identifier'   => htmlspecialchars((string) $property->getIdentifierInNamespace()),
                    'label'        => '<a href="' . $this->generateUrl('property_show_with_version', [
                            'id' => $property->getId(),
                            'namespaceFromUrlId' => $ns->getId(),
                        ]) . '">' . htmlspecialchars((string) $pv->getStandardLabel()) . '</a>',
                    'rangeQuant'   => htmlspecialchars((string) $pv->getRangeQuantifiers()),
                    'range'        => $renderClassLink($pv->getRange(), $pv->getRangeNamespace(), $ns),
                    'namespace'    => htmlspecialchars((string) $ns),
                    'updated'      => $updated ? $updated->format('Y-m-d') : '',
                    'nsId'         => (string) $ns->getId(), // colonne cachée, plus utilisée mais conservée
                ];
            }
        }

        return $this->json([
            'draw' => $draw,
            'recordsTotal' => $total,
            'recordsFiltered' => $filtered,
            'data' => $data,
        ]);
    }

    #[Route(path: 'property/{type}/new/{class}', name: 'property_new', requirements: ['type' => '^(ingoing|outgoing){1}$', 'class' => '^[0-9]+$'])]
    public function newAction(string $type, Request $request, EntityManagerInterface $em, OntoClass $class, ClassVersionRepository $classVersionRepository, ClassRepository $classRepository)
    {
        $property = new Property();

        // get the right version of the class
        $classVersion = $class->getClassVersionForDisplay();

        $this->denyAccessUnlessGranted('add_associations', $this->getUser()->getCurrentOngoingNamespace());

        if ($type !== 'ingoing' && $type !== 'outgoing') {
            throw $this->createNotFoundException('The requested property type "'.$type.'" does not exist!');
        }

        $systemTypeScopeNote = $em->getRepository(SystemType::class)->find(1); // systemType 1 = scope note
        $systemTypeExample = $em->getRepository(SystemType::class)->find(7); // systemType 1 = scope note

        $propertyVersion = new PropertyVersion();
        $propertyVersion->setProperty($property);
        $propertyVersion->setNamespaceForVersion($this->getUser()->getCurrentOngoingNamespace());
        $propertyVersion->setIsDomainIdentification(false);
        $propertyVersion->setCreator($this->getUser());
        $propertyVersion->setModifier($this->getUser());
        $propertyVersion->setCreationTime(new \DateTimeImmutable('now'));
        $propertyVersion->setModificationTime(new \DateTimeImmutable('now'));

        $scopeNote = new TextProperty();
        $scopeNote->setProperty($property);
        $scopeNote->setSystemType($systemTypeScopeNote);
        $scopeNote->setNamespaceForVersion($this->getUser()->getCurrentOngoingNamespace());
        $scopeNote->setCreator($this->getUser());
        $scopeNote->setModifier($this->getUser());
        $scopeNote->setCreationTime(new \DateTimeImmutable('now'));
        $scopeNote->setModificationTime(new \DateTimeImmutable('now'));

        $property->addTextProperty($scopeNote);

        $label = new Label();
        $label->setProperty($property);
        $label->setNamespaceForVersion($this->getUser()->getCurrentOngoingNamespace());
        $label->setIsStandardLabelForLanguage(true);
        $label->setCreator($this->getUser());
        $label->setModifier($this->getUser());
        $label->setCreationTime(new \DateTimeImmutable('now'));
        $label->setModificationTime(new \DateTimeImmutable('now'));

        $property->addLabel($label);
        if ($type == 'outgoing') {
            $propertyVersion->setDomain($class);
        } elseif ($type == 'ingoing') {
            $propertyVersion->setRange($class);
        }

        $property->addPropertyVersion($propertyVersion);

        // $property->setIsManualIdentifier(is_null($classVersion->getNamespaceForVersion()->getTopLevelNamespace()->getPropertyPrefix()));
        $property->setIsManualIdentifier(is_null($this->getUser()->getCurrentOngoingNamespace()->getTopLevelNamespace()->getPropertyPrefix()));
        $property->setIsDomainIdentification(false);
        $property->setIsRecursive(false);
        $property->setCreator($this->getUser());
        $property->setModifier($this->getUser());

        // Filtrage
        $namespaceForPropertyVersion = $propertyVersion->getNamespaceForVersion();
        $namespacesId[] = $namespaceForPropertyVersion->getId();

        // Sans oublier les namespaces références si indisponible
        foreach ($propertyVersion->getNamespaceForVersion()->getAllReferencedNamespaces() as $referencedNamespace) {
            if (!in_array($referencedNamespace->getId(), $namespacesId)) {
                $namespacesId[] = $referencedNamespace->getId();
            }
        }

        $arrayClassesVersion = $classVersionRepository->findIdAndStandardLabelOfClassesVersionByNamespacesId($namespacesId);

        $namespace = $propertyVersion->getNamespaceForVersion();
        $uriParam = $namespace->getTopLevelNamespace()->getUriParameter();
        $identifierInUriPrefilled = '';
        if (!is_null($namespace->getTopLevelNamespace()->getPropertyPrefix())) {
            $identifierInUriPrefilled = $namespace->getTopLevelNamespace()->getPropertyPrefix().($namespace->getTopLevelNamespace()->getCurrentPropertyNumber() + 1);
        }
        switch ($uriParam) {
            case 0:
                // Rien à faire
                break;
            case 1:
                if (!is_null($namespace->getTopLevelNamespace()->getPropertyPrefix())) {
                    $identifierInUriPrefilled = $identifierInUriPrefilled.'_';
                }
                break;
            default:
                $identifierInUriPrefilled = ''; // Pour les cas 2 et 3
        }

        if (!$propertyVersion->getNamespaceForVersion()->getTopLevelNamespace()->getIsExternalNamespace()) {
            if (empty($identifierInUriPrefilled)) {
                // Si vide (à cause gestionnaire automatique désactivée)
                $identifierInUriPrefilled = 'identifierInUriPrefilled';
            }
            $property->setIdentifierInURI($identifierInUriPrefilled); // On attribue le même identifiant à la création si namespace interne car non géré par le formulaire pour les NS internes
        }

        $form = null;
        if ($type == 'outgoing') {
            $form = $this->createForm(OutgoingPropertyQuickAddForm::class, $property, [
                'classesVersion' => $arrayClassesVersion,
                'identifier_in_uri_prefilled' => $identifierInUriPrefilled,
                'uri_param' => $uriParam,
                'is_external' => $propertyVersion->getNamespaceForVersion()->getTopLevelNamespace()->getIsExternalNamespace(),
            ]);
        } elseif ($type == 'ingoing') {
            $form = $this->createForm(IngoingPropertyQuickAddForm::class, $property, [
                'classesVersion' => $arrayClassesVersion,
                'identifier_in_uri_prefilled' => $identifierInUriPrefilled,
                'uri_param' => $uriParam,
                'is_external' => $propertyVersion->getNamespaceForVersion()->getTopLevelNamespace()->getIsExternalNamespace(),
            ]);
        }

        // only handles data on POST
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $property = $form->getData();
            if ($type == 'outgoing') {
                $propertyVersion->setDomain($class);
                $domainNamespace = $classVersionRepository->findClassVersionByClassAndNamespacesId($class, $namespacesId)->getNamespaceForVersion();
                $propertyVersion->setDomainNamespace($domainNamespace);
                $range = $classRepository->find($form->get('rangeVersion')->getData());
                $propertyVersion->setRange($range);
                $rangeNamespace = $classVersionRepository->findClassVersionByClassAndNamespacesId($range, $namespacesId)->getNamespaceForVersion();
                $propertyVersion->setRangeNamespace($rangeNamespace);
            } elseif ($type == 'ingoing') {
                $propertyVersion->setRange($class);
                $rangeNamespace = $classVersionRepository->findClassVersionByClassAndNamespacesId($class, $namespacesId)->getNamespaceForVersion();
                $propertyVersion->setRangeNamespace($rangeNamespace);
                $domain = $classRepository->find($form->get('domainVersion')->getData());
                $propertyVersion->setDomain($domain);
                $domainNamespace = $classVersionRepository->findClassVersionByClassAndNamespacesId($domain, $namespacesId)->getNamespaceForVersion();
                $propertyVersion->setDomainNamespace($domainNamespace);
            }

            // Dans le cas où l'utilisateur a desactivé la gestion automatique des identifiers dans son NS interne
            // il faut remplir correctement l'identifier in uri qui est vide après formulaire
            if (!$namespace->getTopLevelNamespace()->getIsExternalNamespace() && $property->getIdentifierInURI() === 'identifierInUriPrefilled') {
                $property->setIdentifierInURI($property->getIdentifierInNamespace());
            }

            $propertyVersion->setDomainMinQuantifier($form->get('domainMinQuantifierVersion')->getData());
            $propertyVersion->setDomainMaxQuantifier($form->get('domainMaxQuantifierVersion')->getData());
            $propertyVersion->setRangeMinQuantifier($form->get('rangeMinQuantifierVersion')->getData());
            $propertyVersion->setRangeMaxQuantifier($form->get('rangeMaxQuantifierVersion')->getData());

            $property->setCreator($this->getUser());
            $property->setModifier($this->getUser());
            $property->setCreationTime(new \DateTimeImmutable('now'));
            $property->setModificationTime(new \DateTimeImmutable('now'));

            if ($property->getTextProperties()->containsKey(1)) {
                $property->getTextProperties()[1]->setCreationTime(new \DateTimeImmutable('now'));
                $property->getTextProperties()[1]->setModificationTime(new \DateTimeImmutable('now'));
                $property->getTextProperties()[1]->setSystemType($systemTypeExample);
                // $property->getTextProperties()[1]->addNamespace($this->getUser()->getCurrentOngoingNamespace());TODO: delete this line after successful test of the SolutionD branch
                $property->getTextProperties()[1]->setNamespaceForVersion($this->getUser()->getCurrentOngoingNamespace());
                $property->getTextProperties()[1]->setProperty($property);
            }

            $em->persist($property);
            $em->flush();

            return $this->redirectToRoute('property_show', [
                'id' => $property->getId(),
            ]);
        }

        $template = null;
        if ($type == 'outgoing') {
            $template = 'property/newOutgoing.html.twig';
        } elseif ($type == 'ingoing') {
            $template = 'property/newIngoing.html.twig';
        }

        return $this->render($template, [
            'property' => $property,
            'type' => $type,
            'propertyForm' => $form,
            'class' => $class
        ]);
    }

    /**
     * @param int|null $namespaceFromUrlId
     *
     * @return Response the rendered template
     */
    #[Route(path: '/property/{id}', name: 'property_show', requirements: ['id' => '^([0-9]+)|(propertyID){1}$'])]
    #[Route(path: '/ontology/p{id}', name: 'property_uri_show', requirements: ['id' => '^([0-9]+)|(propertyID){1}$'])]
    #[Route(path: '/ontology/p{id}i', name: 'property_uri_inverse_show', requirements: ['id' => '^([0-9]+)|(propertyID){1}$'])]
    #[Route(path: '/property/{id}/namespace/{namespaceFromUrlId}', name: 'property_show_with_version', requirements: ['id' => '^([0-9]+)|(propertyID){1}$', 'namespaceFromUrlId' => '^([0-9]+)|(namespaceID){1}$'])]
    public function showAction(Property $property, LoggerInterface $logger, $namespaceFromUrlId = null, ?NamespaceRepository $namespaceRepository = null, ?PropertyRepository $propertyRepository = null)
    {
        // Vérifier si le namespace -si renseigné- est bien associé à la propriété
        $namespaceFromUrl = null;
        if (!is_null($namespaceFromUrlId)) {
            $namespaceFromUrlId = intval($namespaceFromUrlId);
            $pvCollection = $property->getPropertyVersions()->filter(fn (PropertyVersion $propertyVersion) => $propertyVersion->getNamespaceForVersion()->getId() === $namespaceFromUrlId);
            if ($pvCollection->count() == 0) {
                return $this->redirectToRoute('property_show', [
                    'id' => $property->getId(),
                ]);
            }

            $namespaceFromUrl = $pvCollection->first()->getNamespaceForVersion();
        }
        // Récupérer la version de la propriété demandée
        $propertyVersion = $property->getPropertyVersionForDisplay($namespaceFromUrl);

        // On doit avoir une version de la propriété sinon on lance une exception.
        if (is_null($propertyVersion)) {
            throw $this->createNotFoundException('The property n°'.$property->getId().' has no version. Please contact an administrator.');
        }

        // Si le namespace n'est pas specifié dans l'url mais dans My Current Namespace, rediriger
        // $namespacesIdFromUser : Ensemble de tous les namespaces activés par l'utilisateur

        if (is_null($namespaceFromUrlId)) {
            if (is_null($this->getUser()) || $this->getUser()->getCurrentActiveProject()->getId() == 21) {
                $namespacesIdFromUser = $namespaceRepository->findPublicProjectNamespacesId();
            } else { // Utilisateur connecté et utilisant un autre projet
                $namespacesIdFromUser = $namespaceRepository->findNamespacesIdByUser($this->getUser());
            }
            foreach ($namespacesIdFromUser as $namespaceIdFromUser) {
                $namespaceFromUser = $namespaceRepository->find($namespaceIdFromUser);
                if ($propertyVersion->getNamespaceForVersion()->getTopLevelNamespace()->getId() === $namespaceFromUser->getTopLevelNamespace()->getId() and $property->getPropertyVersionForDisplay($namespaceFromUser)->getNamespaceForVersion() === $namespaceFromUser) {
                    return $this->redirectToRoute('property_show_with_version', [
                        'id' => $property->getId(),
                        'namespaceFromUrlId' => $property->getPropertyVersionForDisplay($namespaceFromUser)->getNamespaceForVersion()->getId(),
                    ]);
                }
            }

            return $this->redirectToRoute('property_show_with_version', [
                'id' => $property->getId(),
                'namespaceFromUrlId' => $propertyVersion->getNamespaceForVersion()->getId(),
            ]);
        }

        // $namespacesIdFromPropertyVersion : Ensemble de namespaces provenant de la propriété affiché (namespaceForVersion + references)
        // $rootNamespacesFromPropertyVersion : Ensemble des versions racines (pour contrôle en dessous)
        $nsId = $propertyVersion->getNamespaceForVersion()->getId();
        $namespacesIdFromPropertyVersion[] = $nsId;
        $rootNamespacesFromClassVersion[] = $namespaceRepository->findOneBy(['id' => $nsId])->getTopLevelNamespace();

        foreach ($propertyVersion->getNamespaceForVersion()->getAllReferencedNamespaces() as $referencedNamespace) {
            $nsId = $referencedNamespace->getId();
            $namespacesIdFromPropertyVersion[] = $nsId;
            $rootNamespacesFromClassVersion[] = $namespaceRepository->findOneBy(['id' => $nsId])->getTopLevelNamespace();
        }

        // $namespacesIdFromUser : Ensemble de tous les namespaces activés par l'utilisateur
        if (is_null($this->getUser()) || $this->getUser()->getCurrentActiveProject()->getId() == 21) {
            $namespacesIdFromUser = $namespaceRepository->findPublicProjectNamespacesId();
        } else { // Utilisateur connecté et utilisant un autre projet
            $namespacesIdFromUser = $namespaceRepository->findNamespacesIdByUser($this->getUser());
        }
        // sauf ceux automatiquement activés par l'entité
        $namespacesIdFromUser = array_diff($namespacesIdFromUser, $namespacesIdFromPropertyVersion);

        // Créer un array de ns à ajouter (ne pas rajouter ceux dont le root est déjà utilisé
        $nsIdFromUser = [];
        foreach ($namespacesIdFromUser as $namespaceIdFromUser) {
            $isCompatible = true;
            $nsUser = $namespaceRepository->findOneBy(['id' => $namespaceIdFromUser]);
            $nsRootUser = $nsUser->getTopLevelNamespace();
            if (in_array($nsRootUser, $rootNamespacesFromClassVersion) and !in_array($nsUser->getId(), $namespacesIdFromPropertyVersion)) {
                $isCompatible = false;
            }
            foreach ($nsUser->getAllReferencedNamespaces() as $referencedNamespace) {
                if (in_array($referencedNamespace->getTopLevelNamespace(), $rootNamespacesFromClassVersion) and !in_array($referencedNamespace->getId(), $namespacesIdFromPropertyVersion)) {
                    $isCompatible = false;
                }
            }
            if ($isCompatible) {
                $nsIdFromUser[] = $namespaceIdFromUser;
            }
        }

        // $namespacesId : Tous les namespaces trouvés ci-dessus
        $namespacesId = array_merge($namespacesIdFromPropertyVersion, $nsIdFromUser);

        // Tri
        // En tête, les relations appartenant à la même version que cette propriété
        // Puis par identifiant / label
        // Ensuite, les autres versions
        // Puis par Préfixe, identifiant / label
        function sortRelationsByProperties($a, $b, OntoNamespace $version, $type, $property = null)
        {
            if ($type == 'childPropertyAssociations') {
                $propertyA = $a->getParentProperty();
                $propertyB = $b->getParentProperty();
                $propertyNamespaceA = $a->getParentPropertyNamespace();
                $propertyNamespaceB = $b->getParentPropertyNamespace();
            }
            if ($type == 'parentPropertyAssociations') {
                $propertyA = $a->getChildProperty();
                $propertyB = $b->getChildProperty();
                $propertyNamespaceA = $a->getChildPropertyNamespace();
                $propertyNamespaceB = $b->getChildPropertyNamespace();
            }
            if ($type == 'entityAssociations') {
                if ($a->getSystemType()->getId() > $b->getSystemType()->getId()) {
                    return 1;
                } elseif ($a->getSystemType()->getId() < $b->getSystemType()->getId()) {
                    return -1;
                }

                if ($property == $a->getSourceProperty()) {
                    $propertyA = $a->getTargetProperty();
                    $propertyNamespaceA = $a->getTargetNamespaceForVersion();
                } else {
                    $propertyA = $a->getSourceProperty();
                    $propertyNamespaceA = $a->getSourceNamespaceForVersion();
                }

                if ($property == $b->getSourceProperty()) {
                    $propertyB = $b->getTargetProperty();
                    $propertyNamespaceB = $b->getTargetNamespaceForVersion();
                } else {
                    $propertyB = $b->getSourceProperty();
                    $propertyNamespaceB = $b->getSourceNamespaceForVersion();
                }
            }

            if ($propertyNamespaceA === $version && $propertyNamespaceB !== $version) {
                return -1;
            } elseif ($propertyNamespaceB === $version && $propertyNamespaceA !== $version) {
                return 1;
            }

            $prefixA = $propertyNamespaceA->getTopLevelNamespace()->getRootNamespacePrefix();
            $prefixB = $propertyNamespaceB->getTopLevelNamespace()->getRootNamespacePrefix();
            $identifierInNamespaceA = $propertyA->getIdentifierInNamespace();
            $identifierInNamespaceB = $propertyB->getIdentifierInNamespace();

            if ($prefixA == $prefixB) {
                if (strlen($identifierInNamespaceA) == strlen($identifierInNamespaceB)) {
                    return strcmp($identifierInNamespaceA, $identifierInNamespaceB);
                } elseif (strlen($identifierInNamespaceA) > strlen($identifierInNamespaceB)) {
                    return 1;
                } elseif (strlen($identifierInNamespaceA) < strlen($identifierInNamespaceB)) {
                    return -1;
                }
            } else {
                return strcmp($prefixA, $prefixB);
            }
        }

        // -- Associations Subproperty of
        $childPropertyAssociations = $propertyVersion->getProperty()->getChildPropertyAssociations()
            ->filter(fn ($v) => $propertyVersion->getNamespaceForVersion() == $v->getNamespaceForVersion() || in_array($v->getNamespaceForVersion()->getId(), $namespacesId));
        $iterator = $childPropertyAssociations->getIterator();
        $iterator->uasort(fn ($a, $b) => sortRelationsByProperties($a, $b, $propertyVersion->getNamespaceForVersion(), 'childPropertyAssociations'));
        $childPropertyAssociations = new ArrayCollection(iterator_to_array($iterator));

        // -- Associations Superproperty of
        $parentPropertyAssociations = $propertyVersion->getProperty()->getParentPropertyAssociations()
            ->filter(fn ($v) => $propertyVersion->getNamespaceForVersion() == $v->getNamespaceForVersion() || in_array($v->getNamespaceForVersion()->getId(), $namespacesId));
        $iterator = $parentPropertyAssociations->getIterator();
        $iterator->uasort(fn ($a, $b) => sortRelationsByProperties($a, $b, $propertyVersion->getNamespaceForVersion(), 'parentPropertyAssociations'));
        $parentPropertyAssociations = new ArrayCollection(iterator_to_array($iterator));

        // -- Relations
        $entityAssociations = $propertyVersion->getProperty()->getEntityAssociations()
            ->filter(fn ($v) => $propertyVersion->getNamespaceForVersion() == $v->getNamespaceForVersion() || in_array($v->getNamespaceForVersion()->getId(), $namespacesId));
        $iterator = $entityAssociations->getIterator();
        $iterator->uasort(fn ($a, $b) => sortRelationsByProperties($a, $b, $propertyVersion->getNamespaceForVersion(), 'entityAssociations', $propertyVersion->getProperty()));
        $entityAssociations = new ArrayCollection(iterator_to_array($iterator));

        $ancestors = $propertyRepository->findAncestorsByPropertyVersionAndNamespacesId($propertyVersion, $namespacesId);
        $descendants = $propertyRepository->findDescendantsByPropertyVersionAndNamespacesId($propertyVersion, $namespacesId);
        $domainRange = $propertyRepository->findDomainAndRangeByPropertyVersionAndNamespacesId($propertyVersion, $namespacesId);
        $relations = $propertyRepository->findRelationsByPropertyVersionAndNamespacesId($propertyVersion, $namespacesId);

        $logger->info('Showing property: '.$property->getIdentifierInNamespace());

        return $this->render('property/show.html.twig', [
            'propertyVersion' => $propertyVersion,
            'ancestors' => $ancestors,
            'descendants' => $descendants,
            'domainRange' => $domainRange,
            'relations' => $relations,
            'parentPropertyAssociations' => $parentPropertyAssociations,
            'childPropertyAssociations' => $childPropertyAssociations,
            'entityAssociations' => $entityAssociations,
            'namespacesId' => $namespacesId,
            'namespacesIdFromPropertyVersion' => $namespacesIdFromPropertyVersion,
            'namespacesIdFromUser' => $namespacesIdFromUser,
        ]);
    }

    /**
     * @return Response the rendered template
     *
     * @throws \Exception
     */
    #[Route(path: '/property/{id}/edit', name: 'property_edit', requirements: ['id' => '^[0-9]+$'])]
    public function editAction(Property $property, Request $request, EntityManagerInterface $em, LoggerInterface $logger, PropertyRepository $propertyRepository, NamespaceRepository $namespaceRepository, ClassVersionRepository $classVersionRepository, ClassRepository $classRepository)
    {
        // Récupérer la version de la propriété demandée
        $propertyVersion = $property->getPropertyVersionForDisplay();

        // On doit avoir une version de la propriété sinon on lance une exception.
        if (is_null($propertyVersion)) {
            throw $this->createNotFoundException('The property n°'.$property->getId().' has no version. Please contact an administrator.');
        }

        $this->denyAccessUnlessGranted('edit', $propertyVersion);

        // $namespacesIdFromClassVersion : Ensemble de namespaces provenant de la classe affiché (namespaceForVersion + references)
        // $rootNamespacesIdFromPropertyVersion: pour contrôler les versions à ajouter (éviter deux versions différentes d'un même namespace).
        $namespacesIdFromPropertyVersion[] = $propertyVersion->getNamespaceForVersion()->getId();
        $rootNamespacesId[] = $propertyVersion->getNamespaceForVersion()->getTopLevelNamespace()->getId();

        foreach ($propertyVersion->getNamespaceForVersion()->getAllReferencedNamespaces() as $referencedNamespace) {
            if (!in_array($referencedNamespace->getTopLevelNamespace()->getId(), $rootNamespacesId)) {
                $namespacesIdFromPropertyVersion[] = $referencedNamespace->getId();
                $rootNamespacesId[] = $referencedNamespace->getTopLevelNamespace()->getId();
            }
        }

        // $namespacesIdFromUser : Ensemble de tous les namespaces activés par l'utilisateur
        if (is_null($this->getUser()) || $this->getUser()->getCurrentActiveProject()->getId() == 21) {
            $namespacesIdFromUserBeforeVerification = $namespaceRepository->findPublicProjectNamespacesId();
        } else { // Utilisateur connecté et utilisant un autre projet
            $namespacesIdFromUserBeforeVerification = $namespaceRepository->findNamespacesIdByUser($this->getUser());
        }

        // On élimine les versions des root déjà utilisés
        $namespacesIdFromUser = [];
        foreach ($namespacesIdFromUserBeforeVerification as $namespaceId) {
            $namespace = $namespaceRepository->find($namespaceId);
            if (!in_array($namespace->getTopLevelNamespace()->getId(), $rootNamespacesId)) {
                $namespacesIdFromUser[] = $namespaceId;
                $rootNamespacesId[] = $namespace->getTopLevelNamespace()->getId();
            }
        }

        // On élimine les doublons
        $namespacesIdFromUser = array_diff($namespacesIdFromUser, $namespacesIdFromPropertyVersion);

        // $namespacesId : Tous les namespaces trouvés ci-dessus
        $namespacesId = array_merge($namespacesIdFromPropertyVersion, $namespacesIdFromUser);

        $ancestors = $propertyRepository->findAncestorsByPropertyVersionAndNamespacesId($propertyVersion, $namespacesId);
        $descendants = $propertyRepository->findDescendantsByPropertyVersionAndNamespacesId($propertyVersion, $namespacesId);
        $domainRange = $propertyRepository->findDomainAndRangeByPropertyVersionAndNamespacesId($propertyVersion, $namespacesId);
        $relations = $propertyRepository->findRelationsByPropertyVersionAndNamespacesId($propertyVersion, $namespacesId);

        $arrayClassesVersion = $classVersionRepository->findIdAndStandardLabelOfClassesVersionByNamespacesId($namespacesIdFromPropertyVersion);

        $propertyVersion->setCreator($this->getUser());
        $propertyVersion->setModifier($this->getUser());
        $propertyVersion->setCreationTime(new \DateTimeImmutable('now'));
        $propertyVersion->setModificationTime(new \DateTimeImmutable('now'));

        if (!is_null($propertyVersion->getDomain())) {
            $defaultDomain = $propertyVersion->getDomain()->getId();
        } else {
            $defaultDomain = null;
        }

        if (!is_null($propertyVersion->getRange())) {
            $defaultRange = $propertyVersion->getRange()->getId();
        } else {
            $defaultRange = null;
        }

        $form = $this->createForm(PropertyEditForm::class, $propertyVersion, [
            'classesVersion' => $arrayClassesVersion,
            'defaultDomain' => $defaultDomain,
            'defaultRange' => $defaultRange]);

        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $domain = $classRepository->find($form->get('domainVersion')->getData());
            $propertyVersion->setDomain($domain);
            $domainNamespace = $classVersionRepository->findClassVersionByClassAndNamespacesId($domain, $namespacesId)->getNamespaceForVersion();
            $propertyVersion->setDomainNamespace($domainNamespace);
            $range = $classRepository->find($form->get('rangeVersion')->getData());
            $propertyVersion->setRange($range);
            $rangeNamespace = $classVersionRepository->findClassVersionByClassAndNamespacesId($range, $namespacesId)->getNamespaceForVersion();
            $propertyVersion->setRangeNamespace($rangeNamespace);
            $em->persist($propertyVersion);
            $em->flush();

            $this->addFlash('success', 'Property updated!');

            return $this->redirectToRoute('property_edit', [
                'id' => $property->getId(),
                '_fragment' => 'identification',
            ]);
        }

        $propertyTemp = clone $property;

        $formIdentifier = $this->createForm(PropertyEditIdentifierForm::class, $propertyTemp);
        $formIdentifier->handleRequest($request);
        if ($formIdentifier->isSubmitted() && $formIdentifier->isValid()) {
            $property->setIdentifierInNamespace($propertyTemp->getIdentifierInNamespace());
            if (!$propertyVersion->getNamespaceForVersion()->getTopLevelNamespace()->getIsExternalNamespace()) {
                $property->setIdentifierInURI($propertyTemp->getIdentifierInNamespace());
            } else {
                $property->updateIdentifierInUri();
            }

            $em->persist($property);
            $em->persist($propertyVersion);
            $em->flush();

            $this->addFlash('success', 'Property updated!');

            return $this->redirectToRoute('property_edit', [
                'id' => $property->getId(),
                '_fragment' => 'identification',
            ]);
        }

        $formUriIdentifier = $this->createForm(PropertyEditUriIdentifierForm::class, $property);
        $formUriIdentifier->handleRequest($request);
        if ($formUriIdentifier->isSubmitted() && $formUriIdentifier->isValid()) {

            $em->persist($property);
            $em->flush();

            $this->addFlash('success', 'Property updated!');

            return $this->redirectToRoute('property_edit', [
                'id' => $property->getId(),
                '_fragment' => 'identification',
            ]);
        }

        $logger->info('Showing property: '.$property->getIdentifierInNamespace());

        // Tri
        // En tête, les relations appartenant à la même version que cette propriété
        // Puis par identifiant / label
        // Ensuite, les autres versions
        // Puis par Préfixe, identifiant / label
        function sortRelationsByProperties($a, $b, OntoNamespace $version, $type, $property = null)
        {
            if ($type == 'childPropertyAssociations') {
                $propertyA = $a->getParentProperty();
                $propertyB = $b->getParentProperty();
                $propertyNamespaceA = $a->getParentPropertyNamespace();
                $propertyNamespaceB = $b->getParentPropertyNamespace();
            }
            if ($type == 'parentPropertyAssociations') {
                $propertyA = $a->getChildProperty();
                $propertyB = $b->getChildProperty();
                $propertyNamespaceA = $a->getChildPropertyNamespace();
                $propertyNamespaceB = $b->getChildPropertyNamespace();
            }
            if ($type == 'entityAssociations') {
                if ($a->getSystemType()->getId() > $b->getSystemType()->getId()) {
                    return 1;
                } elseif ($a->getSystemType()->getId() < $b->getSystemType()->getId()) {
                    return -1;
                }

                if ($property == $a->getSourceProperty()) {
                    $propertyA = $a->getTargetProperty();
                    $propertyNamespaceA = $a->getTargetNamespaceForVersion();
                } else {
                    $propertyA = $a->getSourceProperty();
                    $propertyNamespaceA = $a->getSourceNamespaceForVersion();
                }

                if ($property == $b->getSourceProperty()) {
                    $propertyB = $b->getTargetProperty();
                    $propertyNamespaceB = $b->getTargetNamespaceForVersion();
                } else {
                    $propertyB = $b->getSourceProperty();
                    $propertyNamespaceB = $b->getSourceNamespaceForVersion();
                }
            }

            if ($propertyNamespaceA === $version && $propertyNamespaceB !== $version) {
                return -1;
            } elseif ($propertyNamespaceA === $version && $propertyNamespaceB !== $version) {
                return 1;
            }

            $prefixA = $propertyNamespaceA->getTopLevelNamespace()->getRootNamespacePrefix();
            $prefixB = $propertyNamespaceB->getTopLevelNamespace()->getRootNamespacePrefix();
            $identifierInNamespaceA = $propertyA->getIdentifierInNamespace();
            $identifierInNamespaceB = $propertyB->getIdentifierInNamespace();

            if ($prefixA == $prefixB) {
                if (strlen($identifierInNamespaceA) == strlen($identifierInNamespaceB)) {
                    return strcmp($identifierInNamespaceA, $identifierInNamespaceB);
                } elseif (strlen($identifierInNamespaceA) > strlen($identifierInNamespaceB)) {
                    return 1;
                } elseif (strlen($identifierInNamespaceA) < strlen($identifierInNamespaceB)) {
                    return -1;
                }
            } else {
                return strcmp($prefixA, $prefixB);
            }
        }

        // -- Associations Subproperty of
        $childPropertyAssociations = $propertyVersion->getProperty()->getChildPropertyAssociations()
            ->filter(fn ($v) => $propertyVersion->getNamespaceForVersion() == $v->getNamespaceForVersion() || in_array($v->getNamespaceForVersion()->getId(), $namespacesId));
        $iterator = $childPropertyAssociations->getIterator();
        $iterator->uasort(fn ($a, $b) => sortRelationsByProperties($a, $b, $propertyVersion->getNamespaceForVersion(), 'childPropertyAssociations'));
        $childPropertyAssociations = new ArrayCollection(iterator_to_array($iterator));

        // -- Associations Superproperty of
        $parentPropertyAssociations = $propertyVersion->getProperty()->getParentPropertyAssociations()
            ->filter(fn ($v) => $propertyVersion->getNamespaceForVersion() == $v->getNamespaceForVersion() || in_array($v->getNamespaceForVersion()->getId(), $namespacesId));
        $iterator = $parentPropertyAssociations->getIterator();
        $iterator->uasort(fn ($a, $b) => sortRelationsByProperties($a, $b, $propertyVersion->getNamespaceForVersion(), 'parentPropertyAssociations'));
        $parentPropertyAssociations = new ArrayCollection(iterator_to_array($iterator));

        // -- Relations
        $entityAssociations = $propertyVersion->getProperty()->getEntityAssociations()
            ->filter(fn ($v) => $propertyVersion->getNamespaceForVersion() == $v->getNamespaceForVersion() || in_array($v->getNamespaceForVersion()->getId(), $namespacesId));
        $iterator = $entityAssociations->getIterator();
        $iterator->uasort(fn ($a, $b) => sortRelationsByProperties($a, $b, $propertyVersion->getNamespaceForVersion(), 'entityAssociations', $propertyVersion->getProperty()));
        $entityAssociations = new ArrayCollection(iterator_to_array($iterator));

        // If validation status is in validation request or is validation, we can't allow edition of the entity and we rended the show template
        if (!is_null($propertyVersion->getValidationStatus()) && ($propertyVersion->getValidationStatus()->getId() === 26 || $propertyVersion->getValidationStatus()->getId() === 28)) {
            return $this->render('property/show.html.twig', [
                'propertyVersion' => $propertyVersion,
                'ancestors' => $ancestors,
                'descendants' => $descendants,
                'domainRange' => $domainRange,
                'relations' => $relations,
                'parentPropertyAssociations' => $parentPropertyAssociations,
                'childPropertyAssociations' => $childPropertyAssociations,
                'entityAssociations' => $entityAssociations,
                'namespacesId' => $namespacesId,
            ]);
        }

        return $this->render('property/edit.html.twig', [
            'propertyVersion' => $propertyVersion,
            'ancestors' => $ancestors,
            'descendants' => $descendants,
            'domainRange' => $domainRange,
            'relations' => $relations,
            'parentPropertyAssociations' => $parentPropertyAssociations,
            'childPropertyAssociations' => $childPropertyAssociations,
            'entityAssociations' => $entityAssociations,
            'propertyForm' => $form,
            'propertyIdentifierForm' => $formIdentifier,
            'propertyUriIdentifierForm' => $formUriIdentifier,
            'namespacesId' => $namespacesId,
            'namespacesIdFromPropertyVersion' => $namespacesIdFromPropertyVersion,
            'namespacesIdFromUser' => $namespacesIdFromUser,
        ]);
    }

    /**
     * @return RedirectResponse|Response
     *
     * @throws \Exception in case of unsuccessful validation
     */
    #[Route(path: '/property-version/{id}/edit-validity/{validationStatus}', name: 'property_version_validation_status_edit', requirements: ['id' => '^[0-9]+$', 'validationStatus' => '^(26|27|28|37){1}$'])]
    public function editValidationStatusAction(EntityManagerInterface $em, PropertyVersion $propertyVersion, SystemType $validationStatus): RedirectResponse
    {
        // On doit avoir une version de la classe sinon on lance une exception.
        if (is_null($propertyVersion)) {
            throw $this->createNotFoundException('The property version n°'.$propertyVersion->getId().' does not exist. Please contact an administrator.');
        }

        // Denied access if not an authorized validator
        $this->denyAccessUnlessGranted('validate', $propertyVersion);

        // Verifier que les références sont cohérents
        $allNsFromPropertyVersion = $propertyVersion->getNamespaceForVersion()->getAllReferencedNamespaces();
        $allNsFromPropertyVersion->add($propertyVersion->getNamespaceForVersion());
        $nsDomain = $propertyVersion->getDomainNamespace();
        $nsRange = $propertyVersion->getRangeNamespace();
        if (!$allNsFromPropertyVersion->contains($nsDomain) || !$allNsFromPropertyVersion->contains($nsRange)) {
            $uriNamespaceMismatches = $this->generateUrl('namespace_show', ['id' => $propertyVersion->getNamespaceForVersion()->getId(), '_fragment' => 'mismatches']);
            $this->addFlash('warning', 'This property can\'t be validated. Check <a href="'.$uriNamespaceMismatches.'">mismatches</a>.');

            return $this->redirectToRoute('property_show', [
                'id' => $propertyVersion->getProperty()->getId(),
            ]);
        }

        $propertyVersion->setModifier($this->getUser());

        $newValidationStatus = new SystemType();

        $txtpValides = $propertyVersion->getProperty()->getTextProperties()->filter(fn ($t) => $t->getSystemType()->getId() == 1
            && $t->getNamespaceForVersion() == $propertyVersion->getNamespaceForVersion()
            && !is_null($t->getValidationStatus())
            && $t->getValidationStatus()->getId() == 26);
        $lblValides = $propertyVersion->getProperty()->getLabels()->filter(fn ($l) => $l->getNamespaceForVersion() == $propertyVersion->getNamespaceForVersion()
            && !is_null($l->getValidationStatus())
            && $l->getValidationStatus()->getId() == 26);

        $isMinimumRequirementReached = $txtpValides->count() > 0 && $lblValides->count() > 0;

        try {
            $newValidationStatus = $em->getRepository(SystemType::class)
                ->findOneBy(['id' => $validationStatus->getId()]);
        } catch (\Exception $e) {
            throw new BadRequestHttpException('The provided status does not exist.');
        }

        if (!is_null($newValidationStatus)) {
            $statusId = intval($newValidationStatus->getId());
            if (in_array($statusId, [26, 27, 28, 37], true)) {
                $propertyVersion->setValidationStatus($newValidationStatus);
                $propertyVersion->setModifier($this->getUser());
                $propertyVersion->setModificationTime(new \DateTimeImmutable('now'));

                // Validation request && minimum not reached => all related candidate entities (txtp, lbl) must be "validation request"
                if ($statusId == 28 && !$isMinimumRequirementReached) {
                    $txtpCandidates = $propertyVersion->getProperty()->getTextProperties()->filter(fn ($t) => $t->getNamespaceForVersion() == $propertyVersion->getNamespaceForVersion()
                        && is_null($t->getValidationStatus()));
                    $lblCandidates = $propertyVersion->getProperty()->getLabels()->filter(fn ($l) => $l->getNamespaceForVersion() == $propertyVersion->getNamespaceForVersion()
                        && is_null($l->getValidationStatus()));
                    $childPropertyAssociationCandidates = $propertyVersion->getProperty()->getChildPropertyAssociations()->filter(fn ($c) => $c->getNamespaceForVersion() == $propertyVersion->getNamespaceForVersion()
                        && is_null($c->getValidationStatus()));
                    $sourceEntityAssociationCandidates = $propertyVersion->getProperty()->getSourceEntityAssociations()->filter(fn ($c) => $c->getNamespaceForVersion() == $propertyVersion->getNamespaceForVersion()
                        && is_null($c->getValidationStatus()));
                    $targetEntityAssociationCandidates = $propertyVersion->getProperty()->getTargetEntityAssociations()->filter(fn ($c) => $c->getNamespaceForVersion() == $propertyVersion->getNamespaceForVersion()
                        && is_null($c->getValidationStatus()));

                    $allEntitiesCandidates = [
                        $txtpCandidates,
                        $lblCandidates,
                        $childPropertyAssociationCandidates,
                        $sourceEntityAssociationCandidates,
                        $targetEntityAssociationCandidates,
                    ];

                    foreach ($allEntitiesCandidates as $entitiesCandidates) {
                        foreach ($entitiesCandidates as $entitieCandidate) {
                            $entitieCandidate->setValidationStatus($newValidationStatus);
                            $entitieCandidate->setModifier($this->getUser());
                            $entitieCandidate->setModificationTime(new \DateTimeImmutable('now'));
                            $em->persist($entitieCandidate);
                        }
                    }
                }

                // On met une propriété en Denied: Ses textproperties et labels doivent être en "Validation request".
                // Les relations à cette classe seront dévalidés dans l'if suivant
                if ($statusId == 27) {
                    $validatedTextProperties = $propertyVersion->getProperty()->getTextProperties()->filter(fn ($t) => $t->getNamespaceForVersion() == $propertyVersion->getNamespaceForVersion()
                        && !is_null($t->getValidationStatus())
                        && $t->getValidationStatus()->getId() == 26);
                    $validatedLabels = $propertyVersion->getProperty()->getLabels()->filter(fn ($l) => $l->getNamespaceForVersion() == $propertyVersion->getNamespaceForVersion()
                        && !is_null($l->getValidationStatus())
                        && $l->getValidationStatus()->getId() == 26);

                    $allValidatedEntities = [
                        $validatedTextProperties,
                        $validatedLabels,
                    ];

                    $validationRequestStatus = $em->getRepository(SystemType::class)->findOneBy(['id' => 28]);

                    foreach ($allValidatedEntities as $validatedEntities) {
                        foreach ($validatedEntities as $entityValidated) {
                            $entityValidated->setValidationStatus($validationRequestStatus);
                            $entityValidated->setModifier($this->getUser());
                            $entityValidated->setModificationTime(new \DateTimeImmutable('now'));
                            $em->persist($entityValidated);
                        }
                    }
                }

                // Dé-validation d'une propriété: on dévalide les relations à cette classe dans le même namespace
                if (in_array($statusId, [27, 28, 37])) {
                    $validatedChildPropertyAssociations = $propertyVersion->getProperty()->getChildPropertyAssociations()->filter(fn ($c) => $c->getNamespaceForVersion() == $propertyVersion->getNamespaceForVersion()
                        && !is_null($c->getValidationStatus())
                        && $c->getValidationStatus()->getId() == 26);
                    $validatedParentPropertyAssociations = $propertyVersion->getProperty()->getParentPropertyAssociations()->filter(fn ($c) => $c->getNamespaceForVersion() == $propertyVersion->getNamespaceForVersion()
                        && !is_null($c->getValidationStatus())
                        && $c->getValidationStatus()->getId() == 26);
                    $validatedSourceEntityAssociations = $propertyVersion->getProperty()->getSourceEntityAssociations()->filter(fn ($c) => $c->getNamespaceForVersion() == $propertyVersion->getNamespaceForVersion()
                        && !is_null($c->getValidationStatus())
                        && $c->getValidationStatus()->getId() == 26);
                    $validatedTargetEntityAssociations = $propertyVersion->getProperty()->getTargetEntityAssociations()->filter(fn ($c) => $c->getNamespaceForVersion() == $propertyVersion->getNamespaceForVersion()
                        && !is_null($c->getValidationStatus())
                        && $c->getValidationStatus()->getId() == 26);

                    $allValidatedEntities = [
                        $validatedChildPropertyAssociations,
                        $validatedParentPropertyAssociations,
                        $validatedSourceEntityAssociations,
                        $validatedTargetEntityAssociations,
                    ];

                    if (!empty($allValidatedEntities)) {
                        $this->addFlash('warning', 'The devalidation of this property has led to the devalidation of one or more relations or entities linked to this entity.');
                    }

                    $underRevisionStatus = $em->getRepository(SystemType::class)->findOneBy(['id' => 37]);
                    foreach ($allValidatedEntities as $validatedEntities) {
                        foreach ($validatedEntities as $entityValidated) {
                            $entityValidated->setValidationStatus($underRevisionStatus);
                            $entityValidated->setModifier($this->getUser());
                            $entityValidated->setModificationTime(new \DateTimeImmutable('now'));
                            $em->persist($entityValidated);
                        }
                    }
                }

                $em->persist($propertyVersion);

                $em->flush();

                if ($statusId == 27) {
                    return $this->redirectToRoute('property_edit', [
                        'id' => $propertyVersion->getProperty()->getId(),
                    ]);
                }

                return $this->redirectToRoute('property_show', [
                    'id' => $propertyVersion->getProperty()->getId(),
                ]);
            }
        }

        return $this->redirectToRoute('property_show', [
            'id' => $propertyVersion->getProperty()->getId(),
        ]);
    }

    #[Route(path: '/properties-tree')]
    public function getTreeAction(): Response
    {
        return $this->render('property/tree.html.twig');
    }

    /**
     * @return JsonResponse a Json formatted tree representation of Properties
     */
    #[Route(path: '/properties-tree/json', name: 'properties_tree_json', methods: ['GET'])]
    public function getTreeJson(PropertyRepository $propertyRepository): JsonResponse
    {
        $properties = $propertyRepository->findPropertiesTree();

        return new JsonResponse($properties[0]['json'], Response::HTTP_OK, [], true);
    }

    /**
     * @return JsonResponse a Json formatted legend for the Properties tree
     */
    #[Route(path: '/properties-tree-legend/json', name: 'properties_tree_legend_json', methods: ['GET'])]
    public function getTreeLegendJson(PropertyRepository $propertyRepository): JsonResponse
    {
        $legend = $propertyRepository->findPropertiesTreeLegend();

        return new JsonResponse($legend[0]['json']);
    }
}
