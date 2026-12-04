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
    /** @var array<int, string> */
    private array $checks = ['social_image.site', 'social_image.page'];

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
        return in_array($check, $this->checks, true);
    }

    public function apply(ChangeRequest $change, bool $dryRun): array
    {
        if (trim($change->suggestedValue ?? '') === '' && ! $change->isRevertToEmpty()) {
            return ChangeResult::skipped($change->id, 'no_suggestion', 'There is no image to use for this change.');
        }

        $image = $change->isRevertToEmpty() ? null : $this->images->attachment((string) $change->suggestedValue);

        if ($image === null && ! $change->isRevertToEmpty()) {
            return ChangeResult::skipped($change->id, 'not_found', "The image {$change->suggestedValue} is not in the media library.");
        }

        return $change->check === 'social_image.site'
            ? $this->applyToSite($change, $image, $dryRun)
            : $this->applyToPage($change, $image, $dryRun);
    }

    /**
     * @return array<string, mixed>
     */
    private function applyToSite(ChangeRequest $change, ?WP_Post $image, bool $dryRun): array
    {
        $location = ['type' => 'site', 'option' => 'wpseo_social', 'field' => 'og_default_image_id'];
        $from = $this->yoast->defaultSocialImage();
        $to = $image === null ? null : (string) $image->ID;

        if ($from === $to) {
            return ChangeResult::alreadyApplied($change->id, $location, $to === null ? 'The default sharing image is already empty.' : 'The default sharing image is already this image.');
        }

        if ($from !== $this->expected($change)) {
            return $change->revert
                ? ChangeResult::skipped($change->id, 'value_changed', 'The default sharing image has changed since, so it was left in place.')
                : ChangeResult::skipped($change->id, 'default_present', 'The site already has a default sharing image, which was left in place.');
        }

        if ($dryRun) {
            return ChangeResult::applied($change->id, $location, $from, $to);
        }

        $image === null
            ? $this->yoast->clearDefaultSocialImage()
            : $this->yoast->setDefaultSocialImage($image->ID, $this->images->url($image));

        return $this->written($change, $location, $from, $to, $this->yoast->defaultSocialImage());
    }

    /**
     * @return array<string, mixed>
     */
    private function applyToPage(ChangeRequest $change, ?WP_Post $image, bool $dryRun): array
    {
        $record = $this->content->find($change->url) ?? $this->content->findArchive($change->url);

        if ($record === null) {
            return ChangeResult::skipped($change->id, 'not_found', "Nothing editable answers to {$change->url}.");
        }

        if (! $record instanceof WP_Post) {
            return ChangeResult::skipped($change->id, 'no_field', 'Only a post or a page can be given a sharing image of its own here.');
        }

        $location = ['type' => 'post', 'id' => $record->ID, 'collection' => $record->post_type, 'field' => '_yoast_wpseo_opengraph-image-id'];
        $from = $this->yoast->socialImage($record);
        $to = $image === null ? null : (string) $image->ID;

        if ($from === $to) {
            return ChangeResult::alreadyApplied($change->id, $location, $to === null ? 'The sharing image is already empty.' : 'The sharing image is already this image.');
        }

        if ($from !== $this->expected($change)) {
            return ChangeResult::skipped($change->id, 'value_changed', 'This page has a different sharing image, which was left in place.');
        }

        if ($dryRun) {
            return ChangeResult::applied($change->id, $location, $from, $to);
        }

        $image === null
            ? $this->yoast->clearSocialImage($record)
            : $this->yoast->setSocialImage($record, $image->ID, $this->images->url($image));

        return $this->written($change, $location, $from, $to, $this->yoast->socialImage($record));
    }

    /**
     * The image the change expects to find in place, which for a new one is none.
     */
    private function expected(ChangeRequest $change): ?string
    {
        return trim($change->currentValue ?? '') === '' ? null : $change->currentValue;
    }

    /**
     * @param  array<string, mixed>  $location
     * @return array<string, mixed>
     */
    private function written(ChangeRequest $change, array $location, ?string $from, ?string $to, ?string $stored): array
    {
        return $stored === $to
            ? ChangeResult::applied($change->id, $location, $from, $to)
            : ChangeResult::failed($change->id, 'write_failed', "{$location['field']} does not hold the image after writing it.");
    }
}
