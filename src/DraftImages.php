<?php

namespace AltDesign\Altimiser;

use WP_Post;

/**
 * The images Altimiser sends with a draft, already in the media library: the
 * featured one set as the post's featured image and Yoast's social image, and each
 * of the others as an image block under its heading.
 *
 * A body image links to the full size file, which is the one carrying Google's
 * credential, rather than to a smaller copy WordPress made.
 */
class DraftImages
{
    public function __construct(private MediaImages $media, private ?Yoast $yoast) {}

    /**
     * The images that are in the media library, and a note for each that is not.
     *
     * @param  array<int, array{asset: string, place: string, alt: string}>  $images
     * @return array{0: array<int, array{attachment: WP_Post, place: string, alt: string}>, 1: array<int, string>}
     */
    public function find(array $images): array
    {
        $found = [];
        $notes = [];

        foreach ($images as $image) {
            $attachment = $this->media->attachment($image['asset']);

            if ($attachment === null) {
                $notes[] = "The image {$image['asset']} is not in the media library, so it was left out.";

                continue;
            }

            $found[] = [...$image, 'attachment' => $attachment];
        }

        return [$found, $notes];
    }

    /**
     * @param  array<int, array{attachment: WP_Post, place: string, alt: string}>  $images
     * @return ?array{attachment: WP_Post, place: string, alt: string}
     */
    public function featured(array $images): ?array
    {
        foreach ($images as $image) {
            if ($image['place'] === 'featured') {
                return $image;
            }
        }

        return null;
    }

    /**
     * Block markup for each body image, by the heading it goes under.
     *
     * @param  array<int, array{attachment: WP_Post, place: string, alt: string}>  $images
     * @return array<string, string>
     */
    public function underHeadings(array $images): array
    {
        $blocks = [];

        foreach ($images as $image) {
            if ($image['place'] !== 'featured') {
                $blocks[$image['place']] = $this->block($image['attachment'], $image['alt']);
            }
        }

        return $blocks;
    }

    /**
     * A note for each body image the content does not hold, because the draft has no
     * heading by that name.
     *
     * @param  array<int, array{attachment: WP_Post, place: string, alt: string}>  $images
     * @return array<int, string>
     */
    public function unplaced(array $images, string $content): array
    {
        $notes = [];

        foreach ($images as $image) {
            if ($image['place'] !== 'featured' && ! str_contains($content, "wp-image-{$image['attachment']->ID}\"")) {
                $notes[] = "The image for \"{$image['place']}\" is in the media library as {$this->filename($image['attachment'])}, as the draft has no heading by that name.";
            }
        }

        return $notes;
    }

    /**
     * @return ?string a note saying where the image is, when the post type has no featured image
     */
    public function feature(WP_Post $post, WP_Post $attachment): ?string
    {
        $this->yoast?->setSocialImage($post, $attachment->ID, $this->media->url($attachment));

        if (post_type_supports($post->post_type, 'thumbnail')) {
            set_post_thumbnail($post, $attachment->ID);

            return null;
        }

        $only = $this->yoast === null ? '' : ' other than its social image';

        return "The featured image is in the media library as {$this->filename($attachment)}, as the {$post->post_type} post type has no featured image{$only}.";
    }

    private function block(WP_Post $attachment, string $alt): string
    {
        $alt = $alt !== '' ? $alt : (string) get_post_meta($attachment->ID, '_wp_attachment_image_alt', true);
        $attributes = wp_json_encode(['id' => $attachment->ID, 'sizeSlug' => 'full', 'linkDestination' => 'none']);
        $url = esc_url($this->media->url($attachment));
        $alt = esc_attr($alt);

        return "<!-- wp:image {$attributes} -->\n<figure class=\"wp-block-image size-full\"><img src=\"{$url}\" alt=\"{$alt}\" class=\"wp-image-{$attachment->ID}\"/></figure>\n<!-- /wp:image -->";
    }

    private function filename(WP_Post $attachment): string
    {
        return wp_basename((string) get_attached_file($attachment->ID));
    }
}
