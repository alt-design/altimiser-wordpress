<?php

namespace AltDesign\Altimiser;

use WP_Post;

/**
 * The images Altimiser sends with a draft, already in the media library: the
 * featured one set as the post's featured image, which Yoast also shares, and each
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
                $block = $this->block($image['attachment'], $image['alt']);
                $blocks[$image['place']] = isset($blocks[$image['place']]) ? "{$blocks[$image['place']]}\n\n{$block}" : $block;
            }
        }

        return $blocks;
    }

    /**
     * Sets the featured image, and returns a note for each image the draft could not
     * show: the featured one where the post type has no featured image, and a body
     * image whose heading the draft does not have.
     *
     * @param  array<int, array{attachment: WP_Post, place: string, alt: string}>  $images
     * @param  array<string, string>  $unplaced  block markup by the heading that was not found
     * @return array<int, string>
     */
    public function place(WP_Post $post, array $images, array $unplaced): array
    {
        $notes = [];

        foreach ($images as $image) {
            if ($image['place'] === 'featured') {
                $notes[] = $this->feature($post, $image['attachment']);

                continue;
            }

            if (array_key_exists($image['place'], $unplaced)) {
                $notes[] = "The image for \"{$image['place']}\" is in the media library as {$this->filename($image['attachment'])}, as the draft has no heading by that name.";
            }
        }

        return array_values(array_filter($notes));
    }

    /**
     * Yoast shares a featured image itself, so it is only made the social image
     * where the post type has no featured image.
     */
    private function feature(WP_Post $post, WP_Post $attachment): ?string
    {
        if (post_type_supports($post->post_type, 'thumbnail')) {
            set_post_thumbnail($post, $attachment->ID);

            return null;
        }

        $this->yoast?->writeSocialImage($post, $attachment->ID);
        $only = $this->yoast === null ? '' : ' other than its social image';

        return "The featured image is in the media library as {$this->filename($attachment)}, as the {$post->post_type} post type has no featured image{$only}.";
    }

    private function block(WP_Post $attachment, string $alt): string
    {
        $alt = esc_attr($alt !== '' ? $alt : (string) get_post_meta($attachment->ID, '_wp_attachment_image_alt', true));
        $url = esc_url($this->media->url($attachment));
        $html = "<figure class=\"wp-block-image size-full\"><img src=\"{$url}\" alt=\"{$alt}\" class=\"wp-image-{$attachment->ID}\"/></figure>";

        return get_comment_delimited_block_content('core/image', ['id' => $attachment->ID, 'sizeSlug' => 'full', 'linkDestination' => 'none'], $html);
    }

    private function filename(WP_Post $attachment): string
    {
        return wp_basename((string) get_attached_file($attachment->ID));
    }
}
