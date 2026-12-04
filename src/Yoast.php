<?php

namespace AltDesign\Altimiser;

use WP_Post;
use WP_Post_Type;
use WP_Term;
use WPSEO_Meta;
use WPSEO_Option_Titles;
use WPSEO_Options;
use WPSEO_Taxonomy_Meta;
use Yoast\WP\SEO\Integrations\Watchers\Indexable_Post_Watcher;
use Yoast\WP\SEO\Integrations\Watchers\Indexable_Term_Watcher;

class Yoast
{
    public function version(): string
    {
        return WPSEO_VERSION;
    }

    public function printsSocialTags(): bool
    {
        return WPSEO_Options::get('opengraph') === true;
    }

    public function stored(WP_Post|WP_Post_Type|WP_Term $record, string $field): string
    {
        if ($record instanceof WP_Post_Type) {
            return $this->storedForArchive($record, $field);
        }

        $value = $record instanceof WP_Post
            ? get_post_meta($record->ID, WPSEO_Meta::$meta_prefix.$field, true)
            : WPSEO_Taxonomy_Meta::get_term_meta($record, $record->taxonomy, $this->termField($field));

        return is_string($value) ? $value : '';
    }

    /**
     * Yoast hands back its default for a setting nobody has saved, so a value equal to
     * the default is a field with nothing of its own in it.
     */
    private function storedForArchive(WP_Post_Type $type, string $field): string
    {
        $key = $this->archiveKey($type, $field);
        $value = (string) WPSEO_Options::get($key, '');
        $default = WPSEO_Option_Titles::get_instance()->get_defaults()[$key] ?? null;

        return $value === $default ? '' : $value;
    }

    /**
     * Writing a setting Yoast has no key for would be held in memory for the request
     * and never saved, and reading it straight back would look like a success.
     */
    public function canStore(WP_Post|WP_Post_Type|WP_Term $record, string $field): bool
    {
        if (! $record instanceof WP_Post_Type) {
            return true;
        }

        $settings = WPSEO_Options::get_option('wpseo_titles');

        return is_array($settings) && array_key_exists($this->archiveKey($record, $field), $settings);
    }

    /**
     * What Yoast falls back to when the record has no value of its own, in the order
     * its presentations use: a title always has a default, a description may not.
     */
    public function template(WP_Post|WP_Post_Type|WP_Term $record, string $field): string
    {
        if ($record instanceof WP_Post_Type) {
            return WPSEO_Option_Titles::get_instance()->get_defaults()[$this->archiveKey($record, $field)] ?? '';
        }

        $subject = $record instanceof WP_Post ? $record->post_type : "tax-{$record->taxonomy}";

        return match ($field) {
            'title' => WPSEO_Options::get("title-{$subject}")
                ?: (WPSEO_Option_Titles::get_instance()->get_defaults()["title-{$subject}"] ?? ''),
            'metadesc' => (string) WPSEO_Options::get("metadesc-{$subject}", ''),
            default => '',
        };
    }

    public function render(string $value, WP_Post|WP_Post_Type|WP_Term $record): string
    {
        return wpseo_replace_vars($value, $record instanceof WP_Post_Type ? ['post_type' => $record->name] : $record);
    }

    public function storageKey(WP_Post|WP_Post_Type|WP_Term $record, string $field): string
    {
        return match (true) {
            $record instanceof WP_Post => WPSEO_Meta::$meta_prefix.$field,
            $record instanceof WP_Post_Type => $this->archiveKey($record, $field),
            default => "wpseo_{$this->termField($field)}",
        };
    }

    public function write(WP_Post|WP_Post_Type|WP_Term $record, string $field, string $value): void
    {
        if ($record instanceof WP_Post_Type) {
            WPSEO_Options::set($this->archiveKey($record, $field), $value);

            return;
        }

        if ($record instanceof WP_Post) {
            WPSEO_Meta::set_value($field, $value, $record->ID);
            $this->rebuildPost($record);

            return;
        }

        $this->writeTerm($record, $field, $value);
    }

    public function clear(WP_Post|WP_Post_Type|WP_Term $record, string $field): void
    {
        if ($record instanceof WP_Post_Type) {
            WPSEO_Options::set($this->archiveKey($record, $field), '');

            return;
        }

        if ($record instanceof WP_Post) {
            delete_post_meta($record->ID, WPSEO_Meta::$meta_prefix.$field);
            $this->rebuildPost($record);

            return;
        }

        $this->writeTerm($record, $field, '');
    }

