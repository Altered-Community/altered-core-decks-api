<?php

namespace App\Security;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\KeycloakJwtDecoder;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

class KeycloakAuthenticator extends AbstractAuthenticator
{
    public const string SCOPE_READ_DECKS = 'read-decks';
    public const string SCOPE_WRITE_DECK = 'write-deck';
    public const string ROLE_SCOPE_READ_DECKS = 'ROLE_SCOPE_READ_DECKS';
    public const string ROLE_SCOPE_WRITE_DECK = 'ROLE_SCOPE_WRITE_DECK';

    public function __construct(
        private readonly UserRepository $userRepository,
        private readonly EntityManagerInterface $em,
        private readonly KeycloakJwtDecoder $jwtDecoder,
        private readonly LoggerInterface $auditLogger,
    ) {
    }

    public function supports(Request $request): ?bool
    {
        $authorization = $request->headers->get('Authorization');

        return null !== $authorization && 0 === stripos($authorization, 'Bearer ');
    }

    public function authenticate(Request $request): Passport
    {
        $token = trim(substr((string) $request->headers->get('Authorization', ''), 7));
        if ('' === $token) {
            throw new AuthenticationException('Missing bearer token.');
        }

        try {
            $decoded = $this->jwtDecoder->decode($token);
        } catch (\Throwable $e) {
            throw new AuthenticationException('Invalid token: '.$e->getMessage(), 0, $e);
        }

        $keycloakId = $decoded->sub ?? null;
        if (!is_string($keycloakId) || '' === trim($keycloakId) || str_contains($keycloakId, "\0")) {
            throw new AuthenticationException('Token missing sub claim.');
        }

        $scopes = $this->extractScopes($decoded);
        $hasDeckScope = in_array(self::SCOPE_READ_DECKS, $scopes, true)
            || in_array(self::SCOPE_WRITE_DECK, $scopes, true);

        $passport = new SelfValidatingPassport(
            new UserBadge($keycloakId, function (string $keycloakId) use ($decoded, $hasDeckScope): User {
                if (!$hasDeckScope) {
                    return $this->userRepository->findByKeycloakId($keycloakId)
                        ?? $this->buildTransientUser($keycloakId, $decoded);
                }

                return $this->findOrCreateUser($keycloakId, $decoded);
            })
        );
        $passport->setAttribute('oauth_scopes', $scopes);

        return $passport;
    }

    public function createToken(Passport $passport, string $firewallName): TokenInterface
    {
        $user = $passport->getUser();
        $roles = $user->getRoles();

        /** @var list<string> $scopes */
        $scopes = $passport->getAttribute('oauth_scopes', []);

        if (in_array(self::SCOPE_READ_DECKS, $scopes, true)) {
            $roles[] = self::ROLE_SCOPE_READ_DECKS;
        }

        if (in_array(self::SCOPE_WRITE_DECK, $scopes, true)) {
            $roles[] = self::ROLE_SCOPE_WRITE_DECK;
        }

        $token = new PostAuthenticationToken($user, $firewallName, array_values(array_unique($roles)));
        $token->setAttribute('oauth_scopes', $scopes);

        return $token;
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        return null;
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        $this->auditLogger->warning('auth.failure', [
            'ip' => $request->getClientIp(),
            'path' => $request->getPathInfo(),
            'reason' => $exception->getMessageKey(),
        ]);

        return new JsonResponse(['error' => $exception->getMessageKey()], Response::HTTP_UNAUTHORIZED);
    }

    /**
     * @return list<string>
     */
    private function extractScopes(object $decoded): array
    {
        $rawScope = $decoded->scope ?? null;
        if (!is_string($rawScope) || '' === trim($rawScope)) {
            return [];
        }

        $parts = preg_split('/\s+/', trim($rawScope));

        return false === $parts ? [] : array_values(array_unique($parts));
    }

    private function findOrCreateUser(string $keycloakId, object $decoded): User
    {
        $user = $this->userRepository->findByKeycloakId($keycloakId);

        $email = $this->sanitizeClaim($decoded->email ?? $decoded->preferred_username ?? null, 255);
        $username = $this->sanitizeClaim($decoded->pseudo ?? $decoded->preferred_username ?? $decoded->name ?? null, 100);
        $locale = $this->sanitizeClaim($decoded->locale ?? null, 10);

        if (!$user) {
            $user = new User();
            $user->setKeycloakId($keycloakId);
            $this->em->persist($user);

            $this->auditLogger->info('auth.new_user', [
                'keycloak_id' => $keycloakId,
                'username' => $username,
                'email' => $email,
            ]);
        }

        $user->setEmail($email);
        $user->setUsername($username);
        $user->setLocale($locale);
        $user->setUpdatedAt(new \DateTimeImmutable());

        $this->em->flush();

        return $user;
    }

    /**
     * Builds an unpersisted User for tokens carrying no deck scopes so endpoints
     * like /api/me and public routes work without writing rows to the database.
     */
    private function buildTransientUser(string $keycloakId, object $decoded): User
    {
        $user = new User();
        $user->setKeycloakId($keycloakId);
        $user->setEmail($this->sanitizeClaim($decoded->email ?? $decoded->preferred_username ?? null, 255));
        $user->setUsername($this->sanitizeClaim($decoded->pseudo ?? $decoded->preferred_username ?? $decoded->name ?? null, 100));
        $user->setLocale($this->sanitizeClaim($decoded->locale ?? null, 10));

        return $user;
    }

    private function sanitizeClaim(mixed $value, int $maxLength): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $clean = str_replace("\0", '', $value);

        return mb_substr($clean, 0, $maxLength);
    }
}
