<?php

class MediaImagesTest extends ReceiverTestCase
{
    public static function set_up_before_class(): void
    {
        parent::set_up_before_class();

        self::configureSecret();
    }

    public function tear_down(): void
    {
        $this->remove_added_uploads();

        parent::tear_down();
    }

    public function test_saves_the_image_unchanged_in_the_media_library_with_its_alt_text(): void
    {
        $bytes = $this->imageBytes();

        $data = $this->sendImage([], $bytes)->get_data();
        $id = (int) $data['asset'];

        $this->assertSame('created', $data['status']);
        $this->assertSame('attachment', get_post_type($id));
        $this->assertSame($bytes, file_get_contents(get_attached_file($id)));
        $this->assertSame('a-loft-with-a-skylight-17.jpg', wp_basename(get_attached_file($id)));
        $this->assertSame('A loft room with a skylight over a reading chair', get_post_meta($id, '_wp_attachment_image_alt', true));
        $this->assertSame(wp_get_attachment_url($id), $data['url']);
        $this->assertSame(admin_url("post.php?post={$id}&action=edit"), $data['edit_url']);
    }

    public function test_takes_png_and_webp_as_well(): void
    {
        $png = $this->sendImage(['filename' => 'a-plan-17.png', 'mime_type' => 'image/png', 'reference' => 'generated-image-18'], $this->imageBytes('png'));
        $webp = $this->sendImage(['filename' => 'a-plan-17.webp', 'mime_type' => 'image/webp', 'reference' => 'generated-image-19'], $this->imageBytes('webp'));

        $this->assertSame('created', $png->get_data()['status']);
        $this->assertSame('created', $webp->get_data()['status']);
        $this->assertSame('image/webp', get_post_mime_type((int) $webp->get_data()['asset']));
    }

    public function test_returns_the_image_already_saved_for_a_reference_and_keeps_the_sites_alt_text(): void
    {
        $first = $this->sendImage()->get_data();
        update_post_meta((int) $first['asset'], '_wp_attachment_image_alt', 'Edited on the site');

        $again = $this->sendImage(['alt' => 'Something else'])->get_data();

        $this->assertSame('existing', $again['status']);
        $this->assertSame($first['asset'], $again['asset']);
        $this->assertSame('Edited on the site', get_post_meta((int) $first['asset'], '_wp_attachment_image_alt', true));
        $this->assertCount(1, get_posts(['post_type' => 'attachment', 'post_status' => 'any', 'meta_key' => '_altimiser_image', 'meta_value' => 'generated-image-17']));
    }

    public function test_saves_the_image_again_when_its_file_has_gone(): void
    {
        $first = $this->sendImage()->get_data();
        unlink(get_attached_file((int) $first['asset']));

        $again = $this->sendImage()->get_data();

        $this->assertSame('created', $again['status']);
        $this->assertNotSame($first['asset'], $again['asset']);
        $this->assertNull(get_post((int) $first['asset']));
        $this->assertFileExists(get_attached_file((int) $again['asset']));
    }

    public function test_keeps_a_large_image_as_the_attachments_own_file_rather_than_a_scaled_copy(): void
    {
        $bytes = $this->imageBytes('jpeg', 3000, 20);

        $id = (int) $this->sendImage([], $bytes)->get_data()['asset'];

        $this->assertSame('a-loft-with-a-skylight-17.jpg', wp_basename(get_attached_file($id)));
        $this->assertSame($bytes, file_get_contents(get_attached_file($id)));
        $this->assertSame(3000, wp_get_attachment_metadata($id)['width']);
    }

    public function test_leaves_the_scaling_of_other_uploads_as_it_was(): void
    {
        $this->sendImage();

        $this->assertSame(2560, (int) apply_filters('big_image_size_threshold', 2560, [3000, 20], '', 0));
    }

    public function test_refuses_data_that_is_not_the_type_named(): void
    {
        $data = $this->sendImage([], $this->imageBytes('png'))->get_data();

        $this->assertSame('refused', $data['status']);
        $this->assertSame('not_an_image', $data['reason']);
    }

    public function test_refuses_a_file_name_that_does_not_match_its_type(): void
    {
        $data = $this->sendImage(['mime_type' => 'image/png'], $this->imageBytes('png'))->get_data();

        $this->assertSame('not_an_image', $data['reason']);
    }

    public function test_refuses_an_image_too_large_to_open_safely(): void
    {
        $data = $this->sendImage(['filename' => 'a-strip-17.png', 'mime_type' => 'image/png'], $this->imageBytes('png', 8001, 1))->get_data();

        $this->assertSame('too_large', $data['reason']);
        $this->assertSame([], get_posts(['post_type' => 'attachment', 'post_status' => 'any']));
    }

    public function test_refuses_to_save_where_the_uploads_folder_cannot_be_used(): void
    {
        $broken = static fn (array $uploads): array => [...$uploads, 'error' => 'Unable to create directory.'];
        add_filter('upload_dir', $broken);

        $data = $this->sendImage()->get_data();

        remove_filter('upload_dir', $broken);

        $this->assertSame('no_container', $data['reason']);
    }

    /**
     * @dataProvider malformed
     *
     * @param  array<string, mixed>  $overrides
     */
    public function test_answers_a_malformed_request_with_what_is_wrong(array $overrides, string $message): void
    {
        $response = $this->sendImage($overrides);

        $this->assertSame(422, $response->get_status());
        $this->assertSame($message, $response->get_data()['message']);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function malformed(): array
    {
        return [
            'no alt text' => [['alt' => ''], 'The alt is required.'],
            'a path in the file name' => [['filename' => '../loft.jpg'], 'The filename can only have lower case letters, digits and single hyphens, then .jpg, .png or .webp.'],
            'another type' => [['mime_type' => 'image/gif'], 'The mime_type has to be image/jpeg, image/png or image/webp.'],
            'data that is not base64' => [['data' => 'not base64!'], 'The data has to be base64 encoded.'],
            'data over 10 MB' => [['data' => str_repeat('A', 14000000)], 'The data can be at most 10 MB once decoded.'],
            'a reference too long' => [['reference' => str_repeat('a', 65)], 'The reference can be at most 64 characters.'],
        ];
    }

    public function test_refuses_an_unsigned_request(): void
    {
        $request = new WP_REST_Request('POST', '/altimiser/v1/assets');
        $request->set_body('{}');

        $this->assertSame(401, $this->dispatch($request)->get_status());
    }
}
