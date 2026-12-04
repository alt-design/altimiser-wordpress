<?php

namespace AltDesign\Altimiser;

use InvalidArgumentException;

class DraftRequest
{
    private static int $maximumImages = 4;

    /**
     * @param  array<int, array{asset: string, place: string, alt: string}>  $images
     */
    private function __construct(
        public readonly string $reference,
        public readonly string $title,
        public readonly ?string $metaDescription,
        public readonly string $body,
        public readonly ?string $collection,
        public readonly ?string $expands,
        public readonly array $images,
    ) {}

    /**
     * Limits are those the protocol gives.
     *
     * @throws InvalidArgumentException with a message fit to show somebody
     */
    public static function fromPayload(mixed $payload): self
    {
        if (! is_array($payload) || $payload === []) {
            throw new InvalidArgumentException('The body needs a reference, title and body, and a collection or a page to expand.');
        }

        $reference = Payload::requiredText($payload, 'reference', 64);
        $title = Payload::requiredText($payload, 'title', 200);
        $body = Payload::requiredText($payload, 'body', 100000);
        $metaDescription = Payload::text($payload, 'meta_description', 500);
        $expands = Payload::text($payload, 'expands', 2000);
        $collection = $expands === null
            ? Payload::requiredText($payload, 'collection', 100)
            : Payload::text($payload, 'collection', 100);

        return new self($reference, $title, $metaDescription, $body, $collection, $expands, self::images($payload['images'] ?? null));
    }

    /**
     * @return array<int, array{asset: string, place: string, alt: string}>
     *
     * @throws InvalidArgumentException with a message fit to show somebody
     */
    private static function images(mixed $images): array
    {
        if ($images === null) {
            return [];
        }

        if (! is_array($images) || ! array_is_list($images) || count($images) > self::$maximumImages) {
            $maximum = self::$maximumImages;

            throw new InvalidArgumentException("The images have to be a list of at most {$maximum}.");
        }

        return array_map(static function (mixed $image): array {
            if (! is_array($image)) {
                throw new InvalidArgumentException('Each image needs an asset and a place.');
            }

            return [
                'asset' => Payload::requiredText($image, 'asset', 255),
                'place' => Payload::requiredText($image, 'place', 200),
                'alt' => Payload::text($image, 'alt', 1000) ?? '',
            ];
        }, $images);
    }
}
