<?php
namespace tracky\controller;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use tracky\HistoryEntry;
use tracky\orm\EpisodeRepository;
use tracky\orm\MovieRepository;
use tracky\orm\ShowRepository;
use tracky\orm\ViewRepository;
use tracky\scrobbler\Scrobbler;
use tracky\settings\SettingName;
use tracky\settings\UserSettings;
use tracky\ShowHelper;
use tracky\ViewType;
use tracky\watchstats\WatchStatsProvider;

class HomeController extends AbstractController
{
    #[Route("/", name: "home_page")]
    public function home(
        ShowRepository $showRepository,
        EpisodeRepository $episodeRepository,
        MovieRepository $movieRepository,
        ViewRepository $viewRepository,
        WatchStatsProvider $watchStatsProvider,
        Scrobbler $scrobbler,
        ShowHelper $showHelper
    ): Response
    {
        $nowWatching = null;
        $latestWatchedEpisodes = null;
        $latestWatchedMovies = null;
        $nextEpisodes = null;

        $user = $this->getUser();

        $userSettings = $user?->getSettings() ?? new UserSettings;

        $maxEpisodes = $userSettings->getOptionValue(SettingName::OVERVIEW_MAX_EPISODES);
        $maxMovies = $userSettings->getOptionValue(SettingName::OVERVIEW_MAX_MOVIES);
        $maxNextEpisodeShows = $userSettings->getOptionValue(SettingName::OVERVIEW_MAX_NEXT_EPISODE_SHOWS);

        if ($user !== null) {
            $nowWatching = $scrobbler->getNowWatching($user);

            $episodeViews = $viewRepository->findBy(["user" => $user->getId()], ["dateTime" => "desc"], $maxEpisodes, type: ViewType::EPISODE);
            $movieViews = $viewRepository->findBy(["user" => $user->getId()], ["dateTime" => "desc"], $maxMovies, type: ViewType::MOVIE);

            $latestWatchedEpisodes = HistoryEntry::getFromViews($episodeViews, $episodeRepository, $movieRepository, $watchStatsProvider);
            $latestWatchedMovies = HistoryEntry::getFromViews($movieViews, $episodeRepository, $movieRepository, $watchStatsProvider);

            $nextEpisodes = $showHelper->getNextEpisodes($showRepository, $watchStatsProvider, $maxNextEpisodeShows);
        }

        return $this->render("index.twig", [
            "nowWatching" => $nowWatching,
            "latestEpisodes" => $episodeRepository->findBy([], ["firstAired" => "DESC"], $maxEpisodes),
            "latestMovies" => $movieRepository->findBy([], ["year" => "DESC"], $maxMovies),
            "latestWatchedEpisodes" => $latestWatchedEpisodes,
            "latestWatchedMovies" => $latestWatchedMovies,
            "nextEpisodes" => $nextEpisodes
        ]);
    }
}
