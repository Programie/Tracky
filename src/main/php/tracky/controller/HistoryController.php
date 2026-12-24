<?php
namespace tracky\controller;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use tracky\datetime\Date;
use tracky\datetime\DateRange;
use tracky\HistoryEntry;
use tracky\model\User;
use tracky\orm\EpisodeRepository;
use tracky\orm\MovieRepository;
use tracky\orm\ViewRepository;
use tracky\Pagination;
use tracky\settings\SettingName;
use tracky\settings\UserSettings;
use tracky\ViewType;
use tracky\watchstats\WatchStatsProvider;

class HistoryController extends AbstractController
{
    #[Route("/users/{username:user}/history", name: "user_profile_history_page")]
    public function getPage(Request $request, User $user, ViewRepository $viewRepository, EpisodeRepository $episodeRepository, MovieRepository $movieRepository)
    {
        $page = $request->query->getInt("page", 1);

        if ($page <= 0) {
            $page = 1;
        }

        $type = ViewType::tryFrom(strtolower($request->query->get("type")));
        $item = $request->query->getInt("item");

        if (!$item) {
            $item = null;
        }

        $dateRange = DateRange::fromString(trim($request->query->getString("startdate")), trim($request->query->getString("enddate", (new Date())->format("c"))), Date::class);

        $criteria = ["user" => $user->getId()];

        switch ($type) {
            case ViewType::EPISODE:
                $criteria["item"] = $item;
                break;
            case ViewType::MOVIE:
                $criteria["item"] = $item;
                break;
        }

        $count = $viewRepository->count($criteria, $type, $dateRange);

        $userSettings = $this->getUser()?->getSettings() ?? new UserSettings;

        $itemsPerPage = $userSettings->getOptionValue(SettingName::PROFILE_HISTORY_ITEMS_PER_PAGE);
        $maxPreviousNextPages = $userSettings->getOptionValue(SettingName::PROFILE_HISTORY_MAX_PREVIOUS_NEXT_PAGES);

        $pagination = new Pagination($page, $count, $itemsPerPage, $maxPreviousNextPages);

        if ($dateRange === null) {
            $firstPage = $viewRepository->getPaged($criteria, 1, $itemsPerPage, $type, $dateRange);
            $lastPage = $viewRepository->getPaged($criteria, $pagination->getLastPage(), $itemsPerPage, $type, $dateRange);

            if (!empty($firstPage) and !empty($lastPage)) {
                $dateRange = new DateRange($lastPage[count($lastPage) - 1]->getDateTime()->toDate(), $firstPage[0]->getDateTime()->toDate());
            }
        }

        $views = $viewRepository->getPaged($criteria, $page, $itemsPerPage, $type, $dateRange);

        return $this->render("user/history.twig", [
            "user" => $user,
            "dateRange" => $dateRange,
            "filter" => [
                "type" => $type?->value,
                "item" => $item
            ],
            "pagination" => $pagination,
            "entries" => HistoryEntry::getFromViews($views, $episodeRepository, $movieRepository, new WatchStatsProvider($viewRepository, $user))
        ]);
    }

    #[Route("/api/users/{username:user}/history", name: "user_profile_history_json")]
    public function getJson(Request $request, User $user, ViewRepository $viewRepository, EpisodeRepository $episodeRepository, MovieRepository $movieRepository)
    {
        $page = $request->query->getInt("page", 1);

        if ($page <= 0) {
            $page = 1;
        }

        $type = ViewType::tryFrom(strtolower($request->query->get("type")));
        $item = $request->query->getInt("item");

        if (!$item) {
            $item = null;
        }

        $dateRange = DateRange::fromString(trim($request->query->getString("startdate")), trim($request->query->getString("enddate", (new Date)->format("c"))), Date::class);

        $criteria = ["user" => $user->getId()];

        switch ($type) {
            case ViewType::EPISODE:
                $criteria["item"] = $item;
                break;
            case ViewType::MOVIE:
                $criteria["item"] = $item;
                break;
        }

        $count = $viewRepository->count($criteria, $type, $dateRange);

        $userSettings = $this->getUser()?->getSettings() ?? new UserSettings;

        $itemsPerPage = $userSettings->getOptionValue(SettingName::PROFILE_HISTORY_ITEMS_PER_PAGE);
        $maxPreviousNextPages = $userSettings->getOptionValue(SettingName::PROFILE_HISTORY_MAX_PREVIOUS_NEXT_PAGES);

        $itemsPerPage = $request->query->getInt("itemsperpage", $itemsPerPage);
        if ($itemsPerPage > 100) {
            $itemsPerPage = 100;
        }

        $pagination = new Pagination($page, $count, $itemsPerPage, $maxPreviousNextPages);

        if ($dateRange === null) {
            $firstPage = $viewRepository->getPaged($criteria, 1, $itemsPerPage, $type, $dateRange);
            $lastPage = $viewRepository->getPaged($criteria, $pagination->getLastPage(), $itemsPerPage, $type, $dateRange);

            if (!empty($firstPage) and !empty($lastPage)) {
                $dateRange = new DateRange($lastPage[count($lastPage) - 1]->getDateTime()->toDate(), $firstPage[0]->getDateTime()->toDate());
            }
        }

        $views = $viewRepository->getPaged($criteria, $page, $itemsPerPage, $type, $dateRange);

        return $this->json([
            "dateRange" => $dateRange,
            "pagination" => $pagination,
            "items" => HistoryEntry::getFromViews($views, $episodeRepository, $movieRepository, new WatchStatsProvider($viewRepository, $user))
        ]);
    }
}
