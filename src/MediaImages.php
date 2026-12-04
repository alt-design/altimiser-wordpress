<?php

namespace AltDesign\Altimiser;

use WP_Post;

/**
 * An image from Altimiser, saved into the media library.
 *
 * Google's images carry a signed credential bound to the file's bytes, so the file
 * is written exactly as it arrives and stays the attachment's own file. WordPress
 * would otherwise swap a large upload for a scaled copy, turn one by its EXIF
 * orientation, or convert it to another format where a site asks for that, and
 * each of those drops the credential. The smaller sizes it makes for themes are
 * copies, and the original is left alone.
 *
 * The reference is kept on the attachment, so sending the same image again returns
 * the one already saved, with whatever alt text the site has given it since.
 */
class MediaImages
{
    private string $referenceKey = '_altimiser_image';

    private int $maximumSide = 8000;

    private int $maximumPixels = 40000000;

    /** @var array<string, string> */
    private array $typesByExtension = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];

    public function canSave(): bool
    {
        $uploads = wp_upload_dir(null, false);

        return $uploads['error'] === false && wp_is_writable($uploads['basedir']);
    }

    /**
     * @return array<string, mixed>
     */
    public function store(ImageRequest $image): array
    {
        if (! $this->canSave()) {
            return $this->refused('no_container', 'The uploads folder on this site cannot be written to, so there is nowhere to save the image.');
        }

        $size = getimagesizefromstring($image->bytes);

        if (! $this->isImageOfType($size, $image)) {
            return $this->refused('not_an_image', "The file sent is not a {$image->mimeType} image, or does not match its file name, so it was not saved.");
        }

        if ($size[0] > $this->maximumSide || $size[1] > $this->maximumSide || $size[0] * $size[1] > $this->maximumPixels) {
            return $this->refused('too_large', "The image is larger than {$this->maximumSide} pixels on a side or {$this->maximumPixels} pixels in all, so it was not saved.");
        }

        $saved = $this->saved($image->reference);

        if ($saved !== null) {
            return $this->describe('existing', $saved);
        }

        return $this->save($image);
    }

    /**
     * The image attachment an asset reference names, which is its ID.
     */
    public function attachment(string $asset): ?WP_Post
    {
        if (preg_match('/^[1-9]\d*$/', $asset) !== 1) {
            return null;
        }

        $post = get_post((int) $asset);

        return $post instanceof WP_Post && $post->post_type === 'attachment' && wp_attachment_is_image($post) ? $post : null;
    }

    public function url(WP_Post $attachment): string
    {
        return (string) wp_get_attachment_url($attachment->ID);
    }

    /**
     * @param  array<int|string, mixed>|false  $size
     */
    private function isImageOfType(array|false $size, ImageRequest $image): bool
    {
        $extension = pathinfo($image->filename, PATHINFO_EXTENSION);

        return $size !== false
            && $size['mime'] === $image->mimeType
            && ($this->typesByExtension[$extension] ?? null) === $image->mimeType;
    }

    /**
     * The attachment already saved for this reference. One whose file has gone is
     * deleted, so the image is written again rather than pointing at nothing.
     */
    private function saved(string $reference): ?WP_Post
    {
        $found = get_posts([
            'post_type' => 'attachment',
            'post_status' => 'any',
            'meta_key' => $this->referenceKey,
            'meta_value' => $reference,
            'numberposts' => 1,
            'orderby' => 'ID',
            'order' => 'ASC',
        ])[0] ?? null;

        if ($found === null || is_file((string) get_attached_file($found->ID))) {
            return $found;
        }

        wp_delete_attachment($found->ID, true);

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function save(ImageRequest $image): array
    {
        $upload = wp_upload_bits($image->filename, null, $image->bytes);

        if ($upload['error'] !== false) {
            return $this->refused('not_saved', "The image could not be written to the uploads folder: {$upload['error']}");
        }

        $id = wp_insert_attachment([
            'post_mime_type' => $image->mimeType,
            'post_title' => ucfirst(str_replace('-', ' ', pathinfo($image->filename, PATHINFO_FILENAME))),
            'post_status' => 'inherit',
            'meta_input' => [
                $this->referenceKey => $image->reference,
                '_wp_attachment_image_alt' => sanitize_text_field($image->alt),
            ],
        ], $upload['file'], 0, true);

        if (is_wp_error($id)) {
            wp_delete_file($upload['file']);

            return $this->refused('not_saved', "The image could not be added to the media library: {$id->get_error_message()}");
        }

        $this->makeSizes($id, $upload['file']);

        return $this->describe('created', get_post($id));
    }

    /**
     * Makes the smaller sizes themes use, with WordPress kept from replacing the
     * original file while it does.
     */
    private function makeSizes(int $id, string $file): void
    {
        require_once ABSPATH.'wp-admin/includes/image.php';

        $keepOriginal = [
            'big_image_size_threshold' => '__return_false',
            'wp_image_maybe_exif_rotate' => '__return_false',
            'image_editor_output_format' => '__return_empty_array',
        ];

        foreach ($keepOriginal as $hook => $callback) {
            add_filter($hook, $callback, PHP_INT_MAX);
        }

        try {
            wp_update_attachment_metadata($id, wp_generate_attachment_metadata($id, $file));
        } finally {
            foreach ($keepOriginal as $hook => $callback) {
                remove_filter($hook, $callback, PHP_INT_MAX);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function describe(string $status, WP_Post $attachment): array
    {
        return [
            'status' => $status,
            'asset' => (string) $attachment->ID,
            'url' => $this->url($attachment) ?: null,
            'edit_url' => admin_url("post.php?post={$attachment->ID}&action=edit"),
        ];
    }

    /**
     * @return array{status: string, reason: string, message: string}
     */
    private function refused(string $reason, string $message): array
    {
        return ['status' => 'refused', 'reason' => $reason, 'message' => $message];
    }
}
