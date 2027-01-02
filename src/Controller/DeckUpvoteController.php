<?php

namespace App\Controller;

use App\Entity\User;
use App\Repository\DeckRepository;
use App\Repository\DeckUpvoteRepository;
use App\Security\KeycloakAuthenticator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

class DeckUpvoteController extends AbstractController
{
    public function __construct(
        private readonly DeckRepository $deckRepository,
        private readonly DeckUpvoteRepository $deckUpvoteRepository,
    ) {
    }

    #[Route('/api/decks/{id}/upvote', name: 'api_deck_upvote', methods: ['POST'], requirements: ['id' => '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}'])]
    #[IsGranted(KeycloakAuthenticator::ROLE_SCOPE_WRITE_DECK)]
    public function __invoke(string $id): JsonResponse
    {
        $user = $this->getUser();

        if (!$user instanceof User) {
            throw new UnauthorizedHttpException('Bearer');
        }

        $deck = $this->deckRepository->find(Uuid::fromString($id));

        if (!$deck || !$deck->getIsPublic() || $deck->getIsDraft()) {
            throw new NotFoundHttpException();
        }

        $result = $this->deckUpvoteRepository->toggle($deck, $user);

        return $this->json($result);
    }
}
