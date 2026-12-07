<?php

declare(strict_types=1);

namespace App\Tests\Util;

use App\Util\TextSearch;
use PHPUnit\Framework\TestCase;

final class TextSearchTest extends TestCase
{
    public function testNormalizeFoldsCaseAccentsLigaturesAndApostrophes(): void
    {
        self::assertSame('elementaire de kelon', TextSearch::normalize('Élémentaire de Kélon'));
        self::assertSame("vaike, l'energeticienne", TextSearch::normalize('Vaike, l’Énergéticienne'));
        self::assertSame('coeur de la foret', TextSearch::normalize('Cœur de la Forêt'));
    }

    public function testTermsSplitsMultiWordQueries(): void
    {
        self::assertSame(['elementaire', 'kelon'], TextSearch::terms('  Élémentaire   Kélon  '));
        self::assertSame([], TextSearch::terms('   '));
    }

    public function testEscapeLikeEscapesWildcards(): void
    {
        self::assertSame('a\\%b\\_c\\\\d', TextSearch::escapeLike('a%b_c\\d'));
    }
}
