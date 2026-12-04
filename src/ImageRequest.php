<?php

namespace AltDesign\Altimiser;

use InvalidArgumentException;

class ImageRequest
{
    private static int $maximumBytes = 10 * 1024 * 1024;

    /** @var array<int, string> */
    private static array $types = ['image/jpeg', 'image/png', 'image/webp'];

    private function __construct(
        public readonly string $reference,
        public readonly string $filename,
        public readonly string $mimeType,
        public readonly string $bytes,
        public readonly string $alt,
    ) {}

    /**
     * Limits are those the protocol gives. The length of the encoded data is checked
     * before it is decoded, so an oversized body is turned away without decoding it.
     *
     * @throws InvalidArgumentException with a message fit to show somebody
     */
    public static function fromPayload(mixed $payload): self
    {
        if (! is_array($payload) || $payload === []) {
            throw new InvalidArgumentException('The body needs a reference, filename, mime_type, data and alt.');
        }

        $reference = Payload::requiredText($payload, 'reference', 64);
        $filename = Payload::requiredText($payload, 'filename', 150);
        $mimeType = Payload::requiredText($payload, 'mime_type', 20);
        $alt = Payload::requiredText($payload, 'alt', 1000);

        if (preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*\.(?:jpg|png|webp)\z/', $filename) !== 1) {
            throw new InvalidArgumentException('The filename can only have lower case letters, digits and single hyphens, then .jpg, .png or .webp.');
        }

        if (! in_array($mimeType, self::$types, true)) {
            throw new InvalidArgumentException('The mime_type has to be image/jpeg, image/png or image/webp.');
        }

        return new self($reference, $filename, $mimeType, self::decoded($payload['data'] ?? null), $alt);
    }

    /**
     * @throws InvalidArgumentException with a message fit to show somebody
     */
    private static function decoded(mixed $data): string
    {
        if (! is_string($data) || $data === '') {
            throw new InvalidArgumentException('The data is required.');
        }

        $tooLarge = new InvalidArgumentException('The data can be at most 10 MB once decoded.');

        if (strlen($data) > (int) ceil(self::$maximumBytes / 3) * 4) {
            throw $tooLarge;
        }

        $bytes = base64_decode($data, true);

        if ($bytes === false) {
            throw new InvalidArgumentException('The data has to be base64 encoded.');
        }

        return strlen($bytes) > self::$maximumBytes ? throw $tooLarge : $bytes;
    }
}
