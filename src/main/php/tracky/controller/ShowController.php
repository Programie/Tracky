<?php
namespace tracky\controller;

use DateInterval;
use Doctrine\ORM\EntityManagerInterface;
use Exception;
use RuntimeException;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use tracky\datetime\DateTime;
use tracky\episoderange\EpisodeRanges;
use tracky\ImageFetcher;
use tracky\model\Episode;
use tracky\model\Season;
use tracky\model\Show;
use tracky\model\View;
use tracky\orm\ShowRepository;
use tracky\orm\ViewRepository;
use tracky\settings\SettingName;
use tracky\settings\UserSettings;
use tracky\ViewType;
use tracky\WatchedEpisode;
use tracky\watchstats\WatchStatsProvider;

class ShowController extends AbstractController
{
    public function __construct(
        private readonly ShowRepository $showRepository,
        private readonly ViewRepository $viewRepository
    )
    {
    }

    #[Route("/shows/{show}.jpg", name: "shows_show_image")]
    public function getShowImage(Show $show, ImageFetcher $imageFetcher): Response
    {
        return $this->returnImage($show, $imageFetcher);
    }

    #[Route("/shows/{show}/seasons/{seasonNumber}.jpg", name: "shows_season_image")]
    public function getSeasonImage(Show $show, int $seasonNumber, ImageFetcher $imageFetcher): Response
    {
        $season = $show->getSeason($seasonNumber);
        if ($season === null) {
            throw new NotFoundHttpException("Season not found");
        }

        return $this->returnImage($season, $imageFetcher);
    }

    #[Route("/shows/{show}/seasons/{seasonNumber}/episodes/{episodeNumber}.jpg", name: "shows_episode_image")]
    public function getEpisodeImage(Show $show, int $seasonNumber, int $episodeNumber, ImageFetcher $imageFetcher): Response
    {
        $season = $show->getSeason($seasonNumber);
        if ($season === null) {
            throw new NotFoundHttpException("Season not found");
        }

        $episode = $season->getEpisode($episodeNumber);
        if ($episode === null) {
            throw new NotFoundHttpException("Episode not found");
        }

        return $this->returnImage($episode, $imageFetcher);
    }

    #[Route("/shows", name: "shows_page")]
    public function getShowsPage(): Response
    {
        return $this->render("shows/shows.twig", [
            "shows" => $this->showRepository->findAllWithEpisodes(),
            "hideShows" => $this->getSettings()->getOptionValue(SettingName::HIDE_SHOWS),
        ]);
    }

    #[Route("/shows/{show}", name: "shows_show_page", methods: ["GET"])]
    public function getShowOverviewPage(Show $show): Response
    {
        return $this->redirectToRoute("shows_seasons_page", ["show" => $show->getId()]);
    }

    #[Route("/shows/{show}", name: "shows_show_remove_action", methods: ["DELETE"])]
    #[IsGranted("IS_AUTHENTICATED")]
    public function removeShow(Show $show, ViewRepository $viewRepository, EntityManagerInterface $entityManager): Response
    {
        // Make sure no episode view exists for this show
        foreach ($show->getSeasons() as $season) {
            foreach ($season->getEpisodes() as $episode) {
                if ($viewRepository->count(["item" => $episode->getId()], type: ViewType::EPISODE)) {
                    return $this->json([
                        "error" => "view-exists"
                    ], 409);
                }
            }
        }

        $entityManager->remove($show);
        $entityManager->flush();

        return new Response("Show removed from database");
    }

    #[Route("/shows/{show}/seasons", name: "shows_seasons_page")]
    public function getSeasonsPage(int $show): Response
    {
        return $this->render("shows/seasons.twig", [
            "show" => $this->showRepository->findByIdWithEpisodes($show)
        ]);
    }

