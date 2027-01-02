<?php

namespace App\Serializer;

use App\Enum\DeckFormat;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;

final class DeckFormatDenormalizer implements DenormalizerInterface
{
    public function denormalize(mixed $data, string $type, ?string $format = null, array $context = []): ?DeckFormat
    {
        if (null === $data || '' === $data) {
            return null;
        }

        if (!is_string($data)) {
            throw NotNormalizableValueException::createForUnexpectedDataType('Expected a string for DeckFormat.', $data, ['string', 'null'], $context['deserialization_path'] ?? null);
        }

        try {
            return DeckFormat::fromInput($data);
        } catch (\ValueError $e) {
            throw NotNormalizableValueException::createForUnexpectedDataType($e->getMessage(), $data, ['string', 'null'], $context['deserialization_path'] ?? null, previous: $e);
        }
    }

    public function supportsDenormalization(mixed $data, string $type, ?string $format = null, array $context = []): bool
    {
        return DeckFormat::class === $type;
    }

    public function getSupportedTypes(?string $format): array
    {
        return [DeckFormat::class => true];
    }
}
