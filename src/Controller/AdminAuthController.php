<?php

namespace App\Controller;

use App\Repository\UserRepository;
use App\Service\KeycloakJwtDecoder;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class AdminAuthController extends AbstractController
{
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly KeycloakJwtDecoder $jwtDecoder,
        private readonly UserRepository $userRepository,
        #[Autowire('%keycloak_base_url%')] private readonly string $keycloakBaseUrl,
        #[Autowire('%keycloak_realm%')] private readonly string $keycloakRealm,
        #[Autowire('%keycloak_client_id%')] private readonly string $keycloakClientId,
        #[Autowire('%keycloak_client_secret%')] private readonly string $keycloakClientSecret,
        #[Autowire('%kernel.environment%')] private readonly string $appEnv = 'prod',
    ) {
    }

    #[Route('/admin/login', name: 'admin_login', methods: ['GET'])]
    public function login(Request $request): Response
    {
        $verifier = $this->generateVerifier();
        $challenge = $this->generateChallenge($verifier);
        $state = bin2hex(random_bytes(32));

        $session = $request->getSession();
        $session->set('pkce_verifier', $verifier);
        $session->set('oauth_state', $state);

        $params = http_build_query([
            'client_id' => $this->keycloakClientId,
            'redirect_uri' => $this->callbackUri($request),
            'response_type' => 'code',
            'scope' => 'openid profile email',
            'state' => $state,
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
        ]);

        return $this->redirect(
            sprintf('%s/realms/%s/protocol/openid-connect/auth?%s', rtrim($this->keycloakBaseUrl, '/'), $this->keycloakRealm, $params)
        );
    }

    #[Route('/admin/callback', name: 'admin_callback', methods: ['GET'])]
    public function callback(Request $request): Response
    {
        $query = $request->query->all();
        $code = $query['code'] ?? null;
        $state = $query['state'] ?? null;

        $session = $request->getSession();
        $verifier = $session->get('pkce_verifier');
        $expectedState = $session->get('oauth_state');
        $session->remove('pkce_verifier');
        $session->remove('oauth_state');

        if (!is_string($state) || '' === $state) {
            return new Response('Missing OAuth state.', Response::HTTP_BAD_REQUEST, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        if (!is_string($expectedState) || '' === $expectedState || !hash_equals($expectedState, $state)) {
            return new Response('Invalid OAuth state.', Response::HTTP_FORBIDDEN, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        if (!is_string($code) || '' === $code || !is_string($verifier) || '' === $verifier) {
            return new Response('Invalid OAuth callback parameters.', Response::HTTP_BAD_REQUEST, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        $body = [
            'grant_type' => 'authorization_code',
            'client_id' => $this->keycloakClientId,
            'code' => $code,
            'redirect_uri' => $this->callbackUri($request),
            'code_verifier' => $verifier,
        ];

        if ('' !== $this->keycloakClientSecret) {
            $body['client_secret'] = $this->keycloakClientSecret;
        }

        $response = $this->httpClient->request('POST',
            sprintf('%s/realms/%s/protocol/openid-connect/token', rtrim($this->keycloakBaseUrl, '/'), $this->keycloakRealm),
            ['body' => $body]
        );

        $data = $response->toArray(false);

        if (isset($data['error'])) {
            return new Response(
                sprintf('Erreur Keycloak : %s — %s', (string) $data['error'], (string) ($data['error_description'] ?? '')),
                Response::HTTP_UNAUTHORIZED,
                ['Content-Type' => 'text/plain; charset=utf-8'],
            );
        }

        $accessToken = $data['access_token'] ?? null;
        if (!is_string($accessToken) || '' === $accessToken) {
            return new Response('Token manquant.', Response::HTTP_UNAUTHORIZED, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        try {
            $decoded = $this->jwtDecoder->decode($accessToken);
        } catch (\Throwable $e) {
            return new Response('Token invalide : '.$e->getMessage(), Response::HTTP_UNAUTHORIZED, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        $sub = $decoded->sub ?? null;
        $user = is_string($sub) && '' !== $sub ? $this->userRepository->findByKeycloakId($sub) : null;

        if (null === $user || !$user->isAdmin()) {
            return new Response('Accès refusé.', Response::HTTP_FORBIDDEN, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        $session->migrate(true);
        $session->set('admin_user_id', $user->getId()->toRfc4122());
        $session->set('admin_access_token', $accessToken);

        return $this->redirectToRoute('admin_dashboard');
    }

    #[Route('/admin/logout', name: 'admin_logout', methods: ['GET'])]
    public function logout(Request $request): Response
    {
        $request->getSession()->invalidate();

        $logoutUrl = sprintf(
            '%s/realms/%s/protocol/openid-connect/logout?post_logout_redirect_uri=%s&client_id=%s',
            rtrim($this->keycloakBaseUrl, '/'),
            $this->keycloakRealm,
            urlencode($request->getSchemeAndHttpHost().'/admin/login'),
            $this->keycloakClientId,
        );

        return $this->redirect($logoutUrl);
    }

    #[Route('/admin/debug-token', name: 'admin_debug_token', methods: ['GET'])]
    public function debugToken(Request $request): Response
    {
        if (!in_array($this->appEnv, ['dev', 'test'], true)) {
            throw $this->createNotFoundException();
        }

        $adminUserId = $request->getSession()->get('admin_user_id');
        if (!is_string($adminUserId) || !Uuid::isValid($adminUserId)) {
            throw $this->createAccessDeniedException();
        }

        $user = $this->userRepository->find($adminUserId);
        if (null === $user || !$user->isAdmin()) {
            throw $this->createAccessDeniedException();
        }

        $token = $request->getSession()->get('admin_access_token');

        if (!is_string($token) || '' === $token) {
            return new Response('No token in session — please login first via /admin/login', Response::HTTP_BAD_REQUEST, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        try {
            $decoded = $this->jwtDecoder->decode($token);
        } catch (\Throwable $e) {
            return new Response('Token decode error: '.$e->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        $html = '<pre>';
        $html .= '<strong>Bearer token (copy for Authorization header):</strong>'."\n";
        $html .= htmlspecialchars($token, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8')."\n\n";
        $html .= '<strong>Decoded claims:</strong>'."\n";
        $html .= htmlspecialchars((string) json_encode((array) $decoded, \JSON_PRETTY_PRINT), \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
        $html .= '</pre>';

        return new Response($html);
    }

    private function callbackUri(Request $request): string
    {
        return $request->getSchemeAndHttpHost().'/admin/callback';
    }

    private function generateVerifier(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    private function generateChallenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }
}