    #[Route("/shows/{show}/all-episodes", name: "shows_all_episodes_page")]
    public function getAllEpisodesPage(int $show, WatchStatsProvider $watchStatsProvider, Request $request): Response
    {
        $user = $this->getUser();
        $show = $this->showRepository->findByIdWithEpisodes($show);

        $filter = $request->query->getString("filter");
        $episodeRange = EpisodeRanges::fromString($request->query->getString("range"));

        $filters = [
            "all" => fn() => $show->getAllEpisodes($episodeRange),
            "random" => fn() => $show->getRandomEpisodes($this->getSettings()->getOptionValue(SettingName::SHOWS_MAX_EPISODES), $episodeRange)
        ];

        if ($user !== null) {
            $filters = array_merge($filters, [
                "latest-watched" => fn() => array_map(fn(WatchedEpisode $item) => $item->episode, $show->getLatestOrLeastRecentlyWatchedEpisodes($watchStatsProvider, $this->getSettings()->getOptionValue(SettingName::SHOWS_MAX_EPISODES), false, $episodeRange)),
                "least-recently-watched" => fn() => array_map(fn(WatchedEpisode $item) => $item->episode, $show->getLatestOrLeastRecentlyWatchedEpisodes($watchStatsProvider, $this->getSettings()->getOptionValue(SettingName::SHOWS_MAX_EPISODES), true, $episodeRange)),
                "most-watched" => fn() => array_map(fn(WatchedEpisode $item) => $item->episode, $show->getMostOrLeastWatchedEpisodes($watchStatsProvider, $this->getSettings()->getOptionValue(SettingName::SHOWS_MAX_EPISODES), false, $episodeRange)),
                "least-watched" => fn() => array_map(fn(WatchedEpisode $item) => $item->episode, $show->getMostOrLeastWatchedEpisodes($watchStatsProvider, $this->getSettings()->getOptionValue(SettingName::SHOWS_MAX_EPISODES), true, $episodeRange)),
                "unwatched" => fn() => $show->getUnwatchedEpisodes($watchStatsProvider, $episodeRange)
            ]);
        }

        if (!isset($filters[$filter])) {
            $filter = "all";
        }

        return $this->render("shows/episodes.twig", [
            "show" => $show,
            "episodes" => $filters[$filter](),
            "filters" => array_keys($filters),
            "activeFilter" => $filter,
            "range" => $episodeRange !== null ? $episodeRange->toString() : ""
        ]);
    }

    #[Route("/shows/{show}/views", name: "shows_add_view_action", methods: ["POST"])]
    #[IsGranted("IS_AUTHENTICATED")]
    public function addShowView(Show $show, Request $request, EntityManagerInterface $entityManager): Response
    {
        try {
            $dateTime = new DateTime($request->getPayload()->get("timestamp"));
        } catch (Exception) {
            throw new BadRequestException("Invalid payload");
        }

        $episodes = $show->getAllEpisodes();
        if (!is_array($episodes)) {
            $episodes = iterator_to_array($episodes);
        }

        foreach (array_reverse($episodes) as $episode) {
            $view = new View;
            $view->setItem($episode);
            $view->setUser($this->getUser());
            $view->setDateTime(clone $dateTime);
            $view->setType(ViewType::EPISODE);

            $entityManager->persist($view);

            $runtime = $episode->getRuntime();
            if ($runtime !== null && $runtime > 0) {
                $dateTime->sub(new DateInterval(sprintf("PT%dM", $runtime)));
            }
        }

        $entityManager->flush();

        return new Response("Show views added to database");
    }

    #[Route("/shows/{show}/views/all", name: "shows_remove_view_action", methods: ["DELETE"])]
    #[IsGranted("IS_AUTHENTICATED")]
    public function removeShowViews(Show $show, ViewRepository $viewRepository, EntityManagerInterface $entityManager): Response
    {
        $episodeIds = [];

        foreach ($show->getAllEpisodes() as $episode) {
            $episodeIds[] = $episode->getId();
        }

        $views = $viewRepository->findByItemIds($episodeIds, ["user" => $this->getUser()->getId(), "type" => ViewType::EPISODE->value]);

        foreach ($views as $view) {
            $entityManager->remove($view);
        }

        $entityManager->flush();

        return new Response("Show views removed from database");
    }

    #[Route("/shows/{show}/seasons/{number}", name: "shows_season_page")]
    public function getSeasonPage(Show $show, int $number): Response
    {
        $season = $show->getSeason($number);
        if ($season === null) {
            throw new NotFoundHttpException("Season not found!");
        }

        return $this->render("shows/season.twig", [
            "show" => $show,
            "season" => $season,
            "seasons" => $show->getSeasons()
        ]);
    }

