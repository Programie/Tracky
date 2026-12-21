# Changelog

## Unreleased

- Make sure cards have equal heights if placed next to each other

## [2.2.0] - 2026-12-21

- Fixed throwing an PHP error on scrobble if movie or show does not exist yet
- Docker: Timeout after 60 seconds while waiting for database on startup (can be changed using `APP_DB_WAIT_TIMEOUT`)
- Upgraded all Symfony components to version 8.2

## [2.1.0] - 2026-10-16

- Implemented episode range filter on "All episodes" page of a show (e.g. `S03E02-S06E05` to only list episodes in range of season 3 episode 2 to season 6 episode 5)

## [2.0.0] - 2026-10-04

> [!CAUTION]
> Make sure to backup your existing database when upgrading to this new major version!

- Use Doctrine to handle database migrations - importing database.sql and manually updating database no longer required
- Improved and modernized frontend making it looking less like a basic Bootstrap page
- Improved page load times (e.g. overview page with user logged in and TV show progress)
- Show plot for shows and seasons if available
- Show watch progress in show and season cards
- Use TMDB as data provider for shows by default
- Added buttons to mark a complete season or the whole TV show as watched or unwatched
- Added movie sets and automatically fetch new movies of existing movie sets
- Implemented per-user settings (e.g. to change the number of episodes and movies to display on the overview page)
- Implemented user collections to allow users to define their own sets of movies, movie sets, shows, seasons and episodes

## [1.6.0] - 2026-06-10

- Scrobbler: Add support for providing IMDB/TMDB/TVDB IDs for TV shows in `tvShowUniqueIds` property additionally to `uniqueIds`

## [1.5.2] - 2026-01-24

- Fixed requiring TVDB api key if only using TMDB (and vice versa) - fixes #9
- Fixed throwing error when searching for shows using TMDB due to using wrong field in response

## [1.5.1] - 2025-11-13

- Fixed duplicate escaping of page title (e.g. & in show/movie title)

## [1.5.0] - 2025-11-13

- Fixed showing error on user history page if there are no items to show
- Show number of unwatched episodes on TV show pages
- Show percentage in TV show progress bars on profile page

## [1.4.0] - 2025-06-08

- Allow to filter history by date range

## [1.3.0] - 2025-05-18

- Show currently watching movie or episode on home page (if logged in) and on profile page (as reported in scrobble endpoint)

## [1.2.1] - 2025-04-21

- Fixed only adding first 500 episodes while fetching TV show data from TVDB

## [1.2.0] - 2025-02-12

- Add dropdown on movies view to sort them by title, release year, runtime, play count and date of last view

## [1.1.0] - 2024-08-31

- Show one episode per show to watch next on home page (if user is logged in)

## [1.0.1] - 2024-06-06

- Fixed throwing error on episode view in case previous or next season does not contain any episodes

## [1.0.0] - 2024-01-15

Initial release
