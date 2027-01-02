<?php
namespace tracky\controller;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class AboutController extends AbstractController
{
    #[Route("/about", name: "about_page")]
    public function getPage(): Response
    {
        return $this->render("about.twig", [
            "version" => $_ENV["APP_VERSION"] ?? null,
            "commit" => $_ENV["APP_GIT_COMMIT"] ?? null
        ]);
    }

    #[Route("/api/about", name: "about_json")]
    public function getJson(): Response
    {
        return $this->json([
            "version" => $_ENV["APP_VERSION"] ?? null,
            "commit" => $_ENV["APP_GIT_COMMIT"] ?? null
        ]);
    }
}
