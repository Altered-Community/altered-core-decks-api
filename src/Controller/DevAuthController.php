<?php

namespace App\Controller;

use Firebase\JWT\JWT;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

class DevAuthController extends AbstractController
{
    private const string DEFAULT_DEV_SCOPE = 'openid profile email read-decks write-deck';

    public function __construct(
        private readonly string $appSecret,
        private readonly bool $devAuthEnabled,
        private readonly string $appEnv = 'prod',
    ) {
    }

    #[Route('/api/dev/auth', name: 'dev_auth', methods: ['POST'])]
    public function __invoke(Request $request): JsonResponse
    {
        if (!$this->devAuthEnabled || !in_array($this->appEnv, ['dev', 'test'], true)) {
            throw new NotFoundHttpException();
        }

        $body = json_decode($request->getContent(), true);
        if (!is_array($body)) {
            $body = [];
        }

        $sub = isset($body['sub']) && is_string($body['sub']) && '' !== trim($body['sub'])
            ? $body['sub']
            : 'dev-user-'.uniqid();
        $email = isset($body['email']) && is_string($body['email']) ? $body['email'] : null;
        $username = isset($body['username']) && is_string($body['username']) ? $body['username'] : 'dev-user';
        $scope = isset($body['scope']) && is_string($body['scope']) ? $body['scope'] : self::DEFAULT_DEV_SCOPE;

        $now = time();
        $payload = [
            'sub' => $sub,
            'preferred_username' => $username,
            'email' => $email,
            'name' => $username,
            'scope' => $scope,
            'iss' => 'dev',
            'iat' => $now,
            'exp' => $now + 3600,
        ];

        $token = JWT::encode($payload, $this->appSecret, 'HS256');

        return new JsonResponse([
            'token' => $token,
            'expires_in' => 3600,
            'payload' => $payload,
        ]);
    }
}
