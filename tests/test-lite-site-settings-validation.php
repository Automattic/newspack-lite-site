<?php
/**
 * Tests for the message a publisher gets when a setting is out of range.
 *
 * @package newspack-lite-site
 */

use Newspack_Lite_Site\Lite_Site;
use Newspack_Lite_Site\Lite_Site_Settings;

/**
 * The admin screens show the REST error word for word, so the message a
 * rejected save returns is the message the publisher reads.
 */
class Test_Lite_Site_Settings_Validation extends Lite_Site_TestCase {

	/**
	 * Send a settings update as an administrator.
	 *
	 * @param array $settings The settings to save.
	 * @return WP_REST_Response The REST response.
	 */
	private function save_settings( array $settings ) {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$request = new WP_REST_Request( 'POST', '/wp/v2/settings' );
		$request->set_body_params( [ Lite_Site_Settings::OPTION_NAME => $settings ] );

		return rest_do_request( $request );
	}

	/**
	 * Zero is refused, in words that name what to do.
	 */
	public function test_zero_posts_per_page_is_refused_in_plain_words() {
		$response = $this->save_settings( [ 'posts_per_page' => 0 ] );
		$data     = $response->get_data();

		$this->assertSame( 400, $response->get_status(), 'Zero should be refused.' );
		$detail = $data['data']['params'][ Lite_Site_Settings::OPTION_NAME ] ?? '';
		$this->assertStringContainsString( 'Enter a number from 1 to 100.', $detail, 'The message should say what to enter.' );
		$this->assertStringNotContainsString( 'posts_per_page', $detail, 'The message should not name the raw property.' );
	}

	/**
	 * A value above the limit is refused the same way.
	 */
	public function test_too_many_posts_per_page_is_refused_in_plain_words() {
		$response = $this->save_settings( [ 'posts_per_page' => 101 ] ); // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- A setting being refused, not a query.

		$this->assertSame( 400, $response->get_status(), 'A value above 100 should be refused.' );
		$this->assertStringContainsString( 'Enter a number from 1 to 100.', $response->get_data()['data']['params'][ Lite_Site_Settings::OPTION_NAME ] ?? '', 'The message should say what to enter.' );
	}

	/**
	 * A refused save leaves the stored value alone.
	 */
	public function test_a_refused_value_does_not_change_the_setting() {
		self::set_settings( [ 'posts_per_page' => 25 ] );

		$this->save_settings( [ 'posts_per_page' => 0 ] );

		$this->assertSame( 25, Lite_Site::get_posts_per_page(), 'The stored value should not change.' );
	}

	/**
	 * Both ends of the range are allowed.
	 */
	public function test_the_limits_themselves_are_allowed() {
		foreach ( [ 1, 100 ] as $value ) {
			$response = $this->save_settings( [ 'posts_per_page' => $value ] );

			self::reset_settings_cache();

			$this->assertSame( 200, $response->get_status(), 'A value at the limit should be allowed.' );
			$this->assertSame( $value, Lite_Site::get_posts_per_page(), 'The value should be stored.' );
		}
	}

	/**
	 * Another property's own validation still runs.
	 */
	public function test_other_properties_are_still_validated() {
		$response = $this->save_settings( [ 'enabled' => 'yes please' ] );

		$this->assertSame( 400, $response->get_status(), 'A value of the wrong type should still be refused.' );
	}

	/**
	 * A number with a fraction is refused in the same plain words.
	 *
	 * The field's control has no min or max of its own and passes whatever it
	 * parses straight through, so a typed fraction reaches the request. Before,
	 * it fell past the range check to the schema, whose message names the raw
	 * property. That is the message this whole seam exists to replace.
	 */
	public function test_a_fraction_is_refused_in_plain_words() {
		foreach ( [ 100.5, 5.5, 0.5 ] as $value ) {
			$response = $this->save_settings( [ 'posts_per_page' => $value ] );
			$data     = $response->get_data();

			$this->assertSame( 400, $response->get_status(), 'A fraction should be refused.' );
			$detail = $data['data']['params'][ Lite_Site_Settings::OPTION_NAME ] ?? '';
			$this->assertStringContainsString( 'Enter a number from 1 to 100.', $detail, 'The message should say what to enter.' );
			$this->assertStringNotContainsString( 'posts_per_page', $detail, 'The message should not name the raw property.' );
		}
	}

	/**
	 * A whole number sent as a string is still a whole number.
	 */
	public function test_a_whole_number_sent_as_a_string_is_allowed() {
		$response = $this->save_settings( [ 'posts_per_page' => '25' ] );

		self::reset_settings_cache();

		$this->assertSame( 200, $response->get_status(), 'A whole number sent as a string should be allowed.' );
		$this->assertSame( 25, Lite_Site::get_posts_per_page(), 'The value should be stored.' );
	}

	/**
	 * Leaving the field out is how a publisher asks for the reading setting,
	 * so a save that does not carry it at all is not refused.
	 */
	public function test_leaving_posts_per_page_out_is_allowed() {
		$response = $this->save_settings( [ 'enabled' => true ] );

		$this->assertSame( 200, $response->get_status(), 'A save without the field should be allowed.' );
	}

	/**
	 * A value that is not a number at all is refused in the same plain words.
	 *
	 * These used to fall past the range check to the schema, which answers by
	 * naming the raw property. Without this, a condition rewritten to test for
	 * a whole number before the range would pass the rest of this file while
	 * putting that message back in front of a publisher.
	 */
	public function test_a_value_that_is_not_a_number_is_refused_in_plain_words() {
		foreach ( [ true, [], 'ten', '5.5' ] as $value ) {
			$response = $this->save_settings( [ 'posts_per_page' => $value ] );
			$data     = $response->get_data();

			$this->assertSame( 400, $response->get_status(), 'A value that is not a whole number should be refused.' );
			$detail = $data['data']['params'][ Lite_Site_Settings::OPTION_NAME ] ?? '';
			$this->assertStringContainsString( 'Enter a number from 1 to 100.', $detail, 'The message should say what to enter.' );
			$this->assertStringNotContainsString( 'posts_per_page', $detail, 'The message should not name the raw property.' );
		}
	}
}
