<?php
namespace tracky\model;

use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;
use tracky\datetime\Date;
use tracky\datetime\DateTime;
use tracky\episoderange\EpisodeRanges;
use tracky\ImageFetcher;
use tracky\model\traits\PosterImage;
use tracky\model\traits\DataProvider;
use tracky\model\traits\Plot;
use tracky\orm\ShowRepository;
use tracky\WatchedEpisode;
use tracky\watchstats\WatchStatsProvider;

#[ORM\Entity(repositoryClass: ShowRepository::class)]
#[ORM\Table(name: "shows")]
class Show extends BaseEntity implements JsonSerializable
{
    const STATUS_UPCOMING = "upcoming";
    const STATUS_CONTINUING = "continuing";
    const STATUS_ENDED = "ended";

    use DataProvider;
    use PosterImage;
    use Plot;

    #[ORM\Column(type: "string")]
    private string $title;

    #[ORM\Column(type: "enum", options: ["values" => ["upcoming", "continuing", "ended"]], nullable: true)]
    private ?string $status;

    #[ORM\Column(type: "datetime", nullable: true)]
    private ?DateTime $lastUpdate;

    #[ORM\OneToMany(mappedBy: "show", targetEntity: Season::class, cascade: ["persist"])]
    #[ORM\OrderBy(["number" => "ASC"])]
    private mixed $seasons = [];

    public function getTitle(): string
    {
        return $this->title;
    }

    public function setTitle(string $title): Show
    {
        $this->title = $title;
        return $this;
    }

    public function getStatus(): ?string
    {
        return $this->status;
    }

    public function setStatus(?string $status): Show
    {
        $this->status = $status;
        return $this;
    }

    public function setLastUpdate(?DateTime $lastUpdate): Show
    {
        $this->lastUpdate = $lastUpdate;
        return $this;
    }

    public function getLastUpdate(): ?DateTime
    {
        return $this->lastUpdate;
    }

    public function needsUpdate(int $maxAge): bool
    {
        // Update show if never updated before
        if ($this->getLastUpdate() === null) {
            return true;
        }

        // Do not update show if ended
        if ($this->getStatus() === self::STATUS_ENDED) {
            return false;
        }

        // Update show if max age passed
        $now = new Date;
        $diff = $now->getTimestamp() - $this->getLastUpdate()->getTimestamp();

        return $diff >= $maxAge;
    }

    /**
     * @return Season[]
     */
    public function getSeasons(): mixed
    {
        return $this->seasons;
    }

    /**
     * @param Season[] $seasons
     * @return $this
     */
    public function setSeasons(mixed $seasons): Show
    {
        $this->seasons = $seasons;
        return $this;
    }

    public function addSeason(Season $season): Show
    {
        $this->seasons[] = $season;
        return $this;
    }

    public function getSeason(int $season): ?Season
    {
        foreach ($this->getSeasons() as $seasonEntry) {
            if ($seasonEntry->getNumber() === $season) {
                return $seasonEntry;
            }
        }

        return null;
    }

    public function getOrCreateSeason(int $seasonNumber, &$created = false): Season
    {
        $season = $this->getSeason($seasonNumber);
        if ($season === null) {
            $season = new Season;
            $season->setShow($this);
            $season->setNumber($seasonNumber);

            $this->addSeason($season);

            $created = true;
        }

        return $season;
    }

    public function fetchPosterImages(ImageFetcher $imageFetcher, bool $includeSeasons, bool $includeEpisodes): void
    {
        $this->fetchPosterImage($imageFetcher);

        if ($includeSeasons) {
            foreach ($this->getSeasons() as $season) {
                $season->fetchPosterImages($imageFetcher, $includeEpisodes);
            }
        }
    }

    /**
     * @return Episode[]
     */
    public function getAllEpisodes(?EpisodeRanges $range = null): array
    {
        $allEpisodes = [];

        foreach ($this->getSeasons() as $season) {
            foreach ($season->getEpisodes() as $episode) {
                if ($range !== null and !$range->isInRange($episode)) {
                    continue;
                }

                $allEpisodes[] = $episode;
            }
        }

        return $allEpisodes;
    }

