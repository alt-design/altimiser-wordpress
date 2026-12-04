<?php

namespace AltDesign\Altimiser;

use WP_Post;

/**
 * Sharing images, set through Yoast: its default image for the site, and a post's
 * own social image for a page.
 *
 * Both are kept by attachment ID, which is the asset reference POST /assets returns,
 * so a revert compares the ID Altimiser wrote with the one there now. An image chosen
 * by address alone, without an attachment, counts as somebody else's choice.
 */
class SocialImageApplier implements Applier
{
    public function __construct(private Yoast $yoast, private ContentResolver $content, private MediaImages $images) {}

    /**
     * Not listed on /health: Altimiser sends these for findings it already knows are
     * open_graph.missing, once the site lists content.social_images.
     */
    public function checks(): array
    {
        return [];
    }

    public function supports(string $check): bool
    {
        return in_array($check, ['social_image.site', 'social_image.page'], true);
    }

    public function apply(ChangeRequest $change, bool $dryRun): array
    {
        if ($change->isRevertToEmpty()) {
            return $this->applyImage($change, null, $dryRun);
        }

        if (trim($change->suggestedValue ?? '') === '') {
            return ChangeResult::skipped($change->id, 'no_suggestion', 'There is no image to use for this change.');
        }

        $image = $this->images->attachment((string) $change->suggestedValue);

        if ($image === null) {
            return ChangeResult::skipped($change->id, 'not_found', "The image {$change->suggestedValue} is not in the media library.");
        }

        return $this->applyImage($change, $image, $dryRun);
    }

    /**
     * @return array<string, mixed>
     */
    private function applyImage(ChangeRequest $change, ?WP_Post $image, bool $dryRun): array
    {
        return $change->check === 'social_image.site'
            ? $this->applyToSite($change, $image, $dryRun)
            : $this->applyToPage($change, $image, $dryRun);
    }

    /**
     * @return array<string, mixed>
     */
    private function applyToSite(ChangeRequest $change, ?WP_Post $image, bool $dryRun): array
    {
        $leftInPlace = $change->revert
            ? ChangeResult::skipped($change->id, 'value_changed', 'The default sharing image has changed since, so it was left in place.')
            : ChangeResult::skipped($change->id, 'default_present', 'The site already has a default sharing image, which was left in place.');

        return $this->replace(
            $change,
            $image,
            $dryRun,
            ['type' => 'setting', 'option' => 'wpseo_social', 'field' => 'og_default_image_id'],
            $leftInPlace,
            fn (): ?string => $this->yoast->defaultSocialImage(),
            fn (?int $attachmentId) => $this->yoast->writeDefaultSocialImage($attachmentId),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function applyToPage(ChangeRequest $change, ?WP_Post $image, bool $dryRun): array
    {
        $record = $this->content->find($change->url);

        if ($record === null) {
            return ChangeResult::skipped($change->id, 'not_found', "Nothing editable answers to {$change->url}.");
        }

        if (! $record instanceof WP_Post) {
            return ChangeResult::skipped($change->id, 'no_field', 'Only a post or a page can be given a sharing image of its own here.');
        }

        return $this->replace(
            $change,
            $image,
            $dryRun,
            ['type' => 'post', 'id' => $record->ID, 'collection' => $record->post_type, 'field' => $this->yoast->storageKey($record, 'opengraph-image-id')],
            ChangeResult::skipped($change->id, 'value_changed', 'This page has a different sharing image, which was left in place.'),
            fn (): ?string => $this->yoast->socialImage($record),
            fn (?int $attachmentId) => $this->yoast->writeSocialImage($record, $attachmentId),
        );
    }

    /**
     * Writes the image where the change expects to find the one it was made against,
     * which for a new image is none.
     *
     * @param  array<string, mixed>  $location
     * @param  array<string, mixed>  $leftInPlace  the answer when another image is there
     * @param  callable(): ?string  $read
     * @param  callable(?int): void  $write
     * @return array<string, mixed>
     */
    private function replace(ChangeRequest $change, ?WP_Post $image, bool $dryRun, array $location, array $leftInPlace, callable $read, callable $write): array
    {
        $from = $read();
        $to = $image === null ? null : (string) $image->ID;
        $expected = trim($change->currentValue ?? '') === '' ? null : $change->currentValue;

        if ($from === $to) {
            return ChangeResult::alreadyApplied($change->id, $location, $to === null ? 'The sharing image is already empty.' : 'The sharing image is already this image.');
        }

        if ($from !== $expected) {
            return $leftInPlace;
        }

        if ($dryRun) {
            return ChangeResult::applied($change->id, $location, $from, $to);
        }

        $write($image?->ID);

        return $read() === $to
            ? ChangeResult::applied($change->id, $location, $from, $to)
            : ChangeResult::failed($change->id, 'write_failed', "{$location['field']} does not hold the image after writing it.");
    }
}
