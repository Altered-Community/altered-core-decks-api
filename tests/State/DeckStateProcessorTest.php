<?php

namespace App\Tests\State;

use ApiPlatform\Metadata\Post;
use ApiPlatform\Validator\Exception\ValidationException;
use App\Client\CardDataProviderFactory;
use App\Entity\Deck;
use App\Entity\User;
use App\Repository\FrontierPoolRepository;
use App\Service\DeckLegalityChecker;
use App\State\DeckStateProcessor;
use App\Validator\Format\DeckFormatValidatorFactory;
use Doctrine\DBAL\Driver\PDO\Exception as PdoDriverException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Uid\Uuid;

class DeckStateProcessorTest extends TestCase
{
    private function createProcessor(EntityManagerInterface $em): DeckStateProcessor
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(Uuid::v4());

        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($user);

        return new DeckStateProcessor(
            $em,
            $security,
            $this->createStub(CardDataProviderFactory::class),
            new DeckLegalityChecker(new DeckFormatValidatorFactory([])),
            $this->createStub(FrontierPoolRepository::class),
            new RequestStack(),
            new NullLogger(),
        );
    }

    public function testDuplicateAlteredIdUniqueConstraintViolationThrowsValidationException(): void
    {
        $user = new User();
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getReference')->willReturn($user);
        $em->method('flush')->willThrowException(
            new UniqueConstraintViolationException(
                new PdoDriverException('SQLSTATE[23505]: Unique violation: uniq_4fac3637ac10a121', '23505'),
                null,
            ),
        );

        $deck = (new Deck())
            ->setName('Concurrent Duplicate')
            ->setIsDraft(true)
            ->setAlteredId('concurrent-altered-id');

        try {
            $this->createProcessor($em)->process($deck, new Post());
            self::fail('Expected ValidationException.');
        } catch (ValidationException $e) {
            $violations = $e->getConstraintViolationList();
            self::assertCount(1, $violations);
            self::assertSame('alteredId', $violations->get(0)->getPropertyPath());
            self::assertSame('This deck already exists.', $violations->get(0)->getMessage());
        }
    }

    public function testDuplicateDeckCardUniqueConstraintViolationThrows422(): void
    {
        $user = new User();
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getReference')->willReturn($user);
        $em->method('flush')->willThrowException(
            new UniqueConstraintViolationException(
                new PdoDriverException('SQLSTATE[23505]: Unique violation: uniq_deck_card', '23505'),
                null,
            ),
        );

        $deck = (new Deck())
            ->setName('Concurrent Card Duplicate')
            ->setIsDraft(true);

        $this->expectException(UnprocessableEntityHttpException::class);

        $this->createProcessor($em)->process($deck, new Post());
    }
}