    public function getTotalEpisodes(): int
    {
        return count($this->getAllEpisodes());
    }

    public function getRandomEpisodes(int $count, ?EpisodeRanges $range = null): array
    {
        $allEpisodes = $this->getAllEpisodes($range);
        $randomEpisodes = [];

        foreach (array_rand($allEpisodes, $count) as $index) {
            $randomEpisodes[] = $allEpisodes[$index];
        }

        return $randomEpisodes;
    }

    public function getRuntime(): int
    {
        $runtime = 0;

        foreach ($this->getSeasons() as $season) {
            $runtime += $season->getRuntime();
        }

        return $runtime;
    }

    /**
     * @return WatchedEpisode[]
     */
    public function getLatestOrLeastRecentlyWatchedEpisodes(WatchStatsProvider $watchStatsProvider, int $count, bool $leastRecentlyWatched = false, ?EpisodeRanges $range = null): array
    {
        $episodes = $this->getWatchedEpisodes($watchStatsProvider, $range);

        usort($episodes, fn(WatchedEpisode $item1, WatchedEpisode $item2) => $item2->itemWatchStats->getLastWatched() <=> $item1->itemWatchStats->getLastWatched());

        if ($leastRecentlyWatched) {
            $episodes = array_reverse($episodes);
        }

        return array_slice($episodes, 0, $count);
    }

    /**
     * @return WatchedEpisode[]
     */
    public function getMostOrLeastWatchedEpisodes(WatchStatsProvider $watchStatsProvider, int $count, bool $leastWatched, ?EpisodeRanges $range = null): array
    {
        $episodes = $this->getWatchedEpisodes($watchStatsProvider, $range);

        usort($episodes, fn(WatchedEpisode $item1, WatchedEpisode $item2) => $item2->itemWatchStats->getCount() <=> $item1->itemWatchStats->getCount());

        if ($leastWatched) {
            $episodes = array_reverse($episodes);
        }

        return array_slice($episodes, 0, $count);
    }

    /**
     * @return WatchedEpisode[]
     */
    public function getWatchedEpisodes(WatchStatsProvider $watchStatsProvider, ?EpisodeRanges $range = null): array
    {
        $allEpisodes = [];

        foreach ($this->getSeasons() as $season) {
            foreach ($season->getEpisodes() as $episode) {
                $itemWatchStats = $watchStatsProvider->getItemStats($episode);
                if ($itemWatchStats === null or !$itemWatchStats->getCount()) {
                    continue;
                }

                if ($range !== null and !$range->isInRange($episode)) {
                    continue;
                }

                $allEpisodes[] = new WatchedEpisode($episode, $itemWatchStats);
            }
        }

        return $allEpisodes;
    }

    /**
     * @return Episode[]
     */
    public function getUnwatchedEpisodes(WatchStatsProvider $watchStatsProvider, ?EpisodeRanges $range = null): array
    {
        $unwatchedEpisodes = [];

        foreach ($this->getSeasons() as $season) {
            foreach ($season->getEpisodes() as $episode) {
                if ($range !== null and !$range->isInRange($episode)) {
                    continue;
                }

                $itemWatchStats = $watchStatsProvider->getItemStats($episode);
                if ($itemWatchStats !== null and $itemWatchStats->getCount()) {
                    continue;
                }

                $unwatchedEpisodes[] = $episode;
            }
        }

        return $unwatchedEpisodes;
    }

    public function getWatchProgress(WatchStatsProvider $watchStatsProvider): int
    {
        $allEpisodes = $this->getAllEpisodes();
        $totalEpisodes = count($allEpisodes);
        $watchedEpisode = 0;

        if (!$totalEpisodes) {
            return 0;
        }

        foreach ($allEpisodes as $episode) {
            if ($episode->isMarkedAsWatched($watchStatsProvider)) {
                $watchedEpisode++;
            }
        }

        return (int)round(($watchedEpisode / $totalEpisodes) * 100);
    }

    public function jsonSerialize(): mixed
    {
        return [
            "id" => $this->getId(),
            "title" => $this->getTitle(),
            "plot" => $this->getPlot(),
            "posterImageUrl" => $this->getPosterImageUrl()
        ];
    }
}
