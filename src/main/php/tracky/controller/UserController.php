<?php
namespace tracky\controller;

use Doctrine\ORM\EntityManagerInterface;
use Exception;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;
use tracky\HistoryEntry;
use tracky\model\User;
use tracky\orm\EpisodeRepository;
use tracky\orm\MovieRepository;
use tracky\orm\ShowRepository;
use tracky\orm\ViewRepository;
use tracky\orm\UserRepository;
use tracky\scrobbler\Scrobbler;
use tracky\ShowHelper;
use tracky\ViewType;
use tracky\watchstats\WatchStatsProvider;

class UserController extends AbstractController
{
    public function __construct(
        private readonly bool $enableRegister,
        private readonly int  $minPasswordLength
    )
    {
    }

    #[Route("/login", name: "login_page")]
    public function getLoginPage(AuthenticationUtils $authenticationUtils): Response
    {
        return $this->render("user/login.twig", [
            "username" => $authenticationUtils->getLastUsername(),
            "error" => $authenticationUtils->getLastAuthenticationError(),
            "registerEnabled" => $this->enableRegister
        ]);
    }

    #[Route("/logout", name: "logout")]
    public function getLogoutPage(): never
    {
        throw new Exception("Logout not enabled");
    }

    #[Route("/register", name: "register_page")]
    public function getRegisterPage(Request $request, UserPasswordHasherInterface $passwordHasher, UserRepository $userRepository, EntityManagerInterface $entityManager): Response
    {
        if (!$this->enableRegister) {
            return $this->redirectToRoute("login_page");
        }

        if ($request->isMethod("POST")) {
            $payload = $request->getPayload();
            $username = trim($payload->getString("username"));
            $password = $payload->getString("password");
            $passwordRepeat = $payload->getString("password-repeat");

            if ($username === "") {
                return $this->render("user/register.twig", [
                    "username" => $username,
                    "error" => [
                        "messageKey" => "register.error.username-missing"
                    ]
                ]);
            }

            if ($userRepository->count(["username" => $username])) {
                return $this->render("user/register.twig", [
                    "username" => $username,
                    "error" => [
                        "messageKey" => "register.error.username-taken"
                    ]
                ]);
            }

            if (trim($password) === "") {
                return $this->render("user/register.twig", [
                    "username" => $username,
                    "error" => [
                        "messageKey" => "register.error.password-missing"
                    ]
                ]);
            }

            if ($password !== $passwordRepeat) {
                return $this->render("user/register.twig", [
                    "username" => $username,
                    "error" => [
                        "messageKey" => "register.error.passwords-do-not-match"
                    ]
                ]);
            }

            if (mb_strlen($password) < $this->minPasswordLength) {
                return $this->render("user/register.twig", [
                    "username" => $username,
                    "error" => [
                        "messageKey" => "register.error.password-too-short"
                    ]
                ]);
            }

            $user = new User;
            $user->setUsername($username);

            $hashedPassword = $passwordHasher->hashPassword($user, $password);
            $user->setPassword($hashedPassword);

            $entityManager->persist($user);
            $entityManager->flush();

            return $this->redirectToRoute("login_page", ["username" => $username]);
        }

        return $this->render("user/register.twig", [
            "username" => null,
            "error" => null
        ]);
    }

    #[Route("/users/{username:user}", name: "user_profile_page")]
    public function getProfilePage(User $user, ViewRepository $viewRepository, EpisodeRepository $episodeRepository, MovieRepository $movieRepository, Scrobbler $scrobbler): Response
    {
        $watchStatsProvider = new WatchStatsProvider($viewRepository, $user);
        $episodeViews = $viewRepository->findBy(["user" => $user->getId()], ["dateTime" => "desc"], 10, type: ViewType::EPISODE);
        $movieViews = $viewRepository->findBy(["user" => $user->getId()], ["dateTime" => "desc"], 10, type: ViewType::MOVIE);

        return $this->render("user/profile.twig", [
            "user" => $user,
            "nowWatching" => $scrobbler->getNowWatching($user),
            "latestWatchedEpisodes" => HistoryEntry::getFromViews($episodeViews, $episodeRepository, $movieRepository, $watchStatsProvider),
            "latestWatchedMovies" => HistoryEntry::getFromViews($movieViews, $episodeRepository, $movieRepository, $watchStatsProvider),
        ]);
    }

    #[Route("/users/{username:user}/show-progress", name: "user_profile_show_progress_page")]
    public function getShowProgressForUser(User $user, ShowRepository $showRepository, ViewRepository $viewRepository): Response
    {
        return $this->render("user/show-progress.twig", [
            "user" => $user,
            "shows" => $showRepository->findAllWithEpisodes(),
            "watchStatsCollection" => (new WatchStatsProvider($viewRepository, $user))->getStatsForType(ViewType::EPISODE)
        ]);
    }

    #[Route("/api/users/{username:user}/now-watching", name: "user_profile_now_watching_json")]
    public function getNowWatchingJson(User $user, Scrobbler $scrobbler): Response
    {
        return $this->json($scrobbler->getNowWatching($user));
    }

    #[Route("/api/users/{username:user}/recently-watched", name: "user_profile_recently_watched_json")]
    public function getRecentlyWatchedJson(User $user, EpisodeRepository $episodeRepository, MovieRepository $movieRepository, ViewRepository $viewRepository, Request $request): Response
    {
        $limit = $request->query->getInt("limit", 10);
        $viewTypeString = $request->query->getString("type");

        $viewType = ViewType::tryFrom($viewTypeString);

        if ($viewTypeString !== "" and $viewType === null) {
            return new Response(sprintf("Invalid view type: %s", $viewTypeString), 400);
        }

        $watchStatsProvider = new WatchStatsProvider($viewRepository, $user);

        $views = $viewRepository->findBy(criteria: ["user" => $user->getId()], orderBy: ["dateTime" => "desc"], limit: $limit, type: $viewType);

        return $this->json(HistoryEntry::getFromViews($views, $episodeRepository, $movieRepository, $watchStatsProvider));
    }

    #[Route("/api/users/{username:user}/next-episodes", name: "user_profile_next_episodes_json")]
    public function getNextEpisodesToWatchJson(User $user, ShowRepository $showRepository, ViewRepository $viewRepository, ShowHelper $showHelper, Request $request): Response
    {
        $limit = $request->query->getInt("limit", 10);

        $watchStatsProvider = new WatchStatsProvider($viewRepository, $user);

        return $this->json($showHelper->getNextEpisodes($showRepository, $watchStatsProvider, $limit));
    }
}