    #[Route("/shows/{show}/seasons/{seasonNumber}/views", name: "shows_add_season_view_action", methods: ["POST"])]
    #[IsGranted("IS_AUTHENTICATED")]
    public function addSeasonView(Show $show, int $seasonNumber, Request $request, EntityManagerInterface $entityManager): Response
    {
        $season = $show->getSeason($seasonNumber);
        if ($season === null) {
            throw new NotFoundHttpException("Season not found");
        }

        try {
            $dateTime = new DateTime($request->getPayload()->get("timestamp"));
        } catch (Exception) {
            throw new BadRequestException("Invalid payload");
        }

        $episodes = $season->getEpisodes();
        if (!is_array($episodes)) {
            $episodes = iterator_to_array($episodes);
        }

        foreach (array_reverse($episodes) as $episode) {
            $view = new View;
            $view->setItem($episode);
            $view->setUser($this->getUser());
            $view->setDateTime(clone $dateTime);
            $view->setType(ViewType::EPISODE);

            $entityManager->persist($view);

            $runtime = $episode->getRuntime();
            if ($runtime !== null && $runtime > 0) {
                $dateTime->sub(new DateInterval(sprintf("PT%dM", $runtime)));
            }
        }

        $entityManager->flush();

        return new Response("Season views added to database");
    }

    #[Route("/shows/{show}/seasons/{seasonNumber}/views/all", name: "shows_remove_season_view_action", methods: ["DELETE"])]
    #[IsGranted("IS_AUTHENTICATED")]
    public function removeViewsBySeason(Show $show, int $seasonNumber, ViewRepository $viewRepository, EntityManagerInterface $entityManager): Response
    {
        $season = $show->getSeason($seasonNumber);
        if ($season === null) {
            throw new NotFoundHttpException("Season not found");
        }

        foreach ($season->getEpisodes() as $episode) {
            $this->removeViewsByEpisode($show, $seasonNumber, $episode->getNumber(), $viewRepository, $entityManager);
        }

        return new Response("Season views removed from database");
    }

    #[Route("/shows/{show}/seasons/{seasonNumber}/episodes/{episodeNumber}/views", name: "shows_add_episode_view_action", methods: ["POST"])]
    #[IsGranted("IS_AUTHENTICATED")]
    public function addView(
        Show $show,
        int $seasonNumber,
        int $episodeNumber,
        Request $request,
        EntityManagerInterface $entityManager,
        WatchStatsProvider $watchStatsProvider
    ): Response
    {
        $season = $show->getSeason($seasonNumber);
        if ($season === null) {
            throw new NotFoundHttpException("Season not found");
        }

        $episode = $season->getEpisode($episodeNumber);
        if ($episode === null) {
            throw new NotFoundHttpException("Episode not found");
        }

        try {
            $dateTime = new DateTime($request->getPayload()->get("timestamp"));
        } catch (Exception) {
            throw new BadRequestException("Invalid payload");
        }

        $view = new View;
        $view->setItem($episode);
        $view->setUser($this->getUser());
        $view->setDateTime($dateTime);
        $view->setType(ViewType::EPISODE);

        $entityManager->persist($view);
        $entityManager->flush();

        return $this->render("components/view-last-watched.twig", [
            "type" => "episode",
            "item" => $episode,
            "watchStatsProvider" => $watchStatsProvider,
        ]);
    }

    #[Route("/shows/{show}/seasons/{seasonNumber}/episodes/{episodeNumber}/views/all", name: "shows_remove_episode_view_action", methods: ["DELETE"])]
    #[IsGranted("IS_AUTHENTICATED")]
    public function removeViewsByEpisode(Show $show, int $seasonNumber, int $episodeNumber, ViewRepository $viewRepository, EntityManagerInterface $entityManager): Response
    {
        $season = $show->getSeason($seasonNumber);
        if ($season === null) {
            throw new NotFoundHttpException("Season not found");
        }

        $episode = $season->getEpisode($episodeNumber);
        if ($episode === null) {
            throw new NotFoundHttpException("Episode not found");
        }

        $views = $viewRepository->findBy(["item" => $episode->getId(), "user" => $this->getUser(), "type" => ViewType::EPISODE->value]);

        foreach ($views as $view) {
            $entityManager->remove($view);
        }

        $entityManager->flush();

        return new Response("Views removed from database");
    }

