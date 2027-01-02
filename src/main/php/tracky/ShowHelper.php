<?php
namespace tracky;

use tracky\orm\ShowRepository;
use tracky\watchstats\WatchStatsProvider;

class ShowHelper
{
    public function getNextEpisodes(ShowRepository $showRepository, WatchStatsProvider $watchStatsProvider, int $maxNextEpisodeShows)
    {
        /**
         * @var list<array{Episode, DateTime}>
         */
        $episodes = [];

        foreach ($showRepository->findAllWithEpisodes() as $show) {
            $latestWatchedEpisode = $show->getLatestOrLeastRecentlyWatchedEpisodes($watchStatsProvider, 1, false)[0] ?? null;

            if ($latestWatchedEpisode === null) {
                continue;
            }

            $nextEpisode = $latestWatchedEpisode->episode->getNextEpisode();
            if ($nextEpisode === null) {
                continue;
            }

            $episodes[] = [$nextEpisode, $latestWatchedEpisode->itemWatchStats->getLastWatched()];
        }

        usort($episodes, fn($item1, $item2) => $item2[1] <=> $item1[1]);

        return array_map(fn($item) => $item[0], array_slice($episodes, 0, $maxNextEpisodeShows));
    }
}
