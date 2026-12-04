<?php

/**
 * Created by PhpStorm.
 * User: Djamel
 * Date: 23/06/2017
 * Time: 14:57.
 */

namespace App\Repository;

use App\Entity\OntoNamespace;
use App\Entity\Profile;
use App\Entity\Project;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Criteria;
use Doctrine\Common\Collections\Order;
use Doctrine\DBAL\DBALException;
use Doctrine\ORM\Query\ResultSetMappingBuilder;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

class NamespaceRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, OntoNamespace::class);
    }

    /**
     * @return array
     */
    public function findAllOrderedById()
    {
        $conn = $this->getEntityManager()
            ->getConnection();

        $sql = "WITH tw1 AS
                (
                  SELECT nsp.pk_namespace,
                     nsp.namespace_uri,
                     lbl.label,
                     nsp.modification_time
                  FROM che.namespace nsp
                LEFT JOIN che.label lbl ON nsp.pk_namespace = lbl.fk_namespace
                )
                SELECT pk_namespace AS id,
                   namespace_uri AS \"namespaceUri\",
                   STRING_AGG(label,'; ') labels,
                   modification_time AS \"modificationTime\"
                FROM tw1
                GROUP BY pk_namespace,
                     namespace_uri,
                     modification_time";

        $stmt = $conn->prepare($sql);
        $result = $stmt->executeQuery();

        return $result->fetchAllAssociative();
    }

    /**
     * @param Profile $profile the profile to be checked for association
     *
     * @return array
     */
    public function findAllNonAssociatedToProfileByProfileId(Profile $profile)
    {
        $conn = $this->getEntityManager()
            ->getConnection();

        $sql = 'SELECT pk_namespace AS id,
                       standard_label AS "standardLabel"
                FROM che.namespace
                WHERE pk_namespace NOT IN (
                    SELECT fk_top_level_namespace
                    FROM che.namespace
                    WHERE pk_namespace IN(SELECT * FROM che.get_all_references_namespaces_for_profile(:profile))
                    )
                AND is_top_level_namespace;';

        $stmt = $conn->prepare($sql);
        $stmt->bindValue('profile', $profile->getId());

        $result = $stmt->executeQuery();

        return $result->fetchAllAssociative();
    }

    /**
     * @param OntoNamespace $namespace the namespace to be checked for referenced namespace association
     *
     * @return array
     */
    public function findAllNonAssociatedToNamespaceByNamespaceId(OntoNamespace $namespace)
    {
        $conn = $this->getEntityManager()
            ->getConnection();

        $sql = 'SELECT pk_namespace AS id,
                       standard_label AS "standardLabel"
                FROM che.namespace
                WHERE pk_namespace NOT IN (
                    SELECT nsp.fk_top_level_namespace FROM che.asso_referenced_namespace ansp
                    JOIN che.namespace nsp ON ansp.fk_referenced_namespace = nsp.pk_namespace
                    WHERE ansp.fk_namespace = :namespace AND ansp.fk_referenced_namespace IS NOT NULL
                    )
                AND is_top_level_namespace;';

        $stmt = $conn->prepare($sql);
        $stmt->bindValue('namespace', $namespace->getId());
        $result = $stmt->executeQuery();

        return $result->fetchAllAssociative();
    }

    public function findAllowedOngoingNamespaceByUser($user)
    {
        return $this->createQueryBuilder('nsp')
            ->andWhere('nsp.isOngoing = :isOngoing')
            ->setParameter('isOngoing', true)
            ->join('nsp.projectForTopLevelNamespace', 'proj')
            ->addSelect('proj')
            ->join('proj.userProjectAssociations', 'upa')
            ->addSelect('upa')
            ->join('upa.user', 'user')
            ->addSelect('user')
            ->andWhere('user.id = :user')
            ->setParameter('user', $user)
            ->orderBy('nsp.id', \SortDirection::Descending);
        // ->getQuery()
        // ->execute();
    }

    // Pour le choix par défaut dans My current namepaces
    // // 1/ En 1er choix : le namespace ongoing du projet
    // // 2/ S'il n'existe pas, en 2nd choix : le namespace publié le plus récent
    // // 3/ S'il ne peut être déterminé : le premier namespace trouvé
    /**
     * @return OntoNamespace
     */
    public function findDefaultNamespaceForProject(Project $project)
    {
        $defaultNamespace = $this->createQueryBuilder('nsp')
            ->join('nsp.projectForTopLevelNamespace', 'proj')
            ->andWhere('proj.id = :pk_project')
            ->andWhere('nsp.isTopLevelNamespace = false')
            ->orderBy('nsp.isOngoing', \SortDirection::Descending)
            ->addOrderBy('nsp.creationTime', \SortDirection::Descending)
            ->setParameter('pk_project', $project->getId())
            ->getQuery()
            ->execute();

        return $defaultNamespace[0] ?? null;
    }

    /**
     * @return OntoNamespace[]
     */
    public function findAdditionalNamespacesForUser(User $user)
    {
        $additionalNamespaces = $this->createQueryBuilder('nsp')
            ->join('nsp.namespaceUserProjectAssociation', 'nupa')
            ->join('nupa.userProjectAssociation', 'upa')
            ->join('nupa.systemType', 'st')
            ->andWhere('upa.user = :user')
            ->andWhere('upa.project = :project')
            ->andWhere('st.id = 25')
            ->setParameter('user', $user)
            ->setParameter('project', $user->getCurrentActiveProject())
            ->getQuery()
            ->execute();

        return $additionalNamespaces;
    }

    /**
     * @return OntoNamespace[]
     */
    public function findAllActiveNamespacesForUser(User $user)
    {
        // Cas Projet public
        if ($user->getCurrentActiveProject()->getId() == 21) {
            $publicProjectNamespaces = $this->createQueryBuilder('nsp')
                ->join('nsp.projectAssociations', 'npa')
                ->andWhere('npa.project = :project')
                ->andWhere('npa.systemType = 17')
                ->setParameter('project', $user->getCurrentActiveProject())
                ->getQuery()
                ->execute();

            $publicProjectReferendedNamespaces = $this->createQueryBuilder('nsp')
                ->join('nsp.referencedVersion', 'nrv')
                ->andWhere('nrv in (:publicProjectNamespaces)')
                ->setParameter('publicProjectNamespaces', $publicProjectNamespaces)
                ->getQuery()
                ->execute();

            return array_merge($publicProjectNamespaces, $publicProjectReferendedNamespaces);
        }
        // Autre cas
        $rsm = new ResultSetMappingBuilder($this->getEntityManager());
        $rsm->addRootEntityFromClassMetadata(OntoNamespace::class, 'ns');

        $sql = '  SELECT ns.* FROM che.namespace ns
                      LEFT JOIN che.asso_entity_to_user_project aseup ON aseup.fk_namespace = ns.pk_namespace
                      WHERE aseup.fk_system_type = 25
                      AND aseup.fk_associate_user_to_project = (SELECT pk_associate_user_to_project
                                                                FROM che.associate_user_to_project
                                                                WHERE fk_user = :id_user AND fk_project = :id_project)
                        --+ All references namespaces from active namespaces
                      UNION
                      SELECT ns2.* FROM che.namespace ns2
                      WHERE ns2.pk_namespace IN (SELECT fk_referenced_namespace FROM che.asso_referenced_namespace WHERE fk_namespace IN(
                        SELECT ns3.pk_namespace FROM che.namespace ns3
                        LEFT JOIN che.asso_entity_to_user_project aseup2 ON aseup2.fk_namespace = ns3.pk_namespace
                        WHERE aseup2.fk_system_type = 25
                        AND aseup2.fk_associate_user_to_project = (SELECT pk_associate_user_to_project
                                                                  FROM che.associate_user_to_project
                                                                  WHERE fk_user = :id_user AND fk_project = :id_project)
                      ))
                      ';

        $query = $this->getEntityManager()->createNativeQuery($sql, $rsm);
        $query->setParameter('id_user', $user->getId());
        $query->setParameter('id_project', $user->getCurrentActiveProject()->getId());

        return $query->getResult();
    }

    /**
     * @return OntoNamespace[]
     */
    public function findActiveNamespacesWithoutReferencesForUser(User $user)
    {
        // Cas Projet public
        if ($user->getCurrentActiveProject()->getId() == 21) {
            $publicProjectNamespaces = $this->createQueryBuilder('nsp')
                ->join('nsp.projectAssociations', 'npa')
                ->andWhere('npa.project = :project')
                ->andWhere('npa.systemType = 17')
                ->setParameter('project', $user->getCurrentActiveProject())
                ->getQuery()
                ->execute();

            $publicProjectReferendedNamespaces = $this->createQueryBuilder('nsp')
                ->join('nsp.referencedVersion', 'nrv')
                ->andWhere('nrv in (:publicProjectNamespaces)')
                ->setParameter('publicProjectNamespaces', $publicProjectNamespaces)
                ->getQuery()
                ->execute();

            return array_merge($publicProjectNamespaces, $publicProjectReferendedNamespaces);
        }
        // Autre cas
        $rsm = new ResultSetMappingBuilder($this->getEntityManager());
        $rsm->addRootEntityFromClassMetadata(OntoNamespace::class, 'ns');

        $sql = '  SELECT ns.* FROM che.namespace ns
                      LEFT JOIN che.asso_entity_to_user_project aseup ON aseup.fk_namespace = ns.pk_namespace
                      WHERE aseup.fk_system_type = 25
                      AND aseup.fk_associate_user_to_project = (SELECT pk_associate_user_to_project
                                                                FROM che.associate_user_to_project
                                                                WHERE fk_user = :id_user AND fk_project = :id_project)
                      ';

        $query = $this->getEntityManager()->createNativeQuery($sql, $rsm);
        $query->setParameter('id_user', $user->getId());
        $query->setParameter('id_project', $user->getCurrentActiveProject()->getId());

        return $query->getResult();
    }

    /**
     * @return array
     */
    public function findNamespacesGraph(OntoNamespace $namespace)
    {
        $conn = $this->getEntityManager()
            ->getConnection();

        $sql = 'SELECT get_webvowl_json_for_namespace AS json FROM che.get_webvowl_json_for_namespace(:namespace)';

        $stmt = $conn->prepare($sql);
        $stmt->bindValue('namespace', $namespace->getId());
        $result = $stmt->executeQuery();

        return $result->fetchAllAssociative();
    }

    /**
     * @return array
     */
    public function findNamespacesInPublicProject()
    {
        $conn = $this->getEntityManager()
            ->getConnection();

        $sql = 'SELECT  nsp.pk_namespace AS id,
                        nsp.standard_label AS "standardLabel",
                        aspro.pk_associates_project AS "associationId"
                FROM che.namespace nsp
                JOIN che.associates_project aspro ON nsp.pk_namespace = aspro.fk_namespace
                WHERE aspro.fk_project = 21 AND aspro.fk_system_type = 17;';

        $stmt = $conn->prepare($sql);
        $result = $stmt->executeQuery();

        return $result->fetchAllAssociative();
    }

    /**
     * @return array un tableau d'espaces de noms associés au projet pour l'owl:imports API
     */
    public function findApiNamespacesProject(Project $project)
    {
        $conn = $this->getEntityManager()
            ->getConnection();

        $sql = "SELECT
                    nsp.pk_namespace AS id,
                    nsp.standard_label AS \"standardLabel\",
                    aspro.pk_associates_project AS \"associationId\",
                    json_agg(json_build_object(
                        'id', nsp_ref.pk_namespace::text,
                        'label', nsp_ref.standard_label::text
                    )) AS \"namespacesReferenced\"
                FROM che.namespace nsp
                JOIN che.associates_project aspro ON nsp.pk_namespace = aspro.fk_namespace
                JOIN che.namespace nsp_ref ON nsp_ref.pk_namespace IN (
                    SELECT pk_namespace
                    FROM che.get_all_references_namespaces_for_namespace(nsp.pk_namespace)
                    WHERE pk_namespace <> nsp.pk_namespace
                )
                WHERE aspro.fk_project = :id_project
                    AND aspro.fk_system_type = 38
                GROUP BY nsp.pk_namespace, nsp.standard_label, aspro.pk_associates_project";

        $stmt = $conn->prepare($sql);
        $stmt->bindValue('id_project', $project->getId());
        $result = $stmt->executeQuery();

        return $result->fetchAllAssociative();
    }

    /**
     * @return array
     */
    public function findActiveNamespacesInPublicProject()
    {
        $publicProjectNamespaces = $this->createQueryBuilder('nsp')
            ->join('nsp.projectAssociations', 'npa')
            ->join('npa.project', 'p')
            ->andWhere('p.id = 21')
            ->andWhere('npa.systemType = 17')
            ->getQuery()
            ->execute();

        return $publicProjectNamespaces;
    }

    /**
     * @return QueryBuilder to create the query for the list of namespaces available for association with public project
     */
    public function findAvailableNamespacesForPublicProjectAssociation()
    {
        $em = $this->getEntityManager();
        // $subQueryBuilder = $em->getRepository(ProjectAssociation::class)->createQueryBuilder('exnsp');
        $subQueryBuilder = $this->getEntityManager()->createQueryBuilder();
        $subQuery = $subQueryBuilder
            ->select(['nspt.id'])
            ->from('App\Entity\ProjectAssociation', 'exnsp')
            ->join('exnsp.namespace', 'nspt')
            ->where('exnsp.systemType = 17')
            ->andWhere('exnsp.project = 21')
            ->getQuery()
            ->getArrayResult()
        ;

        $queryBuilder = $em->getRepository(OntoNamespace::class)->createQueryBuilder('nsp');

        return $queryBuilder->select('nsp')
            ->where(
                $queryBuilder->expr()->notIn(
                    'nsp.id',
                    ':subQuery'
                )
            )
            ->setParameter('subQuery', $subQuery);
    }

    /**
     * @param $lang      string the language iso code
     * @param $namespace int the ID of the namespace
     *
     * @return array
     */
    public function findClassesAndPropertiesByNamespaceIdApi($lang, $namespace)
    {
        $conn = $this->getEntityManager()
            ->getConnection();

        $sql = 'SELECT result::text FROM api.get_export_namespace_owl(:lang, :namespace) as result;';

        $stmt = $conn->prepare($sql);
        $stmt->bindValue('lang', $lang);
        $stmt->bindValue('namespace', $namespace);
        $result = $stmt->executeQuery();

        return $result->fetchAllAssociative();
    }

    /**
     * @param $lang      string the language iso code
     * @param $namespace int the ID of the namespace
     *
     * @return array
     */
    public function findClassesAndPropertiesByNamespaceIdApiWisski($lang, $namespace)
    {
        $conn = $this->getEntityManager()
            ->getConnection();

        $sql = 'SELECT result::text FROM api.get_export_namespace_owl_wisski(:lang, :namespace) as result;';

        $stmt = $conn->prepare($sql);
        $stmt->bindValue('lang', $lang);
        $stmt->bindValue('namespace', $namespace);
        $result = $stmt->executeQuery();

        return $result->fetchAllAssociative();
    }

    /**
     * @param $lang      string the language iso code
     * @param $namespace int the ID of the namespace
     *
     * @return array
     */
    public function findClassesAndPropertiesByNamespaceIdApiRdfs($lang, $namespace, $withInverseProperties = 0, $withSpecificUri = 0)
    {
        $conn = $this->getEntityManager()
            ->getConnection();

        // $sql = "SELECT result::text FROM api.get_xml_rdfs_classes_and_properties_for_namespace(:lang, :namespace) as result;";
        $sql = 'SELECT result::text FROM api.get_export_namespace_rdfs(:lang, :namespace, :withInverseProperties, :withSpecificUri) as result;';

        $stmt = $conn->prepare($sql);
        $stmt->bindValue('lang', $lang);
        $stmt->bindValue('namespace', $namespace);
        $stmt->bindValue('withInverseProperties', $withInverseProperties ? 'true' : 'false');
        $stmt->bindValue('withSpecificUri', $withSpecificUri ? 'true' : 'false');
        $result = $stmt->executeQuery();

        return $result->fetchAllAssociative();
    }

    /**
     * @return array - An array with namespace keys
     *
     * @throws DBALException
     */
    public function findPublicProjectNamespacesId()
    {
        $conn = $this->getEntityManager()->getConnection();

        $sql = 'WITH publicNamespacesId AS(
	                SELECT fk_namespace
                    FROM che.associates_project
                    WHERE fk_system_type = 17
                    UNION
                    SELECT pk_namespace AS fk_namespace
                    FROM che.namespace
                    WHERE pk_namespace = 4
                )
                SELECT fk_namespace
                FROM publicNamespacesId
                UNION
                SELECT fk_referenced_namespace AS fk_namespace
                FROM che.asso_referenced_namespace
                WHERE fk_namespace IN(  SELECT fk_namespace
                                        FROM publicNamespacesId);';

        $stmt = $conn->prepare($sql);
        $result = $stmt->executeQuery();

        return $result->fetchFirstColumn();
    }

    /**
     * @return array - An array with namespace keys
     *
     * @throws DBALException
     */
    public function findNamespacesIdByUser(User $user)
    {
        $conn = $this->getEntityManager()->getConnection();

        $sql = 'WITH selectionNamespacesId AS(
	                SELECT eupa.fk_namespace
	                FROM che.admin_user us
	                LEFT JOIN che.associate_user_to_project upa ON upa.fk_project = us.fk_current_active_project AND upa.fk_user = us.pk_user
                    LEFT JOIN che.asso_entity_to_user_project eupa ON eupa.fk_associate_user_to_project = upa.pk_associate_user_to_project
	                WHERE us.pk_user = :userId
	                AND eupa.fk_namespace IS NOT NULL
	                AND eupa.fk_system_type = 25
                    UNION
                    SELECT pk_namespace AS fk_namespace
                    FROM che.namespace
                    WHERE pk_namespace = 4
                )
                SELECT fk_namespace
                FROM selectionNamespacesId
                UNION
                SELECT fk_referenced_namespace AS fk_namespace
                FROM che.asso_referenced_namespace
                WHERE fk_namespace IN (SELECT fk_namespace FROM selectionNamespacesId)
                UNION
                SELECT DISTINCT pk_namespace AS fk_namespace
                FROM che.namespace,
                selectionNamespacesId s
                WHERE pk_namespace IN (SELECT pk_namespace FROM che.get_all_references_namespaces_for_namespace(s.fk_namespace));';

        $stmt = $conn->prepare($sql);
        $stmt->bindValue('userId', $user->getId());
        $result = $stmt->executeQuery();

        return $result->fetchFirstColumn();
    }

    /**
     * @param array $namespacesId - An array with namespace keys
     *
     * @return \Doctrine\ORM\Query
     */
    private function createQueryBuilderNamespacesByNamespacesId(array $namespacesId)
    {
        return $this->createQueryBuilder('namespace')
            ->where('namespace.id IN (:namespacesId)')
            ->setParameter('namespacesId', $namespacesId)
            ->getQuery();
    }

    /**
     * @param array $namespacesId - An array with namespace keys
     *
     * @return OntoNamespace[]
     */
    public function findNamespacesByNamespacesId(array $namespacesId)
    {
        $namespaces = $this->createQueryBuilderNamespacesByNamespacesId($namespacesId)->execute();

        return $namespaces;
    }

    /**
     * @return int - the new published namespace id
     *
     * @throws DBALException
     */
    public function publishNamespace(OntoNamespace $namespace)
    {
        $conn = $this->getEntityManager()->getConnection();

        $sql = 'SELECT che.publish_namespace(:namespaceId);';

        $stmt = $conn->prepare($sql);
        $stmt->bindValue('namespaceId', $namespace->getId());
        $result = $stmt->executeQuery();

        return $result->fetchOne();
    }

    /**
     * @return bool true if the ongoing namespace is different from the latest namespace with same root or if there is no other version
     *
     * @throws DBALException
     */
    public function checkNamespaceChange(OntoNamespace $namespace)
    {
        $change = false;
        $criteria = new Criteria(
            null,
            ['id' => Order::Descending],
            accessRawFieldValues: true
        );
        if (count($namespace->getTopLevelNamespace()->getChildVersions()) <= 1) {
            $change = true;
        } else {
            $latestNamespace = $namespace->getTopLevelNamespace()->getChildVersions()->matching($criteria)->first();

            $conn = $this->getEntityManager()->getConnection();
            $sqlOngoing = "SELECT encode(
                                digest(
                                       (SELECT array_agg(nsa)::text[]
                                        FROM (SELECT row(R.*)::text AS nsa
                                              FROM (
                                                    SELECT cls.fk_class, standard_label, clslb.label, clslb.language_iso_code, clstp.text_property, clstp.language_iso_code, subcl.is_parent_class, ea.fk_target_class
                                                    FROM che.class_version cls
                                                    JOIN che.label clslb ON cls.fk_class = clslb.fk_class AND clslb.fk_namespace_for_version = cls.fk_namespace_for_version
                                                    JOIN che.text_property clstp ON cls.fk_class = clstp.fk_class AND clstp.fk_namespace_for_version = cls.fk_namespace_for_version
                                                    LEFT JOIN che.is_subclass_of subcl ON cls.fk_class = subcl.is_child_class AND subcl.fk_namespace_for_version = cls.fk_namespace_for_version
                                                    LEFT JOIN che.entity_association ea ON cls.fk_class = ea.fk_source_class AND ea.fk_namespace_for_version = cls.fk_namespace_for_version
                                                    WHERE cls.fk_namespace_for_version = :namespaceId AND cls.validation_status = 26
                                                    UNION
                                                    SELECT prp.fk_property, standard_label, prplb.label, prplb.language_iso_code, prptp.text_property, prptp.language_iso_code, subcl.is_parent_property, ea.fk_target_property
                                                    FROM che.property_version prp
                                                    JOIN che.label prplb ON prp.fk_property = prplb.fk_property AND prplb.fk_namespace_for_version = prp.fk_namespace_for_version
                                                    JOIN che.text_property prptp ON prp.fk_property = prptp.fk_property AND prptp.fk_namespace_for_version = prp.fk_namespace_for_version
                                                    LEFT JOIN che.is_subproperty_of subcl ON prp.fk_property = subcl.is_child_property AND subcl.fk_namespace_for_version = prp.fk_namespace_for_version
                                                    LEFT JOIN che.entity_association ea ON prp.fk_property = ea.fk_source_property AND ea.fk_namespace_for_version = prp.fk_namespace_for_version
                                                    WHERE prp.fk_namespace_for_version = :namespaceId AND prp.validation_status = 26
                                              )R
                                             )alias
                                       )::text
                                , 'sha256')
                               , 'hex');";
            $stmt = $conn->prepare($sqlOngoing);
            $stmt->bindValue('namespaceId', $namespace->getId());
            $result = $stmt->executeQuery();

            $hashOngoing = $result->fetchOne();

            $sqlLatest = "SELECT encode(
                                digest(
                                       (SELECT array_agg(nsa)::text[]
                                        FROM (SELECT row(R.*)::text AS nsa
                                              FROM (
                                                    SELECT cls.fk_class, standard_label, clslb.label, clslb.language_iso_code, clstp.text_property, clstp.language_iso_code, subcl.is_parent_class, ea.fk_target_class
                                                    FROM che.class_version cls
                                                    JOIN che.label clslb ON cls.fk_class = clslb.fk_class AND clslb.fk_namespace_for_version = cls.fk_namespace_for_version
                                                    JOIN che.text_property clstp ON cls.fk_class = clstp.fk_class AND clstp.fk_namespace_for_version = cls.fk_namespace_for_version
                                                    LEFT JOIN che.is_subclass_of subcl ON cls.fk_class = subcl.is_child_class AND subcl.fk_namespace_for_version = cls.fk_namespace_for_version
                                                    LEFT JOIN che.entity_association ea ON cls.fk_class = ea.fk_source_class AND ea.fk_namespace_for_version = cls.fk_namespace_for_version
                                                    WHERE cls.fk_namespace_for_version = :namespaceId
                                                    UNION
                                                    SELECT prp.fk_property, standard_label, prplb.label, prplb.language_iso_code, prptp.text_property, prptp.language_iso_code, subcl.is_parent_property, ea.fk_target_property
                                                    FROM che.property_version prp
                                                    JOIN che.label prplb ON prp.fk_property = prplb.fk_property AND prplb.fk_namespace_for_version = prp.fk_namespace_for_version
                                                    JOIN che.text_property prptp ON prp.fk_property = prptp.fk_property AND prptp.fk_namespace_for_version = prp.fk_namespace_for_version
                                                    LEFT JOIN che.is_subproperty_of subcl ON prp.fk_property = subcl.is_child_property AND subcl.fk_namespace_for_version = prp.fk_namespace_for_version
                                                    LEFT JOIN che.entity_association ea ON prp.fk_property = ea.fk_source_property AND ea.fk_namespace_for_version = prp.fk_namespace_for_version
                                                    WHERE prp.fk_namespace_for_version = :namespaceId
                                              )R
                                             )alias
                                       )::text
                                , 'sha256')
                               , 'hex');";
            $stmt = $conn->prepare($sqlLatest);
            $stmt->bindValue('namespaceId', $latestNamespace->getId());
            $result = $stmt->executeQuery();

            $hashLatest = $result->fetchOne();

            if ($hashOngoing != $hashLatest) {
                $change = true;
            }
        }

        return $change;
    }

    /**
     * @return ArrayCollection
     *
     * @throws DBALException
     */
    public function findEntity($name, $identifierInNamespace)
    {
        $conn = $this->getEntityManager()->getConnection();

        $sql = "SELECT entity.entity_id, entity.entity_type
                FROM (
                    SELECT pk_class AS entity_id, clsv.fk_namespace_for_version AS namespace_id, 'class' AS entity_type
                    FROM che.class cls
                    LEFT JOIN che.class_version clsv ON cls.pk_class = clsv.fk_class
                    WHERE cls.identifier_in_namespace = :identifier
                    UNION
                    SELECT pk_property AS entity_id, prpv.fk_namespace_for_version AS namespace_id, 'property' AS entity_type
                    FROM che.property prp
                    LEFT JOIN che.property_version prpv ON prp.pk_property = prpv.fk_property
                    WHERE prp.identifier_in_namespace = :identifier
                ) AS entity
                JOIN che.namespace nsp ON entity.namespace_id = nsp.pk_namespace
                JOIN che.namespace root_nsp ON nsp.fk_top_level_namespace = root_nsp.pk_namespace
                WHERE root_nsp.namespace_uri = 'https://ontome.net/ns/' || :name || '/';";

        $stmt = $conn->prepare($sql);
        $stmt->bindValue('identifier', $identifierInNamespace);
        $stmt->bindValue('name', $name);
        $result = $stmt->executeQuery();

        return $result->fetchAllAssociative();
    }
}