    #[Route("/shows/{show}/seasons/{seasonNumber}/episodes/{episodeNumber}/views/{entryId}", name: "shows_remove_episode_view_by_id_action", methods: ["DELETE"])]
    #[IsGranted("IS_AUTHENTICATED")]
    public function removeViewById(Show $show, int $seasonNumber, int $episodeNumber, int $entryId, EntityManagerInterface $entityManager): Response
    {
        $season = $show->getSeason($seasonNumber);
        if ($season === null) {
            throw new NotFoundHttpException("Season not found");
        }

        $episode = $season->getEpisode($episodeNumber);
        if ($episode === null) {
            throw new NotFoundHttpException("Episode not found");
        }

        $view = $this->viewRepository->findOneBy(["id" => $entryId, "user" => $this->getUser(), "type" => ViewType::EPISODE->value]);
        if ($view === null) {
            throw new NotFoundHttpException("View not found");
        }

        if ($view->getItem() !== $episode->getId()) {
            throw new NotFoundHttpException("View item does not match episode");
        }

        $entityManager->remove($view);
        $entityManager->flush();

        return new Response("View removed from database");
    }

    #[Route("/api/shows", name: "shows_json")]
    public function getShowsJson(): Response
    {
        return $this->json($this->showRepository->findAll());
    }

    #[Route("/api/shows/{show}/seasons", name: "shows_season_json")]
    public function getSeasonsJson(Show $show): Response
    {
        return $this->json($show->getSeasons()->toArray());
    }

    #[Route("/api/shows/{show}/seasons/{number}/episodes", name: "shows_episodes_json")]
    public function getEpisodesJson(Show $show, int $number): Response
    {
        $season = $show->getSeason($number);
        if ($season === null) {
            throw new NotFoundHttpException("Season not found!");
        }

        return $this->json($season->getEpisodes()->toArray());
    }

    #[Route("/api/shows/{show}/all-episodes", name: "shows_all_episodes_json")]
    public function getAllEpisodesJson(int $show, WatchStatsProvider $watchStatsProvider, Request $request): Response
    {
        $user = $this->getUser();
        $show = $this->showRepository->findByIdWithEpisodes($show);

        $filter = $request->query->getString("filter");
        $episodeRange = EpisodeRanges::fromString($request->query->getString("range"));

        $filters = [
            "all" => fn() => $show->getAllEpisodes($episodeRange),
            "random" => fn() => $show->getRandomEpisodes($this->getSettings()->getOptionValue(SettingName::SHOWS_MAX_EPISODES), $episodeRange)
        ];

        if ($user !== null) {
            $filters = array_merge($filters, [
                "latest-watched" => fn() => array_map(fn(WatchedEpisode $item) => $item->episode, $show->getLatestOrLeastRecentlyWatchedEpisodes($watchStatsProvider, $this->getSettings()->getOptionValue(SettingName::SHOWS_MAX_EPISODES), false, $episodeRange)),
                "least-recently-watched" => fn() => array_map(fn(WatchedEpisode $item) => $item->episode, $show->getLatestOrLeastRecentlyWatchedEpisodes($watchStatsProvider, $this->getSettings()->getOptionValue(SettingName::SHOWS_MAX_EPISODES), true, $episodeRange)),
                "most-watched" => fn() => array_map(fn(WatchedEpisode $item) => $item->episode, $show->getMostOrLeastWatchedEpisodes($watchStatsProvider, $this->getSettings()->getOptionValue(SettingName::SHOWS_MAX_EPISODES), false, $episodeRange)),
                "least-watched" => fn() => array_map(fn(WatchedEpisode $item) => $item->episode, $show->getMostOrLeastWatchedEpisodes($watchStatsProvider, $this->getSettings()->getOptionValue(SettingName::SHOWS_MAX_EPISODES), true, $episodeRange)),
                "unwatched" => fn() => $show->getUnwatchedEpisodes($watchStatsProvider, $episodeRange)
            ]);
        }

        if (!isset($filters[$filter])) {
            $filter = "all";
        }

        return $this->json([
            "filter" => $filter,
            "range" => $episodeRange,
            "items" => $filters[$filter]()
        ]);
    }

    private function returnImage(Show|Season|Episode $entry, ImageFetcher $imageFetcher): Response
    {
        $url = $entry->getPosterImageUrl();
        if ($url === null) {
            if ($entry instanceof Season) {
                return $this->returnImage($entry->getShow(), $imageFetcher);
            }

            throw new NotFoundHttpException("Image not available");
        }

        $path = $imageFetcher->get($url);
        if ($path === null) {
            throw new RuntimeException("Unable to fetch image");
        }

        return $this->file($path, null, ResponseHeaderBag::DISPOSITION_INLINE);
    }

    private function getSettings(): UserSettings
    {
        return $this->getUser()?->getSettings() ?? new UserSettings;
    }
}
