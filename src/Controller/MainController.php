<?php

/**
 * Created by PhpStorm.
 * User: Djamel
 * Date: 10/04/2017
 * Time: 11:08.
 */

namespace App\Controller;

use App\Repository\LabelRepository;
use App\Repository\NamespaceRepository;
use App\Repository\TextPropertyRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class MainController extends AbstractController
{
    public function homepageAction(): Response
    {
        return $this->render('main/homepage.html.twig');
    }

    #[Route(path: '/terms-of-service')]
    public function legalNoticeAction(): Response
    {
        return $this->render('main/legalNotice.html.twig');
    }

    #[Route(path: '/the-data-for-history-consortium')]
    public function projectDescriptionAction(): Response
    {
        return $this->render('main/projectDescription.html.twig');
    }

    /**
     * @param string $query
     */
    #[Route(path: '/search')]
    #[Route(path: '/search/')]
    #[Route(path: '/search/{query}', name: 'search_query')]
    public function searchAction(string $query = '', ?TextPropertyRepository $textPropertyRepository = null, ?LabelRepository $labelRepository = null): Response
    {
        // Sécurité anti-injection SQL...
        $query_sanitized = filter_var($query, FILTER_SANITIZE_STRING);

        // Retrouver les txtp & labels correspondants à la recherche
        $resultatTxtp = $textPropertyRepository->findByFullTextSearch($query_sanitized);
        $resultatLbl = $labelRepository->findByFullTextSearch($query_sanitized);

        // Retrouver les termes qui ont été réellement comparées (pour information à l'utilisateur)
        $whatSearch = $textPropertyRepository->findWhatSearch($query_sanitized);
        $arrayLexemes = [];
        foreach ($whatSearch as $wordSearch) {
            foreach ($wordSearch as $word) {
                if ($word != '') {
                    $arrayLexemes[] = $word;
                }
            }
        }

        return $this->render('main/search.html.twig', ['query' => $query_sanitized, 'resultatTxtp' => $resultatTxtp, 'resultatLbl' => $resultatLbl, 'lexemes' => $arrayLexemes]);
    }

    /**
     * @param string $name
     * @param string $identifierInNamespace
     */
    #[Route(path: '/ns/{name}/{identifierInNamespace}')]
    public function redirectUriAction(string $name, string $identifierInNamespace, NamespaceRepository $namespaceRepository): RedirectResponse
    {
        // Sécurité anti-injection SQL...
        $name = filter_var($name, FILTER_SANITIZE_STRING);
        $identifierInNamespace = filter_var($identifierInNamespace, FILTER_SANITIZE_STRING);

        $entity = $namespaceRepository->findEntity($name, $identifierInNamespace);

        if (count($entity) == 0 && substr($identifierInNamespace, -1) === 'i') {
            // L'identifier n'a pas été retrouvé mais il se peut que ça soit l'identifiant d'une propriété inverse
            $identifierInNamespace = substr($identifierInNamespace, 0, -1); // Retire le i
            $entity = $namespaceRepository->findEntity($name, $identifierInNamespace);
        }

        if (count($entity) == 0) {
            // Rien n'a été trouvé
            $this->addFlash('warning', 'URI ontome.net/ns/'.$name.'/'.$identifierInNamespace.' is not valid');

            return $this->redirectToRoute('home');
        }

        return $this->redirectToRoute($entity[0]['entity_type'].'_show', [
            'id' => $entity[0]['entity_id'],
        ]);
    }
}
