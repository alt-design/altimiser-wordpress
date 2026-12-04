<?php

class SocialImagesTest extends ReceiverTestCase
{
    private int $pageId;

    public static function set_up_before_class(): void
    {
        parent::set_up_before_class();

        self::configureSecret();
    }

    public function set_up(): void
    {
        parent::set_up();

        $this->set_permalink_structure('/%postname%/');
        flush_rewrite_rules();

        $this->pageId = self::factory()->post->create(['post_type' => 'page', 'post_name' => 'about', 'post_title' => 'About']);
    }

    public function tear_down(): void
    {
        WPSEO_Options::set('og_default_image_id', '');
        WPSEO_Options::set('og_default_image', '');
        WPSEO_Options::clear_cache();
        $this->remove_added_uploads();

        parent::tear_down();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function sharingImage(string $check, string $asset, array $overrides = []): array
    {
        return $this->change([
            'check' => $check,
            'target' => ['selector' => 'meta[property="og:image"]', 'attribute' => 'content'],
            'current_value' => null,
            'suggested_value' => $asset,
            ...$overrides,
        ]);
    }

    /**
     * @return array<int, string>
     */
    private function sharedImages(int $postId): array
    {
        return array_column(YoastSEO()->meta->for_post($postId)->open_graph_images, 'url');
    }

    public function test_sets_a_pages_own_sharing_image_which_yoast_then_shares(): void
    {
        $asset = $this->savedImage();

        $result = $this->send([$this->sharingImage('social_image.page', $asset)])[0];

        $this->assertSame('applied', $result['status']);
        $this->assertSame($asset, $result['to']);
        $this->assertArrayNotHasKey('from', $result);
        $this->assertSame(['type' => 'post', 'id' => $this->pageId, 'collection' => 'page', 'field' => '_yoast_wpseo_opengraph-image-id'], $result['location']);
        $this->assertSame([wp_get_attachment_url((int) $asset)], $this->sharedImages($this->pageId));
    }

    public function test_answers_a_resend_of_a_pages_image_as_already_applied(): void
    {
        $asset = $this->savedImage();
        $this->send([$this->sharingImage('social_image.page', $asset)]);

        $this->assertSame('already_applied', $this->send([$this->sharingImage('social_image.page', $asset)])[0]['status']);
    }

    public function test_leaves_a_page_image_somebody_else_chose(): void
    {
        update_post_meta($this->pageId, '_yoast_wpseo_opengraph-image', 'https://example.org/chosen.jpg');

        $result = $this->send([$this->sharingImage('social_image.page', $this->savedImage())])[0];

        $this->assertSame('value_changed', $result['reason']);
        $this->assertSame('https://example.org/chosen.jpg', get_post_meta($this->pageId, '_yoast_wpseo_opengraph-image', true));
    }

    public function test_writes_nothing_on_a_dry_run(): void
    {
        $result = $this->send([$this->sharingImage('social_image.page', $this->savedImage())], dryRun: true)[0];

        $this->assertSame('applied', $result['status']);
        $this->assertSame('', get_post_meta($this->pageId, '_yoast_wpseo_opengraph-image-id', true));
    }

    public function test_clears_a_pages_image_on_a_revert(): void
    {
        $asset = $this->savedImage();
        $this->send([$this->sharingImage('social_image.page', $asset)]);

        $result = $this->send([$this->sharingImage('social_image.page', '', ['current_value' => $asset, 'revert' => true])])[0];

        $this->assertSame('applied', $result['status']);
        $this->assertFalse(metadata_exists('post', $this->pageId, '_yoast_wpseo_opengraph-image-id'));
        $this->assertFalse(metadata_exists('post', $this->pageId, '_yoast_wpseo_opengraph-image'));
    }

    public function test_refuses_to_revert_a_page_image_that_has_been_changed_since(): void
    {
        $asset = $this->savedImage();
        $this->send([$this->sharingImage('social_image.page', $asset)]);
        $other = $this->savedImage(['reference' => 'generated-image-18', 'filename' => 'another-18.jpg']);
        update_post_meta($this->pageId, '_yoast_wpseo_opengraph-image-id', $other);

        $result = $this->send([$this->sharingImage('social_image.page', '', ['current_value' => $asset, 'revert' => true])])[0];

        $this->assertSame('value_changed', $result['reason']);
        $this->assertSame($other, get_post_meta($this->pageId, '_yoast_wpseo_opengraph-image-id', true));
    }

    public function test_skips_an_address_that_is_not_a_post(): void
    {
        $result = $this->send([$this->sharingImage('social_image.page', $this->savedImage(), ['url' => home_url('/nowhere/')])])[0];

        $this->assertSame('not_found', $result['reason']);
    }

    public function test_sets_the_sites_default_which_yoast_shares_for_a_page_without_its_own(): void
    {
        $asset = $this->savedImage();

        $results = $this->send([
            $this->sharingImage('social_image.site', $asset),
            $this->sharingImage('social_image.site', $asset, ['id' => 'fingerprint-def', 'url' => home_url('/another/')]),
        ]);

        $this->assertSame(['applied', 'already_applied'], array_column($results, 'status'));
        $this->assertSame(['type' => 'setting', 'option' => 'wpseo_social', 'field' => 'og_default_image_id'], $results[0]['location']);
        $this->assertSame([wp_get_attachment_url((int) $asset)], $this->sharedImages($this->pageId));
    }

    public function test_leaves_a_default_the_site_already_has(): void
    {
        WPSEO_Options::set('og_default_image', 'https://example.org/default.jpg');

        $result = $this->send([$this->sharingImage('social_image.site', $this->savedImage())])[0];

        $this->assertSame('default_present', $result['reason']);
        $this->assertSame('https://example.org/default.jpg', WPSEO_Options::get('og_default_image'));
    }

    public function test_clears_the_default_on_a_revert_and_not_once_it_has_changed(): void
    {
        $asset = $this->savedImage();
        $this->send([$this->sharingImage('social_image.site', $asset)]);
        $revert = $this->sharingImage('social_image.site', '', ['current_value' => $asset, 'revert' => true]);

        $this->assertSame('applied', $this->send([$revert])[0]['status']);
        $this->assertSame('', WPSEO_Options::get('og_default_image_id'));
        $this->assertSame('', WPSEO_Options::get('og_default_image'));

        WPSEO_Options::set('og_default_image', 'https://example.org/default.jpg');

        $this->assertSame('value_changed', $this->send([$revert])[0]['reason']);
    }

    public function test_skips_an_image_that_is_not_in_the_media_library(): void
    {
        $page = self::factory()->post->create(['post_type' => 'page', 'post_title' => 'Not an image']);

        $results = $this->send([
            $this->sharingImage('social_image.site', '999999'),
            $this->sharingImage('social_image.page', (string) $page, ['id' => 'fingerprint-def']),
        ]);

        $this->assertSame(['not_found', 'not_found'], array_column($results, 'reason'));
    }

    public function test_keeps_the_change_approved_while_yoast_is_inactive(): void
    {
        $receiver = new AltDesign\Altimiser\Receiver(dirname(__DIR__).'/altimiser.php', null);

        $response = $receiver->changes($this->signedPost((string) json_encode(['changes' => [$this->sharingImage('social_image.page', '17')]])));

        $this->assertSame('seo_plugin_inactive', $response->get_data()['results'][0]['reason']);
    }

    public function test_purges_every_page_once_the_default_changes(): void
    {
        $purged = [];
        $record = static function (array $urls, bool $everything) use (&$purged): void {
            $purged[] = $everything;
        };
        add_action('altimiser_purge_urls', $record, 10, 2);

        $this->send([$this->sharingImage('social_image.site', $this->savedImage())]);

        remove_action('altimiser_purge_urls', $record, 10);

        $this->assertSame([true], $purged);
    }
}