    /**
     * The post's own sharing image: its attachment ID, or its address where one was
     * chosen without an attachment, or null where it has none.
     */
    public function socialImage(WP_Post $post): ?string
    {
        return $this->imageReference($this->stored($post, 'opengraph-image-id'), $this->stored($post, 'opengraph-image'));
    }

    /**
     * Sets the post's own sharing image to the attachment, or clears it for null.
     */
    public function writeSocialImage(WP_Post $post, ?int $attachmentId): void
    {
        if ($attachmentId === null) {
            delete_post_meta($post->ID, $this->storageKey($post, 'opengraph-image'));
            delete_post_meta($post->ID, $this->storageKey($post, 'opengraph-image-id'));
            $this->rebuildPost($post);

            return;
        }

        WPSEO_Meta::set_value('opengraph-image', (string) wp_get_attachment_url($attachmentId), $post->ID);
        WPSEO_Meta::set_value('opengraph-image-id', (string) $attachmentId, $post->ID);
        $this->rebuildPost($post);
    }

    /**
     * The image Yoast shares for every page that has none of its own, read as
     * socialImage() reads a post's.
     */
    public function defaultSocialImage(): ?string
    {
        return $this->imageReference(WPSEO_Options::get('og_default_image_id', ''), WPSEO_Options::get('og_default_image', ''));
    }

    /**
     * Sets the default sharing image to the attachment, or clears it for null.
     */
    public function writeDefaultSocialImage(?int $attachmentId): void
    {
        WPSEO_Options::set('og_default_image_id', $attachmentId ?? '');
        WPSEO_Options::set('og_default_image', $attachmentId === null ? '' : (string) wp_get_attachment_url($attachmentId));
    }

    private function imageReference(mixed $id, mixed $url): ?string
    {
        if ((int) $id > 0) {
            return (string) (int) $id;
        }

        return is_string($url) && $url !== '' ? $url : null;
    }

    /**
     * A post type's archive has no record of its own, so Yoast keeps its title,
     * description and social text in the wpseo_titles option, and rebuilds the
     * archive's indexable when that option changes.
     */
    private function archiveKey(WP_Post_Type $type, string $field): string
    {
        return match ($field) {
            'metadesc' => "metadesc-ptarchive-{$type->name}",
            'opengraph-title' => "social-title-ptarchive-{$type->name}",
            'opengraph-description' => "social-description-ptarchive-{$type->name}",
            default => "title-ptarchive-{$type->name}",
        };
    }

    private function termField(string $field): string
    {
        return $field === 'metadesc' ? 'desc' : $field;
    }

    /**
     * Yoast would do this itself in a shutdown function, which is after the page cache
     * has been purged, and a visitor arriving in between would put the old value straight
     * back into the cache. Left to Yoast's own timing if a later version moves the class.
     */
    private function rebuildPost(WP_Post $post): void
    {
        if (class_exists(Indexable_Post_Watcher::class)) {
            YoastSEO()->classes->get(Indexable_Post_Watcher::class)->build_indexable($post->ID);
        }
    }

    /**
     * Passes every field back, because WPSEO_Taxonomy_Meta::set_value() keeps only the
     * text fields it is given and empties the term's other title, description and
     * social values.
     */
    private function writeTerm(WP_Term $term, string $field, string $value): void
    {
        WPSEO_Taxonomy_Meta::set_values($term->term_id, $term->taxonomy, [
            ...WPSEO_Taxonomy_Meta::get_term_meta($term, $term->taxonomy),
            "wpseo_{$this->termField($field)}" => $value,
        ]);

        $this->rebuildTerm($term);
    }

    /**
     * Term values live in an option, which Yoast's watchers do not listen to, and the
     * term's page is rendered from an indexable they maintain, so without this it goes
     * on printing the old value. Firing edited_term would tell every other plugin the
     * term had been edited. wp_update_term() would fire it too, and it also runs the
     * term's own description through wp_filter_kses, whoever is signed in.
     */
    private function rebuildTerm(WP_Term $term): void
    {
        if (class_exists(Indexable_Term_Watcher::class)) {
            YoastSEO()->classes->get(Indexable_Term_Watcher::class)->build_indexable($term->term_id);
        }
    }
}
