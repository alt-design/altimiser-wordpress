<?php

class DraftImagesTest extends ReceiverTestCase
{
    public static function set_up_before_class(): void
    {
        parent::set_up_before_class();

        self::configureSecret();
    }

    public function set_up(): void
    {
        parent::set_up();

        $this->set_permalink_structure('/%postname%/');
        register_post_type('team', ['public' => true, 'label' => 'Team', 'rewrite' => ['slug' => 'team'], 'supports' => ['title', 'editor']]);
        flush_rewrite_rules();
    }

    public function tear_down(): void
    {
        _unregister_post_type('team');
        $this->remove_added_uploads();

        parent::tear_down();
    }

    /**
     * @param  array<int, array<string, string>>  $images
     * @param  array<string, mixed>  $overrides
     */
    private function sendDraft(array $images, array $overrides = []): WP_REST_Response
    {
        $body = json_encode([
            'reference' => 'idea-42',
            'title' => 'Loft conversion costs',
            'body' => "Most cost between [GAP: typical range].\n\n## How long it takes\n\nAbout six weeks.\n\n## What it involves\n\nPlans, then building.",
            'collection' => 'post',
            'images' => $images,
            ...$overrides,
        ]);

        return $this->dispatch($this->signedPost((string) $body, '/altimiser/v1/drafts'));
    }

    private function post(WP_REST_Response $response): WP_Post
    {
        return get_post((int) $response->get_data()['id']);
    }

    public function test_sets_the_featured_image_which_yoast_shares_once_the_draft_is_published(): void
    {
        $asset = $this->savedImage();

        $response = $this->sendDraft([['asset' => $asset, 'place' => 'featured', 'alt' => 'A bright loft room']]);
        $post = $this->post($response);
        wp_publish_post($post);

        $this->assertSame('created', $response->get_data()['status']);
        $this->assertArrayNotHasKey('message', $response->get_data());
        $this->assertSame((int) $asset, get_post_thumbnail_id($post));
        $this->assertSame('', get_post_meta($post->ID, '_yoast_wpseo_opengraph-image-id', true));
        $this->assertSame([wp_get_attachment_url((int) $asset)], array_column(YoastSEO()->meta->for_post($post->ID)->open_graph_images, 'url'));
    }

    public function test_places_a_body_image_under_its_heading_as_an_image_block(): void
    {
        $asset = $this->savedImage();

        $post = $this->post($this->sendDraft([['asset' => $asset, 'place' => 'How long it takes', 'alt' => 'Builders "fitting" a skylight']]));
        $blocks = array_values(array_filter(parse_blocks($post->post_content), static fn (array $block): bool => $block['blockName'] !== null));

        $this->assertSame(['core/paragraph', 'core/heading', 'core/image', 'core/paragraph', 'core/heading', 'core/paragraph'], array_column($blocks, 'blockName'));
        $this->assertSame((int) $asset, $blocks[2]['attrs']['id']);
        $this->assertStringContainsString('src="'.wp_get_attachment_url((int) $asset).'"', $blocks[2]['innerHTML']);
        $this->assertStringContainsString('alt="Builders &quot;fitting&quot; a skylight"', $blocks[2]['innerHTML']);
        $this->assertSame(0, get_post_thumbnail_id($post));
    }

    public function test_places_two_images_under_one_heading(): void
    {
        $first = $this->savedImage();
        $second = $this->savedImage(['reference' => 'generated-image-18', 'filename' => 'another-18.jpg']);

        $post = $this->post($this->sendDraft([['asset' => $first, 'place' => 'What it involves'], ['asset' => $second, 'place' => 'What it involves']]));

        $this->assertStringContainsString("wp-image-{$first}\"", $post->post_content);
        $this->assertStringContainsString("wp-image-{$second}\"", $post->post_content);
    }

    public function test_uses_the_alt_text_in_the_media_library_when_none_is_sent(): void
    {
        $asset = $this->savedImage();

        $post = $this->post($this->sendDraft([['asset' => $asset, 'place' => 'What it involves']]));

        $this->assertStringContainsString('alt="A loft room with a skylight over a reading chair"', $post->post_content);
    }

    public function test_saves_the_draft_and_says_so_when_an_image_has_no_heading_to_go_under(): void
    {
        $asset = $this->savedImage();

        $response = $this->sendDraft([['asset' => $asset, 'place' => 'Costs']]);

        $this->assertSame('created', $response->get_data()['status']);
        $this->assertStringNotContainsString('wp:image', $this->post($response)->post_content);
        $this->assertSame('The image for "Costs" is in the media library as a-loft-with-a-skylight-17.jpg, as the draft has no heading by that name.', $response->get_data()['message']);
    }

    public function test_leaves_out_an_image_that_is_not_in_the_media_library(): void
    {
        $response = $this->sendDraft([['asset' => '999999', 'place' => 'featured']]);

        $this->assertSame('created', $response->get_data()['status']);
        $this->assertSame('The image 999999 is not in the media library, so it was left out.', $response->get_data()['message']);
        $this->assertSame(0, get_post_thumbnail_id($this->post($response)));
    }

    public function test_says_where_the_featured_image_is_when_the_post_type_has_no_featured_image(): void
    {
        $asset = $this->savedImage();

        $response = $this->sendDraft([['asset' => $asset, 'place' => 'featured']], ['collection' => 'team']);
        $post = $this->post($response);

        $this->assertSame(0, get_post_thumbnail_id($post));
        $this->assertSame($asset, get_post_meta($post->ID, '_yoast_wpseo_opengraph-image-id', true));
        $this->assertSame('The featured image is in the media library as a-loft-with-a-skylight-17.jpg, as the team post type has no featured image other than its social image.', $response->get_data()['message']);
    }

    public function test_keeps_a_rewritten_draft_unedited_so_it_can_be_rewritten_again(): void
    {
        $asset = $this->savedImage();
        $images = [['asset' => $asset, 'place' => 'featured'], ['asset' => $asset, 'place' => 'What it involves']];

        $this->sendDraft($images);
        $again = $this->sendDraft($images, ['title' => 'Loft conversion prices']);

        $this->assertSame('updated', $again->get_data()['status']);
        $this->assertSame(1, substr_count($this->post($again)->post_content, '<!-- wp:image '));
    }

    public function test_refuses_more_than_four_images(): void
    {
        $response = $this->sendDraft(array_fill(0, 5, ['asset' => '1', 'place' => 'featured']));

        $this->assertSame(422, $response->get_status());
        $this->assertSame('The images have to be a list of at most 4.', $response->get_data()['message']);
    }

    public function test_refuses_an_image_without_a_place(): void
    {
        $response = $this->sendDraft([['asset' => '1']]);

        $this->assertSame(422, $response->get_status());
        $this->assertSame('The place is required.', $response->get_data()['message']);
    }
}
